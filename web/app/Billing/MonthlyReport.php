<?php

namespace App\Billing;

use App\Models\InvoiceLine;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

/**
 * The monthly report accounts sent from Glide (Monthly_Report_<Mon><Year>.xlsx): every billing line due
 * in the month, with when it was invoiced and paid, and "Formula Duration" = days from the invoice due
 * date to the day the invoice was first recorded ("No Data" if not invoiced yet).
 */
class MonthlyReport
{
    public const HEADINGS = [
        'Equipment ID', 'Client', 'Start Date', 'End Date', 'Invoice Due Date', 'Inv. No.', 'Amount to invoice',
        'Actual Amount Invoiced', 'Actual Invoice Date', 'Invoiced Date Update', 'Invoice Date First Update',
        'Actual Payment Received Date', 'Payment Received Update Date', 'Formula Duration',
    ];

    public static function fileName(CarbonImmutable $month): string
    {
        return 'Monthly_Report_'.$month->format('MY').'.xlsx';
    }

    /** @return Collection<int, InvoiceLine> */
    public static function lines(CarbonImmutable $month)
    {
        return InvoiceLine::with('job')
            ->whereBetween('due_date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
            ->orderBy('due_date')->orderBy('machine_unit_id')->orderBy('id')->get();
    }

    public static function duration(InvoiceLine $l): int|string
    {
        if (! $l->invoice_first_at) {
            return 'No Data';
        }

        return (int) $l->due_date->startOfDay()->diffInDays($l->invoice_first_at->copy()->startOfDay(), false);
    }

    /** Writes the report to a temporary file and returns its path. */
    public static function build(CarbonImmutable $month): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rt-report-');
        $options = new Options;
        $options->setColumnWidth(13, 1, 3, 4, 5, 6);
        $options->setColumnWidth(36, 2);
        $options->setColumnWidth(15, 7, 8, 9, 12);
        $options->setColumnWidth(20, 10, 11, 13);
        $options->setColumnWidth(12, 14);
        $writer = new Writer($options);
        $writer->openToFile($path);

        $head = (new Style)->setFontBold();
        $date = (new Style)->setFormat('dd/mm/yyyy');
        $stamp = (new Style)->setFormat('dd/mm/yyyy hh:mm');
        $money = (new Style)->setFormat('#,##0.00;(#,##0.00);"-"');
        $cell = function ($v, ?Style $style = null) {
            if ($v === null || $v === '') {
                return Cell::fromValue('');
            }

            return Cell::fromValue($v instanceof DateTimeInterface ? \DateTimeImmutable::createFromInterface($v) : $v, $style);
        };

        $writer->addRow(Row::fromValues(self::HEADINGS, $head));
        foreach (self::lines($month) as $l) {
            // Glide lines carry the job dates they were made with; app lines take them from the job.
            $start = $l->glide_row_id ? $l->period_start : ($l->job->start_date ?? $l->period_start);
            $end = $l->glide_row_id ? $l->period_end : ($l->job->end_date ?? $l->period_end);
            $writer->addRow(new Row([
                $cell($l->machine_unit_id), $cell($l->client_name), $cell($start, $date), $cell($end, $date),
                $cell($l->due_date, $date), $cell($l->invoice_no),
                $cell($l->amount_to_invoice !== null ? (float) $l->amount_to_invoice : null, $money),
                $cell($l->invoiced_amount !== null ? (float) $l->invoiced_amount : null, $money),
                $cell($l->invoice_date, $date), $cell($l->invoice_updated_at, $stamp), $cell($l->invoice_first_at, $stamp),
                $cell($l->payment_date, $date), $cell($l->payment_updated_at, $stamp), $cell(self::duration($l)),
            ]));
        }
        $writer->close();

        return $path;
    }
}
