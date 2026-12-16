<?php

namespace App\Billing;

use App\Mail\MonthlyInvoiceSummary;
use App\Models\InvoiceLine;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Monthly invoice summary, sent on the 1st at 8 AM for the month just ended: what was invoiced,
 * paid and credited in that month, and what is still open today (to invoice, awaiting payment, overdue).
 */
class MonthlySummary
{
    public static function enabled(): bool
    {
        return Settings::get('invoice_monthly_enabled', '0') === '1';
    }

    /** @return list<string> */
    public static function recipients(): array
    {
        return Settings::emails(Settings::get('invoice_monthly_to'));
    }

    public static function data(CarbonImmutable $month): array
    {
        $from = $month->startOfMonth()->toDateString();
        $to = $month->endOfMonth()->toDateString();
        $sum = fn ($q, string $col) => ['n' => (clone $q)->count(), 'total' => (float) (clone $q)->sum($col)];

        $open = [];
        foreach (['to_be_invoiced' => 'amount_to_invoice', 'pending_payment' => 'invoiced_amount', 'payment_overdue' => 'invoiced_amount'] as $stage => $col) {
            $open[$stage] = $sum(InvoiceLine::atStage($stage), $col);
        }

        return [
            'month' => $month,
            'invoiced' => $sum(InvoiceLine::where('invoiced', true)->whereBetween('invoice_date', [$from, $to]), 'invoiced_amount'),
            'paid' => $sum(InvoiceLine::where('payment_received', true)->whereBetween('payment_date', [$from, $to]), 'invoiced_amount'),
            'credited' => $sum(InvoiceLine::where('cn_issued', true)->whereBetween('cn_date', [$from, $to]), 'cn_amount'),
            'open' => $open,
            'overdueByClient' => InvoiceLine::atStage('payment_overdue')
                ->select('client_name', DB::raw('COUNT(*) n'), DB::raw('SUM(net_amount) total'))
                ->groupBy('client_name')->orderByDesc('total')->limit(10)->get(),
        ];
    }

    /** Sends the summary for the given month (default: last month). Returns the number of people it went to. */
    public static function send(?CarbonImmutable $month = null, bool $evenIfOff = false): int
    {
        $to = self::recipients();
        if ((! $evenIfOff && ! self::enabled()) || ! $to) {
            return 0;
        }
        $month ??= CarbonImmutable::today()->subMonthNoOverflow();
        Mail::to($to)->send(new MonthlyInvoiceSummary(self::data($month)));

        return count($to);
    }
}
