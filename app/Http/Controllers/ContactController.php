<?php

namespace App\Http\Controllers;

use App\Support\DisposableEmailDomains;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

class ContactController extends Controller
{
    private const MIN_FORM_SUBMIT_SECONDS = 3;
    private const MAX_FORM_SUBMIT_SECONDS = 7200;

    /**
     * Show the contact page with an encrypted anti-bot timestamp token.
     */
    public function show()
    {
        $formToken = Crypt::encryptString(json_encode([
            'ts' => now()->timestamp,
            'ip' => request()->ip(),
        ]));

        return view('pages.contact', [
            'formToken' => $formToken,
        ]);
    }

    /**
     * Handle contact form submission with multi-layer anti-spam protection.
     */
    public function submit(Request $request)
    {
        // 1. Strict Rate Limiter per IP (max 3 contact submissions per hour)
        $throttleKey = 'contact|' . $request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 3)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            $minutes = max(1, (int) ceil($seconds / 60));

            return back()->withErrors([
                'general' => "Has enviado demasiados mensajes recientemente. Por favor espera {$minutes} min."
            ])->withInput();
        }
        RateLimiter::hit($throttleKey, 3600);

        // 2. Anti-bot honeypot check
        if ($request->filled('website_hp') || $request->filled('company_url')) {
            Log::warning('Bot contact spam blocked via honeypot.', [
                'ip' => $request->ip(),
                'country' => $request->header('cf-ipcountry'),
                'email' => $request->input('email'),
            ]);
            return redirect()->back()->with('success', '¡Gracias por contactarnos! Tu mensaje ha sido enviado exitosamente.');
        }

        // 3. Encrypted form timestamp & JS interaction proof check
        if (!$this->passesHumanTimingAndProof($request)) {
            Log::warning('Bot contact spam blocked via timing/JS challenge.', [
                'ip' => $request->ip(),
                'country' => $request->header('cf-ipcountry'),
                'email' => $request->input('email'),
            ]);

            return back()->withErrors([
                'human_check' => 'Por favor, marca la casilla de verificación humana e inténtalo de nuevo.'
            ])->withInput();
        }

        // 4. Cloudflare Turnstile check (when configured)
        if (!$this->passesTurnstile($request)) {
            Log::warning('Bot contact spam blocked via Cloudflare Turnstile.', [
                'ip' => $request->ip(),
                'country' => $request->header('cf-ipcountry'),
                'email' => $request->input('email'),
            ]);

            return back()->withErrors([
                'human_check' => 'La verificación anti-robots falló o expiró. Por favor inténtalo de nuevo.'
            ])->withInput();
        }

        // 5. Field validation + disposable email + spam content heuristics
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'agency' => ['nullable', 'string', 'max:255'],
            'email' => [
                'required',
                app()->environment('testing') ? 'email:rfc' : 'email:rfc,dns',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail) use ($request) {
                    if (is_string($value) && DisposableEmailDomains::isDisposable($value)) {
                        Log::warning('Bot contact spam blocked via disposable email.', [
                            'ip' => $request->ip(),
                            'email' => $value,
                        ]);
                        $fail('Por favor ingresa un correo electrónico corporativo o personal válido (no temporal).');
                    }
                },
            ],
            'reason' => ['nullable', 'string', 'max:255'],
            'message' => [
                'required',
                'string',
                'min:10',
                'max:3000',
                function (string $attribute, mixed $value, \Closure $fail) use ($request) {
                    if (is_string($value) && $this->looksLikeSpamMessage($value, (string) $request->input('name'))) {
                        Log::warning('Bot contact spam blocked via content filter.', [
                            'ip' => $request->ip(),
                            'country' => $request->header('cf-ipcountry'),
                            'email' => $request->input('email'),
                        ]);
                        $fail('Tu mensaje contiene enlaces o patrones bloqueados por nuestro filtro anti-spam.');
                    }
                },
            ],
            'human_verified' => ['required', 'accepted'],
        ], [
            'human_verified.required' => 'Por favor, confirma que no eres un robot.',
            'human_verified.accepted' => 'Por favor, confirma que no eres un robot.',
            'message.min' => 'Por favor escribe un mensaje un poco más detallado (mínimo 10 caracteres).',
        ]);

        Mail::to('hola@viantryp.com')->send(new \App\Mail\ContactFormMail($validated));

        return redirect()->back()->with('success', '¡Gracias por contactarnos! Tu mensaje ha sido enviado exitosamente.');
    }

    /**
     * Validate encrypted form timestamp and dynamic JS proof token.
     */
    protected function passesHumanTimingAndProof(Request $request): bool
    {
        $encryptedToken = (string) $request->input('_vt_ft', '');
        $jsProof = (string) $request->input('_vt_hp', '');

        if ($encryptedToken === '' || $jsProof === '') {
            return false;
        }

        try {
            $payload = json_decode(Crypt::decryptString($encryptedToken), true);
            if (!is_array($payload) || empty($payload['ts'])) {
                return false;
            }

            $issuedAt = (int) $payload['ts'];
            $elapsed = now()->timestamp - $issuedAt;

            if ($elapsed < self::MIN_FORM_SUBMIT_SECONDS || $elapsed > self::MAX_FORM_SUBMIT_SECONDS) {
                return false;
            }

            $expectedProof = substr(hash_hmac('sha256', substr($encryptedToken, -16), $request->session()->token()), 0, 16);
            if (!hash_equals($expectedProof, $jsProof)) {
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Validate Cloudflare Turnstile token when TURNSTILE_SECRET_KEY is configured.
     */
    protected function passesTurnstile(Request $request): bool
    {
        $siteKey = config('services.turnstile.site_key');
        $secretKey = config('services.turnstile.secret_key');

        if (empty($siteKey) || empty($secretKey)) {
            return true;
        }

        $token = (string) $request->input('cf-turnstile-response', '');
        if ($token === '') {
            return false;
        }

        try {
            $response = Http::asForm()
                ->timeout(8)
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => $secretKey,
                    'response' => $token,
                    'remoteip' => $request->ip(),
                ]);

            return $response->successful() && ($response->json('success') === true);
        } catch (\Throwable $e) {
            Log::error('Turnstile contact verification error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Detect typical automated contact spam patterns (HTML/BBCode links, multiple URLs, crypto/casino/SEO spam).
     */
    protected function looksLikeSpamMessage(string $message, string $name): bool
    {
        $lower = mb_strtolower($message);

        // 1. Block HTML or BBCode link tags often injected by contact bots
        if (preg_match('/(<a\s+href=|\[url=|\[link=)/i', $message)) {
            return true;
        }

        // 2. Block messages containing more than 1 URL
        $urlCount = preg_match_all('/(https?:\/\/|www\.)[^\s]+/i', $message);
        if ($urlCount !== false && $urlCount > 1) {
            return true;
        }

        // 3. Block common contact bot spam phrases
        $spamKeywords = [
            'crypto', 'bitcoin', 'usdt', 'casino', 'betting', 'viagra', 'cialis',
            'backlinks', 'seo rank', 'domain authority', 'telegram:', 'whatsapp: +',
            'passive income', 'adult dating', 'porn', 'xxx',
        ];
        foreach ($spamKeywords as $kw) {
            if (str_contains($lower, $kw)) {
                return true;
            }
        }

        // 4. Block standard bot test names paired with generic 1-word or URL messages
        if (in_array(mb_strtolower(trim($name)), ['test', 'tester', 'admin', 'administrator'], true) && $urlCount > 0) {
            return true;
        }

        return false;
    }
}
