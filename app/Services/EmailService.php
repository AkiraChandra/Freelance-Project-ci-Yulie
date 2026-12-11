<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class EmailService
{
    public function send(string $recipient, string $subject, string $html, string $text, string $key): bool
    {
        $config = config('services.resend');

        if (blank($config['key']) || blank($config['from_email'])) {
            Log::warning('Resend configuration is incomplete.');
            return false;
        }

        try {
            $response = Http::withToken($config['key'])
                ->withHeaders(['Idempotency-Key' => $key])
                ->connectTimeout(2)
                ->timeout(4)
                ->retry(2, 200, fn ($exception) => $exception instanceof ConnectionException
                    || ($exception instanceof RequestException && $exception->response->serverError()), throw: false)
                ->post('https://api.resend.com/emails', [
                    'from' => "{$config['from_name']} <{$config['from_email']}>",
                    'to' => [$recipient],
                    'subject' => $subject,
                    'html' => $html,
                    'text' => $text,
                ]);

            if (! $response->successful()) {
                Log::warning('Resend rejected email delivery.', ['status' => $response->status()]);
            }

            return $response->successful();
        } catch (ConnectionException) {
            Log::warning('Resend connection failed.');

            return false;
        }
    }
}
