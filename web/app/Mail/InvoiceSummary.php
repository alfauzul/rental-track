<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

/** The "To invoice" email: see DailySummary. */
class InvoiceSummary extends Mailable
{
    public function __construct(public Collection $today, public Collection $late, public int $mmhe, public Collection $new) {}

    public function envelope(): Envelope
    {
        $one = $this->new->first();

        return new Envelope(subject: match ($this->new->count()) {
            0 => 'To invoice, '.today()->format('j M Y').': '.$this->today->count().' due today'.($this->late->isNotEmpty() ? ', '.$this->late->count().' late' : ''),
            1 => 'To invoice: '.trim(preg_replace('/\s+/', ' ', implode(', ', array_filter([$one->client_name, $one->machine_unit_id])))),
            default => 'To invoice, '.today()->format('j M Y').': '.$this->new->count().' new',
        });
    }

    public function content(): Content
    {
        return new Content(view: 'mail.invoice-summary');
    }
}
