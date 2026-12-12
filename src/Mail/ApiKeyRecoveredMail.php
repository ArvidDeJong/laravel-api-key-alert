<?php

namespace Darvis\LaravelApiKeyAlert\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class ApiKeyRecoveredMail extends Mailable
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public string $service,
        public ?string $failedSince = null,
        public array $context = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('api-key-alert::mail.recovered.'.($this->key() !== null ? 'subject_with_key' : 'subject'), [
                'app' => (string) config('app.name'),
                'key' => (string) $this->key(),
                'service' => $this->service,
            ]),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'api-key-alert::mail.recovered');
    }

    /**
     * The name of the key that failed, such as "GOOGLE_KEY_PHP", when known.
     */
    public function key(): ?string
    {
        $key = $this->context['key'] ?? null;

        return is_string($key) && $key !== '' ? $key : null;
    }
}
