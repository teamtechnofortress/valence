<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class AuthorizationCodeMail extends Mailable
{
    public function __construct(public string $code, public string $purposeLabel, public int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: config('wholesale.brand').' authorization code');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.authorization-code');
    }
}
