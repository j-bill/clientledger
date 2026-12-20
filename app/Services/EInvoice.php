<?php

namespace App\Services;

use App\Exceptions\EInvoiceException;
use App\Models\Invoice;
use App\Support\CountryCode;
use DateTime;
use horstoeko\zugferd\ZugferdDocumentBuilder;
use horstoeko\zugferd\ZugferdDocumentPdfMerger;
use horstoeko\zugferd\ZugferdProfiles;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * ZUGFeRD 2.x / Factur-X e-invoice, profile EN16931: builds the CII XML and
 * embeds it into the Chrome-rendered invoice PDF (hybrid PDF/A-3).
 */
class EInvoice
{
    /** BT-120 for Kleinunternehmer. There is no VATEX code for § 19 UStG, the text alone satisfies BR-E-10. */
    public const SMALL_BUSINESS_REASON = 'Kleinunternehmer gemäß § 19 UStG';

    /**
     * Build the EN16931 CII XML for an invoice whose relations (customer,
     * items, workLogs.project) are loaded.
     *
     * @param  array<string, mixed>  $settings  key/value settings, customer overrides already applied
     *
     * @throws EInvoiceException when the settings cannot produce a valid EN16931 invoice
     */
    public function buildXml(Invoice $invoice, array $settings, ?InvoiceCalculation $calculation = null): string
    {
        $calculation ??= InvoiceCalculation::for($invoice, $settings);
        [$category, $reason] = $this->taxCategory($calculation);

        $sellerCountry = $this->string($settings, 'company_country_code') ?: 'DE';
        $vatId = $this->sellerVatId($settings);
        $taxNumber = $this->sellerTaxNumber($settings, $vatId);
        if ($vatId === null && $taxNumber === null) {
            throw new EInvoiceException('E-invoice needs the seller VAT ID or tax number (Steuernummer). Set one in Settings > Company.');
        }

        $document = ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_EN16931);
        $document->setDocumentInformation(
            (string) $invoice->invoice_number,
            '380',
            new DateTime($invoice->issue_date->toDateString()),
            $this->string($settings, 'currency_code') ?: 'EUR',
        );

        // Seller (BG-4). Without a VAT ID the tax number is also the seller identifier (BT-29), since BR-CO-26 needs BT-29, BT-30 or BT-31.
        $document->setDocumentSeller($this->string($settings, 'company_name') ?: 'Company', $vatId === null ? $taxNumber : null)
            ->setDocumentSellerAddress(
                trim($this->string($settings, 'company_address_street').' '.$this->string($settings, 'company_address_number')) ?: null,
                null,
                null,
                $this->string($settings, 'company_address_zipcode') ?: null,
                $this->string($settings, 'company_address_city') ?: null,
                $sellerCountry,
            );
        if ($vatId !== null) {
            $document->addDocumentSellerVATRegistrationNumber($vatId);
        }
        if ($taxNumber !== null) {
            $document->addDocumentSellerTaxNumber($taxNumber);
        }
        $email = $this->string($settings, 'company_email');
        $phone = $this->string($settings, 'company_phone');
        if ($email !== '' || $phone !== '') {
            $document->setDocumentSellerContact(null, null, $phone ?: null, null, $email ?: null);
        }
        if ($email !== '') {
            $document->setDocumentSellerCommunication('EM', $email);
        }

        // Buyer (BG-7)
        $customer = $invoice->customer;
        $buyerCountry = CountryCode::resolve($customer?->country);
        if ($buyerCountry === null) {
            Log::warning('E-invoice: unknown customer country, using seller country', [
                'invoice' => $invoice->invoice_number,
                'customer_id' => $customer?->id,
                'country' => $customer?->country,
            ]);
            $buyerCountry = $sellerCountry;
        }
        $document->setDocumentBuyer($customer->name ?? 'Customer')
            ->setDocumentBuyerAddress(
                $customer?->address_line_1 ?: null,
                $customer?->address_line_2 ?: null,
                null,
                $customer?->postcode ?: null,
                $customer?->city ?: null,
                $buyerCountry,
                $customer?->state ?: null,
            );
        $buyerVat = strtoupper(str_replace(' ', '', (string) $customer?->vat_number));
        // BR-CO-9: VAT identifiers carry a country prefix
        if (preg_match('/^[A-Z]{2}[0-9A-Z+*.]{2,12}$/', $buyerVat)) {
            $document->addDocumentBuyerTaxRegistration('VA', $buyerVat);
        }

        // Service period (BG-14) from the work log dates
        // work_logs.date is not cast, it arrives as a string (or Carbon for preview samples)
        $dates = $invoice->workLogs->map(fn ($log) => Carbon::make($log->date)?->toDateString())->filter()->sort()->values();
        if ($dates->isNotEmpty()) {
            $document->setDocumentBillingPeriod(new DateTime($dates->first()), new DateTime($dates->last()), null);
        }
        // Actual delivery date (BT-72): end of the service period, else the issue date.
        // Also keeps ApplicableHeaderTradeDelivery from being empty (PEPPOL-EN16931-R008).
        $document->setDocumentSupplyChainEvent(new DateTime($dates->last() ?? $invoice->issue_date->toDateString()));

