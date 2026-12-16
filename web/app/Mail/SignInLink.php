<?php

namespace App\Mail;

use App\Models\Staff;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class SignInLink extends Mailable
{
    public function __construct(public Staff $staff, public string $url, public int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Rental Track sign-in link');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.sign-in', text: 'mail.sign-in-text');
    }
}
