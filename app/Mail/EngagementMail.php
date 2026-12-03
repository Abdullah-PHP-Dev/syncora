<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * A Platform Engagement email in the shared branded layout, with the category's signed
 * one-click unsubscribe (RFC 8058 List-Unsubscribe / List-Unsubscribe-Post).
 */
class EngagementMail extends Mailable
{
    use Queueable;

    public function __construct(public array $layout, string $locale, public array $sender, public string $reference, public array $extraHeaders = [])
    {
        $this->locale($locale);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address($this->sender['email'], $this->sender['name']),
            replyTo: array_filter([$this->sender['reply_to'] ?? null]) ? [new Address($this->sender['reply_to'])] : [],
            subject: $this->layout['subject'],
        );
    }

    public function content(): Content
    {
        return new Content(html: 'emails.notifications.layout', text: 'emails.notifications.layout-text', with: $this->layout);
    }

    public function headers(): Headers
    {
        $headers = ['X-Entity-Ref-ID' => $this->reference] + $this->extraHeaders;
        if (! empty($this->layout['unsubscribe_url'])) {
            $headers['List-Unsubscribe'] = '<'.$this->layout['unsubscribe_url'].'>';
            $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
        }

        return new Headers(text: $headers);
    }
}
