<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Paddle\Billable;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, Billable;

    /**
     * Send the password reset notification.
     *
     * @param  string  $token
     * @return void
     */
    public function sendPasswordResetNotification($token)
    {
        $this->notify(new \App\Notifications\CustomResetPassword($token));
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'email_verified_at',
        'password',
        'google_id',
        'apple_id',
        'avatar',
        'last_name',
        'phone',
        'country',
        'bio',
        'agency_name',
        'agency_website',
        'agency_whatsapp',
        'agency_slogan',
        'agency_logo',
        'theme_color',
        'display_name_type',
        'account_type',
        'tutorials_seen',
        'plan',
        'trial_ends_at',
        'initial_plan_chosen_at',
        'custom_statuses',
    ];

    public const PLAN_BASICO = 'básico';
    public const PLAN_AVANZADO = 'avanzado';
    public const PLAN_COLABORATIVO = 'colaborativo';
    public const PLAN_CORPORATIVO = 'corporativo';

    protected $attributes = [
        'theme_color' => 'gold',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'tutorials_seen' => 'array',
            'custom_statuses' => 'array',
            'trial_ends_at' => 'datetime',
            'initial_plan_chosen_at' => 'datetime',
        ];
    }

    public function getCustomStatuses(): array
    {
        $defaultColors = [
            'draft' => 'cyan',
            'sent' => 'blue',
            'reserved' => 'purple',
            'completed' => 'green',
            'discarded' => 'pink',
        ];

        $defaultLabels = [
            'draft' => 'Diseño',
            'sent' => 'Planeado',
            'reserved' => 'Reservado',
            'completed' => 'Finalizado',
            'discarded' => 'Descartado',
        ];

        $result = [];
        foreach ($defaultLabels as $key => $label) {
            $result[$key] = [
                'label' => $label,
                'color' => $defaultColors[$key] ?? 'blue'
            ];
        }

        if (!empty($this->custom_statuses) && is_array($this->custom_statuses)) {
            foreach ($this->custom_statuses as $key => $val) {
                if (is_array($val)) {
                    $result[$key] = [
                        'label' => $val['label'] ?? ($defaultLabels[$key] ?? ucfirst($key)),
                        'color' => $val['color'] ?? ($defaultColors[$key] ?? 'blue')
                    ];
                } elseif (is_string($val)) {
                    $result[$key] = [
                        'label' => $val,
                        'color' => $defaultColors[$key] ?? 'blue'
                    ];
                }
            }
        }

        return $result;
    }

    public function isTrialActive(): bool
    {
        return $this->trial_ends_at && $this->trial_ends_at->isFuture();
    }

    public function getTrialDaysRemaining(): int
    {
        if (!$this->trial_ends_at) return 0;
        return max(0, now()->diffInDays($this->trial_ends_at, false));
    }

    public function trips()
    {
        return $this->hasMany(\App\Models\Trip::class);
    }

    public function getPlanLimits(): array
    {
        $effectivePlan = $this->effective_plan;

        return match ($effectivePlan) {
            self::PLAN_BASICO => [
                'max_trips' => 1,
                'max_attachments' => 5,
                'max_editors' => 0,
            ],
            self::PLAN_AVANZADO => [
                'max_trips' => 20,
                'max_attachments' => 20,
                'max_editors' => 2,
            ],
            self::PLAN_COLABORATIVO, self::PLAN_CORPORATIVO => [
                'max_trips' => 1000000, // Unlimited
                'max_attachments' => 1000000, // Unlimited
                'max_editors' => 1000000, // Unlimited
            ],
            default => [
                'max_trips' => 1,
                'max_attachments' => 5,
                'max_editors' => 0,
            ],
        };
    }

    protected ?array $cachedUnlockedTripIds = null;

    /**
     * Get the IDs of the user's trips that remain unlocked under their current effective plan.
     * In Plan Básico (max_trips = 1), only the most recently created trip is unlocked;
     * older trips remain viewable via public links/preview but are locked for editing.
     */
    public function getUnlockedTripIds(): array
    {
        if ($this->cachedUnlockedTripIds !== null) {
            return $this->cachedUnlockedTripIds;
        }

        $limits = $this->getPlanLimits();
        $maxTrips = $limits['max_trips'] ?? 1;

        if ($maxTrips >= 1000000) {
            return $this->cachedUnlockedTripIds = ['*'];
        }

        return $this->cachedUnlockedTripIds = \App\Models\Trip::where('user_id', $this->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($maxTrips)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->toArray();
    }

    public function hasReachedTripLimit(): bool
    {
        $limits = $this->getPlanLimits();
        if ($limits['max_trips'] >= 1000000) return false;

        $count = \App\Models\Trip::where('user_id', $this->id)->count();
        return $count >= $limits['max_trips'];
    }

    public function hasReachedAttachmentLimit(?Trip $trip = null): bool
    {
        $limits = $this->getPlanLimits();
        if (($limits['max_attachments'] ?? 0) >= 1000000) return false;

        if ($trip) {
            return $trip->countAttachments() >= ($limits['max_attachments'] ?? 5);
        }

        return false;
    }

    public function hasReachedEditorLimit(): bool
    {
        $limits = $this->getPlanLimits();
        if (($limits['max_editors'] ?? 0) >= 1000000) return false;

        $count = \DB::table('trip_collaborators')
            ->join('trips', 'trip_collaborators.trip_id', '=', 'trips.id')
            ->where('trips.user_id', $this->id)
            ->where('trip_collaborators.role', 'editor')
            ->distinct('trip_collaborators.email')
            ->count();

        return $count >= ($limits['max_editors'] ?? 0);
    }

    public function getEffectivePlanAttribute(): string
    {
        $plan = mb_strtolower($this->plan ?? self::PLAN_BASICO);
        if ($plan === 'basico') {
            $plan = self::PLAN_BASICO;
        }

        // If trial_ends_at is set and has already expired, downgrade to Básico unless an active Cashier subscription exists
        if ($this->trial_ends_at !== null && $this->trial_ends_at->isPast()) {
            try {
                if ($this->exists && \Illuminate\Support\Facades\Schema::hasTable('subscriptions') && $this->subscriptions()->valid()->exists()) {
                    return $plan;
                }
            } catch (\Throwable $e) {
                // Fallback to Básico if subscription table cannot be queried
            }
            return self::PLAN_BASICO;
        }

        // If trial is active, they get Advanced limits
        if ($this->isTrialActive() && $plan === self::PLAN_BASICO) {
            return self::PLAN_AVANZADO;
        }

        return $plan;
    }

    public function getDisplayNameAttribute()
    {
        return ($this->display_name_type === 'agency' && !empty($this->agency_name)) 
            ? $this->agency_name 
            : $this->name;
    }

    public function getDisplayInitialsAttribute()
    {
        $name = $this->display_name;
        return collect(explode(' ', $name))
            ->map(function($word) {
                return mb_strtoupper(mb_substr($word, 0, 1));
            })
            ->take(2)
            ->join('');
    }

    public function getPlanDisplayNameAttribute(): string
    {
        $effectivePlan = $this->effective_plan;

        return match (mb_strtolower($effectivePlan)) {
            self::PLAN_BASICO => 'Básico',
            self::PLAN_AVANZADO, 'viajero pro', 'viajero_pro' => 'Viajero Pro',
            self::PLAN_COLABORATIVO, self::PLAN_CORPORATIVO, 'negocios' => 'Negocios',
            default => ucfirst($effectivePlan),
        };
    }
}
