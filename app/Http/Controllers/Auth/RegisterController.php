<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\DisposableEmailDomains;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class RegisterController extends Controller
{
    /**
     * Minimum seconds required between rendering the registration form and submitting it.
     */
    private const MIN_FORM_SUBMIT_SECONDS = 3;

    /**
     * Maximum seconds a registration form token remains valid (2 hours).
     */
    private const MAX_FORM_SUBMIT_SECONDS = 7200;

    /**
     * Show the registration form
     */
    public function showRegistrationForm()
    {
        $formToken = Crypt::encryptString(json_encode([
            'ts' => now()->timestamp,
            'ip' => request()->ip(),
        ]));

        return view('auth.register', [
            'formToken' => $formToken,
        ]);
    }

    /**
     * Handle user registration
     */
    public function register(Request $request)
    {
        // 1. Rate limiting for registration attempts per IP (max 3 registrations/attempts per hour)
        $throttleKey = 'register|' . $request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 3)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            $minutes = max(1, (int) ceil($seconds / 60));

            return back()->withErrors([
                'general' => "Demasiados intentos de registro desde tu conexión. Inténtalo de nuevo en {$minutes} min."
            ])->withInput($request->except(['password', 'password_confirmation']));
        }

        // Count every attempt against the IP rate limit (decay: 1 hour)
        RateLimiter::hit($throttleKey, 3600);

        // 2. Honeypot trap check (bots fill hidden fields)
        if ($request->filled('website_hp') || $request->filled('company_url')) {
            Log::warning('Bot registration blocked via honeypot.', [
                'ip' => $request->ip(),
                'country' => $request->header('cf-ipcountry'),
                'email' => $request->input('email'),
            ]);

            return back()->withErrors([
                'general' => 'No se pudo procesar el registro. Por favor, verifica los datos e inténtalo de nuevo.'
            ])->withInput($request->except(['password', 'password_confirmation']));
        }

        // 3. Encrypted form timestamp & human interaction proof check
        if (!$this->passesHumanTimingAndProof($request)) {
            Log::warning('Bot registration blocked via timing/JS challenge.', [
                'ip' => $request->ip(),
                'country' => $request->header('cf-ipcountry'),
                'email' => $request->input('email'),
            ]);

            return back()->withErrors([
                'human_check' => 'Por favor, confirma la verificación de seguridad de que eres humano e inténtalo de nuevo.'
            ])->withInput($request->except(['password', 'password_confirmation']));
        }

        // 4. Cloudflare Turnstile verification (when configured in .env)
        if (!$this->passesTurnstile($request)) {
            Log::warning('Bot registration blocked via Cloudflare Turnstile.', [
                'ip' => $request->ip(),
                'country' => $request->header('cf-ipcountry'),
                'email' => $request->input('email'),
            ]);

            return back()->withErrors([
                'human_check' => 'La verificación anti-robots falló o expiró. Por favor, marca la casilla de verificación.'
            ])->withInput($request->except(['password', 'password_confirmation']));
        }

        // 5. Validate fields + disposable email domain check
        $emailRules = [
            'required',
            'string',
            app()->environment('testing') ? 'email:rfc' : 'email:rfc,dns',
            'max:255',
            'unique:users',
            function (string $attribute, mixed $value, \Closure $fail) use ($request) {
                if (is_string($value) && DisposableEmailDomains::isDisposable($value)) {
                    Log::warning('Bot registration blocked via disposable email domain.', [
                        'ip' => $request->ip(),
                        'country' => $request->header('cf-ipcountry'),
                        'email' => $value,
                    ]);
                    $fail('No se permiten direcciones de correo temporal o desechable. Por favor usa tu correo real.');
                }
            },
        ];

        $request->validate([
            'name' => 'required|string|max:255|min:2|regex:/^[a-zA-ZÀ-ÿ\s\-\.\']+$/',
            'email' => $emailRules,
            'password' => [
                'required',
                'confirmed',
                'min:8',
                'regex:/^(?=.*[A-Z])(?=.*[^A-Za-z0-9])/'
            ],
            'terms' => 'required|accepted',
            'human_verified' => 'required|accepted',
        ], [
            'name.required' => 'El nombre completo es obligatorio.',
            'name.min' => 'El nombre completo debe tener al menos 2 caracteres.',
            'name.max' => 'El nombre completo no puede tener más de 255 caracteres.',
            'name.regex' => 'El nombre solo puede contener letras, espacios, guiones, puntos y apóstrofes.',
            'email.required' => 'El correo electrónico es obligatorio.',
            'email.email' => 'El correo electrónico debe ser una dirección válida.',
            'email.max' => 'El correo electrónico no puede tener más de 255 caracteres.',
            'email.unique' => 'Esta dirección de correo electrónico ya está registrada.',
            'password.required' => 'La contraseña es obligatoria.',
            'password.confirmed' => 'La confirmación de la contraseña no coincide.',
            'password.regex' => 'La contraseña debe contener al menos una letra mayúscula y un símbolo.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            'terms.required' => 'Debes aceptar los términos y condiciones.',
            'terms.accepted' => 'Debes aceptar los términos y condiciones.',
            'human_verified.required' => 'Por favor, confirma que no eres un robot.',
            'human_verified.accepted' => 'Por favor, confirma que no eres un robot.',
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'plan' => User::PLAN_BASICO,
            'theme_color' => 'gold',
            'country' => $request->header('cf-ipcountry') ?? null,
        ]);

        // Envío de correo de bienvenida
        try {
            $user->notify(new \App\Notifications\WelcomeNotification($user));
        } catch (\Exception $e) {
            Log::error('Error enviando correo de bienvenida: ' . $e->getMessage());
        }

        Auth::login($user);

        return redirect()->intended(route('trips.index'))
                        ->with('success', '¡Cuenta creada exitosamente! Bienvenido a Viantryp.');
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

            // Expected JS proof is based on the CSRF token and form token suffix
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

            if (!$response->successful()) {
                return false;
            }

            return (bool) ($response->json('success') === true);
        } catch (\Throwable $e) {
            Log::error('Turnstile verification HTTP error: ' . $e->getMessage());
            return false;
        }
    }
}
