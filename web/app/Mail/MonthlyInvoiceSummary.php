<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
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
}
