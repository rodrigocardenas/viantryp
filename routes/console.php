<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use App\Models\User;
use App\Notifications\TrialExpiringNotification;
use App\Notifications\TrialExpiredNotification;
use App\Support\DisposableEmailDomains;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('viantryp:lifecycle-notifications', function () {
    $expiringSent = 0;
    $expiredSent = 0;

    // 1. Usuarios con prueba gratuita que vence en <= 3 días (entre hoy y 3 días)
    $expiringUsers = User::whereNotNull('trial_ends_at')
        ->where('trial_ends_at', '>', now())
        ->where('trial_ends_at', '<=', now()->addDays(3)->endOfDay())
        ->get();

    foreach ($expiringUsers as $user) {
        try {
            if (Schema::hasTable('subscriptions') && $user->subscriptions()->valid()->exists()) {
                continue;
            }

            $alreadyNotified = $user->notifications()
                ->where('type', TrialExpiringNotification::class)
                ->where('created_at', '>=', now()->subDays(15))
                ->exists();

            if (!$alreadyNotified) {
                $days = max(1, (int) ceil(now()->floatDiffInDays($user->trial_ends_at, false)));
                $planDisplayName = $user->plan_display_name !== 'Básico' ? $user->plan_display_name : 'Viajero Pro';
                $user->notify(new TrialExpiringNotification($user, $days, $planDisplayName));
                $expiringSent++;
            }
        } catch (\Throwable $e) {
            \Log::warning("Error enviando TrialExpiringNotification a user {$user->id}: " . $e->getMessage());
        }
    }

    // 2. Usuarios cuya prueba gratuita ya venció
    $expiredUsers = User::whereNotNull('trial_ends_at')
        ->where('trial_ends_at', '<=', now())
        ->get();

    foreach ($expiredUsers as $user) {
        try {
            if (Schema::hasTable('subscriptions') && $user->subscriptions()->valid()->exists()) {
                continue;
            }

            $expiredPlanName = match (mb_strtolower($user->plan ?? '')) {
                User::PLAN_COLABORATIVO, User::PLAN_CORPORATIVO, 'negocios' => 'Negocios',
                default => 'Viajero Pro',
            };

            if ($user->plan !== User::PLAN_BASICO) {
                $user->update(['plan' => User::PLAN_BASICO]);
            }

            $alreadyNotified = $user->notifications()
                ->where('type', TrialExpiredNotification::class)
                ->exists();

            if (!$alreadyNotified) {
                $user->notify(new TrialExpiredNotification($user, $expiredPlanName));
                $expiredSent++;
            }
        } catch (\Throwable $e) {
            \Log::warning("Error procesando TrialExpiredNotification para user {$user->id}: " . $e->getMessage());
        }
    }

    $this->info("Notificaciones procesadas: {$expiringSent} por vencer (<=3 días), {$expiredSent} vencidas.");
})->purpose('Envía notificaciones por correo e in-app de vencimiento de prueba gratuita (faltando 3 días y al vencer)');

Schedule::command('viantryp:lifecycle-notifications')->dailyAt('09:00');

Artisan::command('viantryp:clean-spam-users {--country= : Filtrar o incluir país específico (ej. NZ)} {--hours= : Limitar a usuarios creados en las últimas N horas} {--include-with-trips : Eliminar también cuentas con dominios desechables aunque tengan viajes de prueba} {--dry-run : Solo mostrar las cuentas detectadas sin eliminarlas}', function () {
    $countryOption = $this->option('country');
    $hoursOption = $this->option('hours');
    $includeWithTrips = (bool) $this->option('include-with-trips');
    $dryRun = (bool) $this->option('dry-run');

    $targetCountries = ['NZ', 'NL', 'NEW ZEALAND', 'NUEVA ZELANDA', 'NETHERLANDS'];
    if ($countryOption) {
        $targetCountries = array_unique(array_merge($targetCountries, [
            mb_strtoupper(trim($countryOption)),
        ]));
    }

    $query = User::query()
        ->whereNull('google_id');

    if (Schema::hasColumn('users', 'apple_id')) {
        $query->whereNull('apple_id');
    }

    if ($hoursOption !== null && $hoursOption !== '') {
        $query->where('created_at', '>=', now()->subHours((int) $hoursOption));
    }

    $candidates = $query->orderBy('id')->get();
    $toDelete = [];

    foreach ($candidates as $user) {
        // Nunca eliminar usuarios con suscripción activa de Paddle
        try {
            if (Schema::hasTable('subscriptions') && $user->subscriptions()->valid()->exists()) {
                continue;
            }
        } catch (\Throwable $e) {
            // Ignorar si no existe la tabla de suscripciones
        }

        $tripsCount = $user->trips()->count();
        if ($tripsCount > 0 && !$includeWithTrips) {
            continue;
        }

        $isDisposable = DisposableEmailDomains::isDisposable((string) $user->email);
        $userCountryUpper = mb_strtoupper(trim((string) ($user->country ?? '')));
        $isTargetCountry = $userCountryUpper !== '' && in_array($userCountryUpper, $targetCountries, true);

        // Patrón típico de bot de correo temporal: local-part de 5 a 10 letras seguido de 3 a 6 dígitos (ej. cevot22745@...)
        $localPart = explode('@', (string) $user->email)[0] ?? '';
        $isBotPatternEmail = (bool) preg_match('/^[a-z]{4,8}\d{3,6}$/i', $localPart);
        $isTestBotName = in_array(mb_strtolower(trim((string) $user->name)), ['test', 'tester', 'testing', 'asda', 'asas'], true);

        if ($isDisposable || ($isTargetCountry && $tripsCount === 0) || ($isBotPatternEmail && $tripsCount === 0) || ($isTestBotName && $tripsCount === 0)) {
            $reason = [];
            if ($isDisposable) $reason[] = 'dominio desechable';
            if ($isTargetCountry) $reason[] = 'país ' . $user->country;
            if ($isBotPatternEmail) $reason[] = 'patrón bot email';
            if ($isTestBotName) $reason[] = 'nombre bot (' . $user->name . ')';

            $toDelete[] = [
                'user' => $user,
                'trips' => $tripsCount,
                'reason' => implode(', ', $reason),
            ];
        }
    }

    if (empty($toDelete)) {
        $this->info('No se encontraron cuentas de spam/bots que coincidan con los criterios.');
        return;
    }

    $this->info('Cuentas de spam/bots detectadas: ' . count($toDelete));
    foreach ($toDelete as $item) {
        $u = $item['user'];
        $this->line(sprintf(
            " - ID: %d | %s | <%s> | País: %s | Viajes: %d | Creado: %s | Motivo: %s",
            $u->id,
            $u->name,
            $u->email,
            $u->country ?? 'NULL',
            $item['trips'],
            $u->created_at,
            $item['reason']
        ));
    }

    if ($dryRun) {
        $this->warn('Modo --dry-run activado. No se eliminó ninguna cuenta.');
        return;
    }

    $deletedCount = 0;
    foreach ($toDelete as $item) {
        /** @var \App\Models\User $u */
        $u = $item['user'];
        try {
            \DB::table('sessions')->where('user_id', $u->id)->delete();
        } catch (\Throwable $e) {
            // Ignorar si no usa driver database para sesiones
        }
        $u->delete();
        $deletedCount++;
    }

    $this->info("Limpieza completada: se eliminaron {$deletedCount} cuentas de spam/bots de la base de datos.");
})->purpose('Detecta y elimina cuentas de spam y bots registradas por correo (Nueva Zelanda, dominios desechables, patrones de bot)');
