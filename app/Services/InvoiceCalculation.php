<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\WorkLog;

/**
 * Line items and totals of an invoice, shared by the PDF view and the
 * e-invoice XML so both always show the same figures.
 *
 * Every line is rounded to cents first and the totals are sums of the
 * rounded lines; tax is computed once on the net sum (EN16931 BR-CO-10,
 * BR-CO-15, BR-CO-17).
 */
final class InvoiceCalculation
{
    /**
     * @param  array<string, list<array{work_log: WorkLog, rate: float, hours: float, total: float}>>  $workLogGroups  keyed by project name
     * @param  list<array{item: InvoiceItem, quantity: float, unit_price: float, total: float}>  $items
     */
    private function __construct(
        public readonly array $workLogGroups,
        public readonly array $items,
        public readonly float $net,
        public readonly float $taxRate,
        public readonly float $tax,
        public readonly float $gross,
        public readonly bool $smallBusiness,
    ) {}

    /**
     * @param  array<string, mixed>  $settings  key/value settings (tax_rate, company_small_business)
     */
    public static function for(Invoice $invoice, array $settings): self
    {
        $smallBusiness = self::isSmallBusiness($settings);
        $rateSetting = $settings['tax_rate'] ?? 0;
        // Kleinunternehmer (§ 19 UStG) never charge VAT, whatever tax_rate says
        $taxRate = $smallBusiness || ! is_numeric($rateSetting) ? 0.0 : (float) $rateSetting;

        $netCents = 0;
        $groups = [];
        foreach ($invoice->workLogs as $workLog) {
            // Customer side only: billing_rate = hourly_rate, else project, else customer rate
            $rate = $workLog->billing_rate;
            $hours = (float) ($workLog->hours_worked ?? 0);
            $cents = self::cents($hours * $rate);
            $netCents += $cents;
            $groups[$workLog->project->name ?? 'Ungrouped'][] = [
                'work_log' => $workLog,
                'rate' => $rate,
                'hours' => $hours,
                'total' => $cents / 100,
            ];
        }

        $items = [];
        foreach ($invoice->items as $item) {
            $quantity = (float) ($item->quantity ?? 0);
            $unitPrice = (float) ($item->unit_price ?? 0);
            $cents = self::cents($quantity * $unitPrice);
            $netCents += $cents;
            $items[] = [
                'item' => $item,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'total' => $cents / 100,
            ];
        }

        $taxCents = (int) round($netCents * $taxRate / 100);

        return new self(
            $groups,
            $items,
            $netCents / 100,
            $taxRate,
            $taxCents / 100,
            ($netCents + $taxCents) / 100,
            $smallBusiness,
        );
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    public static function isSmallBusiness(array $settings): bool
    {
        return in_array($settings['company_small_business'] ?? null, [true, 1, '1', 'true'], true);
    }

    /**
     * Sum of one project's lines (already rounded)
     *
     * @param  list<array{total: float}>  $lines
     */
    public static function sum(array $lines): float
    {
        return array_sum(array_map(fn (array $line): int => self::cents($line['total']), $lines)) / 100;
    }

    private static function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }
}
