<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

/** The daily "To invoice" email: see DailySummary. */
class InvoiceSummary extends Mailable
{
    public function __construct(public Collection $today, public Collection $late, public int $mmhe) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'To invoice, '.today()->format('j M Y').': '.$this->today->count().' due today'.($this->late->isNotEmpty() ? ', '.$this->late->count().' late' : ''));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.invoice-summary');
    }
}
