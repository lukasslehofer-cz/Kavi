<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Ověření tokenu reCAPTCHA v3 z formulářů (kontakt, registrace, Pro firmy).
 *
 * Klíč je jeden pro všechny weby, takže každá doména (kavi.cz, kavibox.com,
 * kavibox.sk) musí být v seznamu domén klíče v administraci reCAPTCHA.
 * Jinak Google token odmítne a v logu je 'hostname' a 'error_codes'.
 */
class RecaptchaService
{
    /**
     * @param  string  $form  název formuláře do logu (contact, register, corporate)
     * @param  array  $logContext  další údaje do logu při neúspěchu
     */
    public function passes(Request $request, string $form, array $logContext = []): bool
    {
        if (! config('services.recaptcha.secret_key')) {
            return true;
        }

        $context = ['form' => $form, 'site' => $request->getHost(), 'ip' => $request->ip()] + $logContext;

        $token = $request->input('recaptcha_token');
        if (! $token) {
            Log::warning('reCAPTCHA token missing', $context);

            return false;
        }

        try {
            $data = Http::asForm()->timeout(10)->post('https://www.google.com/recaptcha/api/siteverify', [
                'secret' => config('services.recaptcha.secret_key'),
                'response' => $token,
                'remoteip' => $request->ip(),
            ])->json();
        } catch (\Throwable $e) {
            Log::error('reCAPTCHA request failed', $context + ['error' => $e->getMessage()]);

            return false;
        }

        if (empty($data['success']) || ($data['score'] ?? 0) < config('services.recaptcha.min_score', 0.5)) {
            Log::warning('reCAPTCHA failed', $context + [
                'score' => $data['score'] ?? null,
                'action' => $data['action'] ?? null,
                'hostname' => $data['hostname'] ?? null,
                'error_codes' => $data['error-codes'] ?? null,
            ]);

            return false;
        }

        return true;
    }
}