        // Payment terms text + due date (BT-20, BT-9); due_date is NOT NULL, so BR-CO-25 always holds
        $terms = $this->string($settings, 'invoice_payment_terms');
        $document->addDocumentPaymentTerm($terms ?: null, new DateTime($invoice->due_date->toDateString()));

        // Payment means 58 = SEPA credit transfer; BR-61 needs the IBAN, so no IBAN means no BG-16
        $iban = strtoupper(str_replace(' ', '', $this->string($settings, 'company_iban')));
        if ($iban !== '') {
            $bic = strtoupper(str_replace(' ', '', $this->string($settings, 'company_bic')));
            $document->addDocumentPaymentMeanToCreditTransfer($iban, $this->string($settings, 'company_name') ?: null, null, $bic ?: null, (string) $invoice->invoice_number);
        }

        // Lines (BG-25)
        $lineId = 0;
        foreach ($calculation->workLogGroups as $projectName => $lines) {
            foreach ($lines as $line) {
                $log = $line['work_log'];
                $description = trim((string) $log->description);
                $document->addNewPosition((string) ++$lineId)
                    ->setDocumentPositionProductDetails($this->firstLine($description) ?: (string) $projectName, $description ?: null)
                    ->setDocumentPositionNetPrice($line['rate'])
                    ->setDocumentPositionQuantity($line['hours'], 'HUR')
                    ->addDocumentPositionTax($category, 'VAT', $calculation->taxRate)
                    ->setDocumentPositionLineSummation($line['total']);
                $date = Carbon::make($log->date);
                if ($date !== null) {
                    $document->setDocumentPositionBillingPeriod($date->copy()->startOfDay(), $date->copy()->startOfDay());
                }
            }
        }
        foreach ($calculation->items as $line) {
            $description = trim((string) $line['item']->description);
            // BR-27: net price must not be negative, so a discount line carries the sign on the quantity
            $negative = $line['unit_price'] < 0;
            $document->addNewPosition((string) ++$lineId)
                ->setDocumentPositionProductDetails($this->firstLine($description) ?: '-', $description ?: null)
                ->setDocumentPositionNetPrice(abs($line['unit_price']))
                ->setDocumentPositionQuantity($negative ? -$line['quantity'] : $line['quantity'], 'C62')
                ->addDocumentPositionTax($category, 'VAT', $calculation->taxRate)
                ->setDocumentPositionLineSummation($line['total']);
        }

        // VAT breakdown (BG-23) and totals (BG-22)
        $document->addDocumentTax($category, 'VAT', $calculation->net, $calculation->tax, $calculation->taxRate, $reason);
        $document->setDocumentSummation(
            $calculation->gross,
            $calculation->gross,
            $calculation->net,
            0.0,
            0.0,
            $calculation->net,
            $calculation->tax,
            null,
            0.0,
        );

        return $document->getContent();
    }

    /**
     * Embed the XML into a PDF (horstoeko names the attachment factur-x.xml for EN16931)
     */
    public function embed(string $pdfContent, string $xml): string
    {
        return (new ZugferdDocumentPdfMerger($xml, $pdfContent))
            ->setAdditionalCreatorTool('ClientLedger')
            ->generateDocument()
            ->downloadString();
    }

    /**
     * Seller VAT ID (BT-31) if company_vat_id looks like one. Prod stores a
     * Steuernummer ("12345/67890") in that field; anything that is not a
     * VAT ID format is treated as tax number instead.
     *
     * @param  array<string, mixed>  $settings
     */
    public function sellerVatId(array $settings): ?string
    {
        $value = strtoupper(str_replace(' ', '', $this->string($settings, 'company_vat_id')));
        $valid = str_starts_with($value, 'DE')
            ? preg_match('/^DE[0-9]{9}$/', $value)
            : preg_match('/^(EL|[A-Z]{2})[0-9A-Z+*]{2,12}$/', $value);

        return $valid ? $value : null;
    }

    /**
     * Seller tax number (BT-32): company_tax_number, else a non-VAT-ID company_vat_id
     *
     * @param  array<string, mixed>  $settings
     */
    private function sellerTaxNumber(array $settings, ?string $vatId): ?string
    {
        $taxNumber = $this->string($settings, 'company_tax_number');
        if ($taxNumber === '' && $vatId === null) {
            $taxNumber = $this->string($settings, 'company_vat_id');
        }

        return $taxNumber !== '' ? $taxNumber : null;
    }

    /**
     * VAT category (BT-118/BT-151) and exemption reason (BT-120)
     *
     * @return array{0: string, 1: string|null}
     */
    private function taxCategory(InvoiceCalculation $calculation): array
    {
        if ($calculation->smallBusiness) {
            return ['E', self::SMALL_BUSINESS_REASON];
        }
        if ($calculation->taxRate > 0) {
            return ['S', null];
        }

        // Category S at 0 % is invalid (BR-S-05); which other category applies is a tax decision, not a guess
        throw new EInvoiceException('E-invoice: tax rate is 0 % but "Kleinunternehmer (§ 19 UStG)" is off. Turn it on or set a tax rate in Settings.');
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function string(array $settings, string $key): string
    {
        $value = $settings[$key] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * Item name (BT-153): first line of the description, shortened; the full text goes to BT-154
     */
    private function firstLine(string $text): string
    {
        return Str::limit(trim(strtok($text, "\n") ?: ''), 100);
    }
}
