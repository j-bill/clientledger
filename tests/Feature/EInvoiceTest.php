<?php

namespace Tests\Feature;

use App\Http\Middleware\Require2FASetup;
use App\Http\Middleware\Verify2FA;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Project;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkLog;
use App\Services\EInvoice;
use App\Support\CountryCode;
use horstoeko\zugferd\ZugferdDocumentPdfReader;
use horstoeko\zugferd\ZugferdDocumentReader;
use horstoeko\zugferd\ZugferdXsdValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use SimpleXMLElement;
use Spatie\LaravelPdf\Facades\Pdf;
use Tests\TestCase;

class EInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([Require2FASetup::class, Verify2FA::class]);
        $this->admin = User::factory()->create(['role' => 'admin']);
        Storage::fake('local');
        // Fake Chrome: generatePdfContent() returns a minimal valid PDF the merger can embed into
        Pdf::fake();

        $this->settings([
            'company_name' => 'Muster Consulting',
            'company_address_street' => 'Musterweg',
            'company_address_number' => '1',
            'company_address_zipcode' => '89073',
            'company_address_city' => 'Ulm',
            'company_country_code' => 'DE',
            'company_email' => 'rechnung@muster.example',
            'company_iban' => 'DE89370400440532013000',
            'company_bic' => 'DEUTDEFF',
            'currency_code' => 'EUR',
            'currency_symbol' => '€',
            'invoice_payment_terms' => 'Zahlbar innerhalb von 14 Tagen.',
        ]);
    }

    public function test_small_business_invoice_embeds_exempt_xml_matching_the_total(): void
    {
        $this->settings([
            'company_small_business' => '1',
            'tax_rate' => '19',
            // Prod case: Steuernummer stored in the VAT ID field
            'company_vat_id' => '88121/16007',
        ]);
        $invoice = $this->invoiceWithWorkLogs('Deutschland', [[1.25, 95.55, '2026-11-03'], [2.5, 80, '2026-11-17']]);

        $this->actingAs($this->admin)->postJson("/api/invoices/{$invoice->id}/generate-pdf")->assertOk();

        $pdf = $this->storedPdf($invoice);
        $this->assertStringContainsString('factur-x.xml', $pdf);
        $xml = $this->validXml($pdf);

        // E with § 19 reason (BR-E-10), rate 0, no tax
        $this->assertSame(['E', 'E'], $this->values($xml, '//ram:IncludedSupplyChainTradeLineItem//ram:CategoryCode'));
        $this->assertSame('E', $this->value($xml, '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:CategoryCode'));
        $this->assertSame(EInvoice::SMALL_BUSINESS_REASON, $this->value($xml, '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:ExemptionReason'));
        $this->assertSame('0.00', $this->value($xml, '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:RateApplicablePercent'));

        // 1.25 h x 95.55 = 119.4375 -> 119.44; 2.5 h x 80 = 200.00
        $this->assertSame(['119.44', '200.00'], $this->values($xml, '//ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount'));
        $this->assertSame(['HUR', 'HUR'], $this->values($xml, '//ram:BilledQuantity/@unitCode'));
        $this->assertTotals($xml, '319.44', '0.00', '319.44');
        $this->assertSame((float) $invoice->total_amount, (float) $this->value($xml, '//ram:DuePayableAmount'));

        // Steuernummer from the VAT ID field: FC registration + seller ID (BR-CO-26), no VA
        $this->assertSame(['FC'], $this->values($xml, '//ram:SellerTradeParty/ram:SpecifiedTaxRegistration/ram:ID/@schemeID'));
        $this->assertSame('88121/16007', $this->value($xml, '//ram:SellerTradeParty/ram:ID'));

        // Service period from the work log dates, payment means 58 with IBAN, due date
        $this->assertSame(['20261103', '20261117'], $this->values($xml, '//ram:ApplicableHeaderTradeSettlement/ram:BillingSpecifiedPeriod//udt:DateTimeString'));
        $this->assertSame('58', $this->value($xml, '//ram:SpecifiedTradeSettlementPaymentMeans/ram:TypeCode'));
        $this->assertSame('DE89370400440532013000', $this->value($xml, '//ram:IBANID'));
        $this->assertSame('20261215', $this->value($xml, '//ram:DueDateDateTime/udt:DateTimeString'));

        // The PDF shows the same figures and the § 19 note
        Pdf::assertSee(['319.44', '0.00%', __('notifications.invoice.small_business_note')]);
    }

    public function test_standard_rate_invoice_uses_category_s_with_tax_correct_to_the_cent(): void
    {
        $this->settings(['tax_rate' => '19', 'company_vat_id' => 'DE123456789', 'company_small_business' => '0']);
        // 1.33 h x 77.77 = 103.4341 -> 103.43; 0.75 h x 101.01 = 75.7575 -> 75.76
        $invoice = $this->invoiceWithWorkLogs('Germany', [[1.33, 77.77, '2026-11-02'], [0.75, 101.01, '2026-11-04']]);
        InvoiceItem::create(['invoice_id' => $invoice->id, 'description' => 'Domain', 'quantity' => 1, 'unit_price' => 12.5]);
        InvoiceItem::create(['invoice_id' => $invoice->id, 'description' => 'Rabatt', 'quantity' => 1, 'unit_price' => -10]);

        $this->actingAs($this->admin)->postJson("/api/invoices/{$invoice->id}/generate-pdf")->assertOk();

        $xml = $this->validXml($this->storedPdf($invoice));

        $this->assertSame(['S', 'S', 'S', 'S'], $this->values($xml, '//ram:IncludedSupplyChainTradeLineItem//ram:CategoryCode'));
        $this->assertSame('19.00', $this->value($xml, '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:RateApplicablePercent'));
        $this->assertSame([], $this->values($xml, '//ram:ExemptionReason'));
        // Net 103.43 + 75.76 + 12.50 - 10.00 = 181.69; tax 181.69 x 19 % = 34.5211 -> 34.52
        $this->assertTotals($xml, '181.69', '34.52', '216.21');
        // Discount: positive net price (BR-27), negative quantity, manual items as C62
        $this->assertSame(['HUR', 'HUR', 'C62', 'C62'], $this->values($xml, '//ram:BilledQuantity/@unitCode'));
        $this->assertSame('-1.00', $this->values($xml, '//ram:BilledQuantity')[3]);
        $this->assertSame('10.00', $this->values($xml, '//ram:NetPriceProductTradePrice/ram:ChargeAmount')[3]);
        $this->assertSame(['VA'], $this->values($xml, '//ram:SellerTradeParty/ram:SpecifiedTaxRegistration/ram:ID/@schemeID'));

        Pdf::assertSee(['181.69', '34.52', '216.21']);
    }

    public function test_customer_country_free_text_maps_to_iso_code(): void
    {
        $this->settings(['tax_rate' => '19', 'company_vat_id' => 'DE123456789', 'company_country_code' => 'AT']);
        $invoice = $this->invoiceWithWorkLogs('Deutschland', [[1, 100, '2026-11-02']]);

        $this->actingAs($this->admin)->postJson("/api/invoices/{$invoice->id}/generate-pdf")->assertOk();

        $xml = $this->validXml($this->storedPdf($invoice));
        $this->assertSame('DE', $this->value($xml, '//ram:BuyerTradeParty/ram:PostalTradeAddress/ram:CountryID'));
        $this->assertSame('AT', $this->value($xml, '//ram:SellerTradeParty/ram:PostalTradeAddress/ram:CountryID'));

        $this->assertSame('AT', CountryCode::resolve(' Österreich '));
        $this->assertSame('CH', CountryCode::resolve('Schweiz'));
        $this->assertSame('GB', CountryCode::resolve('UK'));
        $this->assertSame('US', CountryCode::resolve('USA'));
        $this->assertSame('FR', CountryCode::resolve('fr'));
        $this->assertNull(CountryCode::resolve('Atlantis'));
        $this->assertNull(CountryCode::resolve('XX'));
        $this->assertNull(CountryCode::resolve(null));
    }

    public function test_unknown_customer_country_falls_back_to_seller_country(): void
    {
        $this->settings(['tax_rate' => '19', 'company_vat_id' => 'DE123456789']);
        $invoice = $this->invoiceWithWorkLogs('Atlantis', [[1, 100, '2026-11-02']]);
        $log = Log::spy();

        $this->actingAs($this->admin)->postJson("/api/invoices/{$invoice->id}/generate-pdf")->assertOk();

        $xml = $this->validXml($this->storedPdf($invoice));
        $this->assertSame('DE', $this->value($xml, '//ram:BuyerTradeParty/ram:PostalTradeAddress/ram:CountryID'));
        $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => str_contains($message, 'unknown customer country') && $context['country'] === 'Atlantis')->once();
    }

    public function test_zero_rate_without_small_business_is_rejected_and_keeps_the_old_pdf(): void
    {
        $this->settings(['tax_rate' => '0', 'company_small_business' => '0', 'company_vat_id' => 'DE123456789']);
        $invoice = $this->invoiceWithWorkLogs('DE', [[1, 100, '2026-11-02']]);
        Storage::put('invoices/old.pdf', 'old pdf');
        $invoice->update(['pdf_path' => 'invoices/old.pdf']);

        $this->actingAs($this->admin)->postJson("/api/invoices/{$invoice->id}/generate-pdf")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'E-invoice: tax rate is 0 % but "Kleinunternehmer (§ 19 UStG)" is off. Turn it on or set a tax rate in Settings.']);

        Storage::assertExists('invoices/old.pdf');
        $this->assertSame('invoices/old.pdf', $invoice->fresh()?->pdf_path);
    }

    public function test_xml_embeds_into_a_real_chrome_pdf(): void
    {
        // Fixture rendered by Chrome (Browsershot) from the preview sample, so FPDI sees real Skia compression
        $chromePdf = (string) file_get_contents(base_path('tests/fixtures/chrome-invoice.pdf'));
        $invoice = $this->invoiceWithWorkLogs('DE', [[2, 90, '2026-11-02']]);
        $settings = ['company_name' => 'Muster Consulting', 'company_small_business' => '1', 'company_tax_number' => '30/123/45678'];
        $eInvoice = new EInvoice;
        $hybrid = $eInvoice->embed($chromePdf, $eInvoice->buildXml($invoice->load(['customer', 'items', 'workLogs.project']), $settings));

        $xml = $this->validXml($hybrid);
        $this->assertSame((string) $invoice->invoice_number, $this->value($xml, '//rsm:ExchangedDocument/ram:ID'));
        $this->assertTotals($xml, '180.00', '0.00', '180.00');
    }

    public function test_small_business_sets_api_tax_rate_to_zero(): void
    {
        $this->settings(['tax_rate' => '19', 'company_small_business' => '1']);
        $this->assertSame(0.0, Invoice::currentTaxRate());
    }

    public function test_e_invoice_settings_are_validated_and_normalized(): void
    {
        $this->actingAs($this->admin)->postJson('/api/settings/batch', ['company_iban' => 'DE89 3704 0044 0532 0130 01'])
            ->assertStatus(422);
        $this->actingAs($this->admin)->postJson('/api/settings/batch', ['company_country_code' => 'XX'])
            ->assertStatus(422);
        $this->actingAs($this->admin)->postJson('/api/settings/batch', ['company_bic' => 'NOPE'])
            ->assertStatus(422);

        $this->actingAs($this->admin)->postJson('/api/settings/batch', [
            'company_iban' => 'de89 3704 0044 0532 0130 00',
            'company_bic' => 'deutdeff',
            'company_country_code' => 'at',
            'company_small_business' => true,
            'company_tax_number' => '30/123/45678',
        ])->assertOk();

        $this->assertSame('DE89370400440532013000', Setting::where('key', 'company_iban')->value('value'));
        $this->assertSame('DEUTDEFF', Setting::where('key', 'company_bic')->value('value'));
        $this->assertSame('AT', Setting::where('key', 'company_country_code')->value('value'));
        $this->assertSame('1', Setting::where('key', 'company_small_business')->value('value'));
    }

    /**
     * @param  array<string, string>  $values
     */
    private function settings(array $values): void
    {
        foreach ($values as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        }
    }

    /**
     * @param  list<array{0: float, 1: float, 2: string}>  $logs  [hours, customer rate, date]
     */
    private function invoiceWithWorkLogs(string $country, array $logs): Invoice
    {
        $customer = Customer::factory()->create([
            'name' => 'Beispiel AG',
            'address_line_1' => 'Hauptstraße 5',
            'postcode' => '10115',
            'city' => 'Berlin',
            'country' => $country,
            'vat_number' => null,
        ]);
        $project = Project::factory()->create(['customer_id' => $customer->id, 'name' => 'Relaunch']);

        $invoice = Invoice::factory()->create([
            'customer_id' => $customer->id,
            'invoice_number' => 'RE-'.fake()->unique()->numberBetween(1000, 9999),
            'issue_date' => '2026-12-01',
            'due_date' => '2026-12-15',
            'total_amount' => 0,
        ]);

        $total = 0;
        foreach ($logs as [$hours, $rate, $date]) {
            $log = WorkLog::factory()->create([
                'user_id' => $this->admin->id,
                'project_id' => $project->id,
                'date' => $date,
                'hours_worked' => $hours,
                'hourly_rate' => $rate,
                // Freelancer pay must never end up on the invoice
                'user_hourly_rate' => 999,
                'billable' => true,
            ]);
            $invoice->workLogs()->attach($log->id);
            $total += round($hours * $rate, 2);
        }
        $invoice->update(['total_amount' => $total]);

        return $invoice;
    }

    /**
     * Extract the embedded XML, read it with horstoeko and validate it against the EN16931 XSD
     */
    private function validXml(string $pdf): SimpleXMLElement
    {
        $reader = ZugferdDocumentPdfReader::readAndGuessFromContent($pdf);
        $this->assertSame('en16931', $reader->getProfileDefinitionParameter('name'));

        $content = ZugferdDocumentPdfReader::getXmlFromContent($pdf);
        $validator = (new ZugferdXsdValidator(ZugferdDocumentReader::readAndGuessFromContent($content)))->validate();
        $this->assertFalse($validator->hasValidationErrors(), implode("\n", $validator->validationErrors()));

        $xml = new SimpleXMLElement($content);
        $xml->registerXPathNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
        $xml->registerXPathNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
        $xml->registerXPathNamespace('udt', 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100');

        return $xml;
    }

    /**
     * EN16931 BR-CO-10/13/14/15/16 arithmetic (no schematron runs in tests, so check it here)
     */
    private function assertTotals(SimpleXMLElement $xml, string $net, string $tax, string $gross): void
    {
        $lines = array_sum(array_map(fn (string $v): int => (int) round((float) $v * 100), $this->values($xml, '//ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount')));
        $summation = '//ram:SpecifiedTradeSettlementHeaderMonetarySummation/';

        $this->assertSame($net, number_format($lines / 100, 2, '.', ''), 'sum of lines');
        $this->assertSame($net, $this->value($xml, $summation.'ram:LineTotalAmount'));
        $this->assertSame($net, $this->value($xml, $summation.'ram:TaxBasisTotalAmount'));
        $this->assertSame($net, $this->value($xml, '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:BasisAmount'));
        $this->assertSame($tax, $this->value($xml, $summation.'ram:TaxTotalAmount'));
        $this->assertSame($tax, $this->value($xml, '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:CalculatedAmount'));
        $this->assertSame($gross, $this->value($xml, $summation.'ram:GrandTotalAmount'));
        $this->assertSame($gross, $this->value($xml, $summation.'ram:DuePayableAmount'));
    }

    private function storedPdf(Invoice $invoice): string
    {
        $path = $invoice->fresh()?->pdf_path;
        $this->assertIsString($path);

        return (string) Storage::get($path);
    }

    private function value(SimpleXMLElement $xml, string $path): ?string
    {
        return $this->values($xml, $path)[0] ?? null;
    }

    /**
     * @return list<string>
     */
    private function values(SimpleXMLElement $xml, string $path): array
    {
        return array_values(array_map(fn (SimpleXMLElement $node): string => (string) $node, $xml->xpath($path) ?: []));
    }
}
