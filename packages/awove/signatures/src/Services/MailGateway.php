<?php

namespace Awove\Signatures\Services;

use Illuminate\Support\Facades\Mail;

/** Reuses the installation Resend SDK/config with provider-level retry deduplication. */
class MailGateway
{
    public function configured(): bool
    {
        if (app()->environment('testing', 'local') && in_array(config('mail.default'), ['array', 'smtp'], true)) {
            return true;
        }

        return config('mail.default') === 'resend' && filled(config('services.resend.key')) && str_starts_with(config('app.url'), 'https://');
    }

    public function send(string $to, string $subject, #[\SensitiveParameter] string $html, string $key): array
    {
        if (! $this->configured() || config('mail.default') === 'log') {
            throw new \RuntimeException('A non-logging mail transport is required for signing credentials.');
        }
        if (config('mail.default') === 'resend') {
            $from = config('mail.from');
            $result = \Resend::client(config('services.resend.key'))->emails->send([
                'from' => $from['name'].' <'.$from['address'].'>', 'to' => [$to], 'subject' => $subject, 'html' => $html,
                'tags' => [['name' => 'base_signature_outbox', 'value' => $key]],
            ], ['idempotency_key' => $key]);

            return ['provider' => 'resend', 'id' => $result->id];
        }
        if (! app()->environment('testing', 'local') || ! in_array(config('mail.default'), ['array', 'smtp'], true)) {
            throw new \RuntimeException('This mail transport is not configured for Signatures.');
        }
        $sent = Mail::html($html, fn ($message) => $message->to($to)->subject($subject));

        return ['provider' => (string) config('mail.default'), 'id' => $sent?->getMessageId()];
    }
}
