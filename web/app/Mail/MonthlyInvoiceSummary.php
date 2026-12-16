<?php

namespace App\Mail;

use App\Billing\MonthlyReport;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class MonthlyInvoiceSummary extends Mailable
{
    public function __construct(public array $data) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Monthly Invoice Summary, '.$this->data['month']->format('F Y'));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.monthly-summary', with: $this->data);
    }

    /** The same spreadsheet accounts sent from Glide: every line due in the month. */
    public function attachments(): array
    {
        $month = $this->data['month'];
        try {
            $path = MonthlyReport::build($month);
        } catch (\Throwable $e) {
            report($e); // e.g. the server's PHP has no zip extension: send the summary without the file

            return [];
        }

        return [Attachment::fromPath($path)->as(MonthlyReport::fileName($month))
            ->withMime('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')];
    }
}
