<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

class InvoiceSummary extends Mailable
{
    public function __construct(public Collection $lines, public int $earlier) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Invoice Summary for Today, '.today()->format('j M Y').' ('.$this->lines->count().')');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.invoice-summary');
    }
}
