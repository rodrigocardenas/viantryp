<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

class Trip extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'code',
        'title',
        'start_date',
        'end_date',
        'travelers',
        'destination',
        'status',
        'summary',
        'price',
        'currency',
        'items_data',
        'days_dates',
        'cover_image_url',
        'share_token',
        'short_token',
        'is_pro',
        'pro_state',
        'views_count',
        'ai_queries_count',
        'created_at',
        'updated_at'
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'items_data' => 'array',
        'days_dates' => 'array',
        'pro_state' => 'array',
        'is_pro' => 'boolean',
        'ai_queries_count' => 'integer',
    ];

    /**
     * Check if user has reached AI queries limit (5 queries per trip for básico plan)
     */
    public function hasReachedAiLimit(?User $user = null): bool
    {
        $owner = $this->user ?: $user ?: \Illuminate\Support\Facades\Auth::user();
        if (!$owner) return false;

        $effectivePlan = $owner->effective_plan;

        if (in_array($effectivePlan, [User::PLAN_AVANZADO, User::PLAN_COLABORATIVO, User::PLAN_CORPORATIVO])) {
            return false; // Unlimited for Pro, Negocios, Corporativo, or Trial
        }

        return ($this->ai_queries_count ?? 0) >= 5;
    }

    /**
     * Count Unsplash photos in this trip's pro_state
     */
    public function countUnsplashPhotos(): int
    {
        $proState = $this->pro_state;
        if (empty($proState) || !is_array($proState)) return 0;

        $count = 0;
        if (!empty($proState['portadaPhotoUrl'])) {
            $url = strtolower($proState['portadaPhotoUrl']);
            if (str_contains($url, 'unsplash')) {
                $count++;
            }
        }

        $days = $proState['days'] ?? [];
        foreach ($days as $day) {
            if (!is_array($day)) continue;
            foreach ($day as $item) {
                if (!is_array($item)) continue;
                $url = strtolower($item['photo_url'] ?? $item['image'] ?? '');
                $type = strtolower($item['type'] ?? '');
                if (str_contains($url, 'unsplash') || $type === 'unsplash') {
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * Check if trip has reached Unsplash photos limit (unlimited)
     */
    public function hasReachedUnsplashLimit(?User $user = null): bool
    {
        return false;
    }

    /**
     * Count Giphy GIFs in this trip's pro_state
     */
    public function countGifs(): int
    {
        $proState = $this->pro_state;
        if (empty($proState) || !is_array($proState)) return 0;

        $count = 0;
        if (!empty($proState['portadaPhotoUrl'])) {
            $url = strtolower($proState['portadaPhotoUrl']);
            if (str_contains($url, 'giphy') || str_contains($url, '.gif')) {
                $count++;
            }
        }

        $days = $proState['days'] ?? [];
        foreach ($days as $day) {
            if (!is_array($day)) continue;
            foreach ($day as $item) {
                if (!is_array($item)) continue;
                $url = strtolower($item['photo_url'] ?? $item['image'] ?? '');
                $type = strtolower($item['type'] ?? '');
                if (str_contains($url, 'giphy') || str_contains($url, '.gif') || $type === 'giphy') {
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * Check if trip has reached GIFs limit (unlimited)
     */
    public function hasReachedGiphyLimit(?User $user = null): bool
    {
        return false;
    }

    /**
     * Count Google Places items in this trip's pro_state
     */
    public function countGooglePlacesItems(): int
    {
        $proState = $this->pro_state;
        if (empty($proState) || !is_array($proState)) return 0;

        $count = 0;
        $days = $proState['days'] ?? [];
        foreach ($days as $day) {
            if (!is_array($day)) continue;
            foreach ($day as $item) {
                if (!is_array($item)) continue;
                $url = strtolower($item['photo_url'] ?? '');
                if (!empty($item['place_id']) || !empty($item['_google_place_used']) || str_contains($url, '/storage/places/')) {
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * Check if trip has reached Google Places items limit (5 for Plan Básico, 50 for Viajero Pro, unlimited for Negocios)
     */
    public function hasReachedGooglePlacesLimit(?User $user = null): bool
    {
        $owner = $this->user ?: $user ?: \Illuminate\Support\Facades\Auth::user();
        if (!$owner) return false;

        $effectivePlan = $owner->effective_plan;

        if (in_array($effectivePlan, [User::PLAN_COLABORATIVO, User::PLAN_CORPORATIVO])) {
            return false;
        }

        if ($effectivePlan === User::PLAN_AVANZADO) {
            return $this->countGooglePlacesItems() >= 50;
        }

        return $this->countGooglePlacesItems() >= 5;
    }

    /**
     * Count file attachments in this trip (all document & support files uploaded)
     */
    public function countAttachments(): int
    {
        return \App\Models\TripDocument::where('trip_id', $this->id)->count();
    }

    /**
     * Check if trip has reached Attachment files limit (5 for Plan Básico, 20 for Viajero Pro, unlimited for Negocios)
     */
    public function hasReachedAttachmentLimit(?User $user = null): bool
    {
        $owner = $this->user ?: $user ?: \Illuminate\Support\Facades\Auth::user();
        if (!$owner) return false;

        $effectivePlan = $owner->effective_plan;

        if (in_array($effectivePlan, [User::PLAN_COLABORATIVO, User::PLAN_CORPORATIVO])) {
            return false;
        }

        if ($effectivePlan === User::PLAN_AVANZADO) {
            return $this->countAttachments() >= 20;
        }

        return $this->countAttachments() >= 5;
    }

    /**
     * Set items_data and add IDs to items if they don't have one
     */
    public function setItemsDataAttribute($value)
    {
        if (is_array($value)) {
            $value = $this->addItemIds($value);
            // Update temporary document IDs to real IDs for new items
            $this->updateTemporaryDocumentIds($value);
        }
        $this->attributes['items_data'] = json_encode($value);
    }

    /**
     * Add descriptive IDs to items if they don't already have one
     * Format: day_{day_number}_{type}_{count}
     * Example: day_1_flight_1, day_1_flight_2, day_2_hotel_1
     */
    public function addItemIds(array $items): array
    {
        $typeCounters = [];

        foreach ($items as &$item) {
            // Only add ID if it doesn't already exist
            if (!isset($item['id'])) {
                $day = $item['day'] ?? 'global';
                $type = $item['type'] ?? 'unknown';

                // Create a counter key for this day and type combination
                $counterKey = "day_{$day}_{$type}";

                // Increment the counter for this type
                if (!isset($typeCounters[$counterKey])) {
                    $typeCounters[$counterKey] = 1;
                }
                else {
                    $typeCounters[$counterKey]++;
                }

                // Generate the ID
                $item['id'] = "{$counterKey}_{$typeCounters[$counterKey]}";
            }
        }

        return $items;
    }

    /**
     * Update documents with temporary item IDs to their real item IDs
     * This prevents misassociation of documents when multiple items of the same type exist
     * Documents uploaded AFTER creating items will have the correct item_id
     */
    private function updateTemporaryDocumentIds(array $items): void
    {
        // Log for debugging
        \Log::info('updateTemporaryDocumentIds called with items:', $items);

        // Update documents with temporary IDs to their real item IDs
        // Temporary IDs follow pattern: temp_<timestamp>_<random>
        // Real IDs follow pattern: day_<day>_<type>_<count>

        foreach ($items as $item) {
            if (!isset($item['id']) || !is_string($item['id'])) {
                continue;
            }

            \Log::info('Processing item:', [
                'id' => $item['id'],
                'type' => $item['type'] ?? '',
                'temp_id' => $item['temp_id'] ?? '',
                'has_temp_id' => !empty($item['temp_id'])
            ]);

            // Only process items that have a temp_id (new items that were created)
            // Edited items won't have temp_id and shouldn't be processed here
            if (!empty($item['temp_id'])) {
                $tempId = $item['temp_id'];
                \Log::info('Searching for documents with temp_id:', ['temp_id' => $tempId]);

                $tempDocuments = TripDocument::where('trip_id', $this->id)
                    ->where('item_id', $tempId)
                    ->get();

                \Log::info('Found documents with temp_id:', ['count' => $tempDocuments->count()]);

                // Update ALL documents that have this specific temp_id
                foreach ($tempDocuments as $doc) {
                    \Log::info('Updating document:', ['id' => $doc->id, 'from' => $tempId, 'to' => $item['id']]);
                    $doc->update(['item_id' => $item['id']]);
                }
            }
            else {
                // No temp_id means this is either:
                // 1. An edited item (which should already have correct item_id for its documents)
                // 2. An old item saved before temp_id logic was implemented
                \Log::info('Item has no temp_id, skipping document update:', ['id' => $item['id']]);
            }
        }
    }

    /**
     * Find an item by its ID in the items_data array
     *
     * @param string $itemId The item ID to search for
     * @return array|null The item array or null if not found
     */
    public function findItemById(string $itemId): ?array
    {
        if (!$this->items_data) {
            return null;
        }

        foreach ($this->items_data as $item) {
            if (isset($item['id']) && $item['id'] === $itemId) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Get all items for a specific day
     *
     * @param int $day The day number
     * @return array Array of items for that day
     */
    public function getItemsByDay(int $day): array
    {
        if (!$this->items_data) {
            return [];
        }

        return array_filter($this->items_data, function ($item) use ($day) {
            return isset($item['day']) && $item['day'] == $day;
        });
    }

    /**
     * Boot method for model events
     */
    protected static function boot()
    {
        parent::boot();

        // After saving a trip, update temporary document item IDs
        static::saved(function ($trip) {
            if ($trip->items_data) {
                $trip->updateTemporaryDocumentIds($trip->items_data);
            }
        });

        // Cascade delete documents when a trip is deleted
        static::deleting(function ($trip) {
            $trip->documents()->each(function($doc) {
                $doc->delete(); // This triggers the deletion from storage if implemented in model or handled manually
            });
        });
    }

    /**
     * Get the user that owns the trip
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the persons associated with the trip
     */
    public function persons()
    {
        return $this->belongsToMany(Person::class);
    }

    // Status constants
    const STATUS_DRAFT = 'draft';
    const STATUS_SENT = 'sent';
    const STATUS_APPROVED = 'approved';
    const STATUS_COMPLETED = 'completed';

    /**
     * Get the status emoji for display
     */
    public function getStatusEmoji(): string
    {
        $emojiMap = [
            self::STATUS_DRAFT => '✏️',
            self::STATUS_SENT => '📤',
            self::STATUS_APPROVED => '✅',
            self::STATUS_COMPLETED => '🏁'
        ];

        return $emojiMap[$this->status] ?? '📋';
    }

    /**
     * Get formatted dates for display
     */
    public function getFormattedDates(): string
    {
        if (!$this->start_date || !$this->end_date) {
            return 'Sin fecha';
        }

        $start = $this->start_date->format('d/m/Y');
        $end = $this->end_date->format('d/m/Y');

        return "{$start} - {$end}";
    }

    /**
     * Get trip duration in days
     */
    public function getDuration(): string
    {
        if (!$this->start_date || !$this->end_date) {
            return 'Sin duración';
        }

        $days = $this->start_date->diffInDays($this->end_date) + 1;
        return $days === 1 ? '1 día' : "{$days} días";
    }

    /**
     * Get trip items grouped by day
     */
    public function getDaysAttribute()
    {
        if (!$this->items_data) {
            return collect();
        }
        $items = $this->items_data;

        $itemsByDay = [];

        foreach ($this->items_data as $item) {
            // Skip items with day explicitly set to null (global notes)
            if (!array_key_exists('day', $item) || $item['day'] === null) {
                continue;
            }
            $day = $item['day'];
            if (!isset($itemsByDay[$day])) {
                $itemsByDay[$day] = [];
            }
            $itemsByDay[$day][] = new TripItem($item);
        }

        // Convert to Day objects - sort by day number to maintain correct order
        $days = [];
        foreach ($itemsByDay as $dayNumber => $items) {
            $dayDate = null;
            // IMPORTANT: Only use manual dates from days_dates array
            // NO automatic calculation from start_date - dates must be manual
            if ($this->days_dates && isset($this->days_dates[$dayNumber]) && !empty($this->days_dates[$dayNumber])) {
                $dayDate = \Carbon\Carbon::parse($this->days_dates[$dayNumber]);
            }

            $days[] = new TripDay($dayNumber, $dayDate, $items);
        }

        // Sort by day number (not by date) to maintain correct day order
        // Day numbering (Día 1, Día 2, etc.) is automatic, dates are manual
        return collect($days)->sortBy('day');
    }

    /**
     * Get all trip items
     */
    public function getItemsAttribute()
    {
        if (!$this->items_data) {
            return collect();
        }

        return collect($this->items_data)->map(function ($item) {
            return new TripItem($item);
        });
    }

    /**
     * Get global notes (notes outside of any day)
     */
    public function getNotesAttribute()
    {
        if (!$this->items_data) {
            return collect();
        }

        $notes = array_filter($this->items_data, function ($item) {
            return isset($item['type']) && $item['type'] === 'note' && (!array_key_exists('day', $item) || $item['day'] === null);
        });

        return collect($notes)->map(function ($item) {
            return new TripItem($item);
        });
    }

    /**
     * Scope for filtering by status
     */
    public function scopeByStatus($query, $status)
    {
        if ($status === 'all') {
            return $query;
        }

        return $query->where('status', $status);
    }

    /**
     * Scope for searching by title
     */
    public function scopeSearch($query, $search)
    {
        if (empty($search)) {
            return $query;
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
        return $query->where('title', 'like', "%{$escaped}%");
    }

    /**
     * Generate a unique share token for the trip
     */
    public function generateShareToken(): string
    {
        do {
            $token = hash('sha256', $this->id . Str::random(40) . microtime(true));
        } while (self::where('share_token', $token)->exists());

        $this->share_token = $token;
        $this->save();

        return $token;
    }

    /**
     * Get the share URL for the trip
     */
    public function getShareUrl(): string
    {
        if (!$this->share_token) {
            $this->generateShareToken();
        }

        return route('trips.share', ['token' => $this->share_token]);
    }

    /**
     * Generate a unique random code for the trip
     */
    public function generateCode(): string
    {
        $maxAttempts = 10; // Prevent infinite loops
        $attempts = 0;

        do {
            $code = strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 8));
            $attempts++;

            try {
                // Attempt to save the code - database will enforce uniqueness
                $this->code = $code;
                $this->save();

                // If we get here, the save was successful
                return $code;
            }
            catch (QueryException $e) {
                // Check if it's a unique constraint violation
                $errorCode = $e->getCode();
                $errorMessage = $e->getMessage();

                if ($errorCode == 23000 ||
                str_contains($errorMessage, 'Duplicate entry') ||
                str_contains($errorMessage, 'UNIQUE constraint') ||
                str_contains($errorMessage, '1062')) { // MySQL duplicate entry error code
                    // Code collision occurred due to race condition, retry with a new code
                    continue;
                }
                // If it's a different database error, rethrow it
                throw $e;
            }
        } while ($attempts < $maxAttempts);

        // If we've exhausted all attempts, throw an exception
        throw new \RuntimeException('Failed to generate a unique code after ' . $maxAttempts . ' attempts.');
    }

    /**
     * Find trip by share token
     */
    public static function findByShareToken(string $token): ?self
    {
        return self::where('share_token', $token)
            ->orWhere('short_token', $token)
            ->first();
    }

    /**
     * Generate a unique short token for the trip
     */
    public function generateShortToken(): string
    {
        do {
            $token = Str::random(8); // Beautiful 8-character short token
        } while (self::where('short_token', $token)->exists());

        $this->short_token = $token;
        $this->save();

        return $token;
    }

    /**
     * Get the public share URL
     */
    public function getPublicUrl(): string
    {
        if ($this->short_token) {
            return route('trips.share', ['token' => $this->short_token]);
        }

        if (!$this->share_token) {
            $this->generateShareToken();
        }

        return route('trips.share', ['token' => $this->share_token]);
    }

    public function documents()
    {
        return $this->hasMany(TripDocument::class);
    }

    /**
     * Get the collaborators for the trip
     */
    public function collaborators()
    {
        return $this->hasMany(TripCollaborator::class);
    }

    /**
     * Check if this trip is locked due to the owner exceeding their current plan's active trip limit.
     * In Plan Básico (1 active trip), only the latest created trip is unlocked and editable;
     * older trips are locked (with public share links still active).
     */
    public function isLockedByPlan(?User $owner = null): bool
    {
        $tripOwner = $owner;
        if (!$tripOwner) {
            if ($this->relationLoaded('user') && $this->user) {
                $tripOwner = $this->user;
            } elseif (\Illuminate\Support\Facades\Auth::check() && \Illuminate\Support\Facades\Auth::id() == $this->user_id) {
                $tripOwner = \Illuminate\Support\Facades\Auth::user();
            } else {
                $tripOwner = $this->user;
            }
        }

        if (!$tripOwner) {
            return false;
        }

        $unlockedIds = $tripOwner->getUnlockedTripIds();
        if (in_array('*', $unlockedIds, true)) {
            return false;
        }

        return !in_array((int) $this->id, $unlockedIds, true);
    }

    /**
     * Check if a specific user can edit this trip
     */
    public function canEdit(?int $userId): bool
    {
        if (!$userId) return false;
        if ($this->user_id == $userId) return true;

        return $this->collaborators()
            ->where('user_id', $userId)
            ->where('role', 'editor')
            ->whereNotNull('accepted_at')
            ->exists();
    }

    /**
     * Check if a specific user can view this trip (either as owner, collaborator or via token)
     */
    public function canView(?int $userId): bool
    {
        if ($userId && $this->user_id == $userId) return true;

        if ($userId) {
            return $this->collaborators()
                ->where('user_id', $userId)
                ->whereNotNull('accepted_at')
                ->exists();
        }

        return false;
    }

    /**
     * Get documents by type
     */
    public function getDocumentsByType(string $type)
    {
        return $this->documents()->where('type', $type)->get();
    }

    /**
     * Get documents for a specific item by item ID
     *
     * @param string $itemId The item ID in items_data
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getDocumentsByItemId(string $itemId)
    {
        return $this->documents()->where('item_id', $itemId)->get();
    }

    /**
     * Increment the views count for the trip
     */
    public function incrementViews(): void
    {
        $this->increment('views_count');
    }
}

/**
 * Trip Day class for organizing items by day
 */
class TripDay
{
    public $day;
    public $date;
    public $items;

    public function __construct($day, $date, $items)
    {
        $this->day = $day;
        $this->date = $date;
        $this->items = collect($items);
    }

    public function getFormattedDate(): string
    {
        if (!$this->date) {
            return 'Sin fecha';
        }

        return $this->date->isoFormat('ddd, D MMM');
    }

    public function getFullDate(): string
    {
        if (!$this->date) {
            return 'Sin fecha';
        }

        return $this->date->isoFormat('dddd, D [de] MMMM [de] YYYY');
    }

    public function getDateInputValue(): string
    {
        if (!$this->date) {
            return '';
        }

        return $this->date->format('Y-m-d');
    }
}

/**
 * Trip Item class for individual trip elements
 */
class TripItem
{
    public $type;
    public $data;

    public function __construct($data)
    {
        $this->type = $data['type'] ?? 'note';
        $this->data = $data;
    }

    public function getIconClass(): string
    {
        $iconMap = [
            'flight' => 'icon-flight',
            'hotel' => 'icon-hotel',
            'activity' => 'icon-activity',
            'transport' => 'icon-transport',
            'note' => 'icon-note',
            'title' => 'icon-title',
            'paragraph' => 'icon-paragraph'
        ];

        return $iconMap[$this->type] ?? 'icon-note';
    }

    public function getIcon(): string
    {
        $iconMap = [
            'flight' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 1em; height: 1em;"><path d="M21 16v-2l-8-5V3.5a1.5 1.5 0 0 0-3 0V9l-8 5v2l8-2.5V19l-2 1.5V22l3.5-1 3.5 1v-1.5L13 19v-5.5l8 2.5z"/></svg>',
            'hotel' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 1em; height: 1em;"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>',
            'activity' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 1em; height: 1em;"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>',
            'transport' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 1em; height: 1em;"><rect x="1" y="3" width="15" height="13" rx="2"/><path d="M16 8h4l3 5v3h-7V8z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>',
            'note' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 1em; height: 1em;"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>',
            'title' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 1em; height: 1em;"><path d="M4 12h16M4 6h16M4 18h16"/></svg>',
            'paragraph' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 1em; height: 1em;"><path d="M21 6H3M21 12H3M21 18H3"/></svg>'
        ];

        return $iconMap[$this->type] ?? $iconMap['note'];
    }

    public function getTypeLabel(): string
    {
        $labelMap = [
            'flight' => 'Vuelo',
            'hotel' => 'Hotel',
            'activity' => 'Actividad',
            'transport' => 'Transporte',
            'note' => 'Nota',
            'title' => 'Título',
            'paragraph' => 'Párrafo'
        ];

        return $labelMap[$this->type] ?? 'Elemento';
    }

    public function getTitle(): string
    {
        switch ($this->type) {
            case 'flight':
                $dep = $this->data['departure_airport'] ?? '';
                $arr = $this->data['arrival_airport'] ?? '';
                if ($dep && $arr)
                    return "{$dep} → {$arr}";
                return $dep ?: ($arr ?: ($this->data['airline'] ?? 'Vuelo'));
            case 'hotel':
                return $this->data['hotel_name'] ?? 'Hotel';
            case 'activity':
                return $this->data['activity_title'] ?? 'Actividad';
            case 'transport':
                $from = $this->data['pickup_location'] ?? '';
                $to = $this->data['destination'] ?? '';
                if ($from && $to)
                    return "{$from} → {$to}";
                return $from ?: ($to ?: ($this->data['transport_type'] ?? 'Traslado'));
            case 'note':
                return $this->data['note_title'] ?? 'Nota';
            case 'title':
                return $this->data['content'] ?? 'Título nuevo';
            case 'paragraph':
                $plainText = strip_tags($this->data['content'] ?? 'Párrafo nuevo');
                return strlen($plainText) > 40 ? substr($plainText, 0, 40) . '...' : $plainText;
            default:
                return 'Elemento';
        }
    }

    public function getSubtitle(): string
    {
        switch ($this->type) {
            case 'flight':
                $depDate = isset($this->data['departure_datetime']) ?\Carbon\Carbon::parse($this->data['departure_datetime'])->translatedFormat('j \d\e M. H:i') : '';
                $arrDate = isset($this->data['arrival_datetime']) ?\Carbon\Carbon::parse($this->data['arrival_datetime'])->translatedFormat('j \d\e M. H:i') : '';
                if ($depDate && $arrDate)
                    return "{$depDate} → {$arrDate}";
                return $depDate ?: $arrDate;
            case 'hotel':
                $checkin = isset($this->data['check_in']) ?\Carbon\Carbon::parse($this->data['check_in'])->translatedFormat('j \d\e M.') : '';
                $checkout = isset($this->data['check_out']) ?\Carbon\Carbon::parse($this->data['check_out'])->translatedFormat('j \d\e M.') : '';
                if ($checkin && $checkout)
                    return "{$checkin} - {$checkout}";
                return $checkin ?: $checkout;
            case 'activity':
                $location = $this->data['location'] ?? '';
                $start = isset($this->data['start_datetime']) ?\Carbon\Carbon::parse($this->data['start_datetime'])->translatedFormat('j \d\e M. H:i') : '';
                if ($start && $location)
                    return "{$start} | {$location}";
                return $start ?: $location;
            case 'transport':
                $pickDate = isset($this->data['pickup_datetime']) ?\Carbon\Carbon::parse($this->data['pickup_datetime'])->translatedFormat('j \d\e M. H:i') : '';
                $arrDate2 = isset($this->data['arrival_datetime']) ?\Carbon\Carbon::parse($this->data['arrival_datetime'])->translatedFormat('j \d\e M. H:i') : '';
                if ($pickDate && $arrDate2)
                    return "{$pickDate} → {$arrDate2}";
                return $pickDate ?: $arrDate2;
            case 'note':
                // Return plain text preview (strip HTML tags)
                $noteContent = $this->data['note_content'] ?? '';
                $plainText = strip_tags($noteContent);
                // Truncate if too long
                return strlen($plainText) > 100 ? substr($plainText, 0, 100) . '...' : $plainText;
            case 'title':
            case 'paragraph':
                return ''; // Se muestra ya el contenido en el título de la pastilla
            default:
                return '';
        }
    }

    public function getDetailsHtml(): string
    {
        switch ($this->type) {
            case 'flight':
                return $this->getFlightDetailsHtml();
            case 'hotel':
                return $this->getHotelDetailsHtml();
            case 'activity':
                return $this->getActivityDetailsHtml();
            case 'transport':
                return $this->getTransportDetailsHtml();
            case 'note':
                return $this->getNoteDetailsHtml();
            case 'title':
            case 'paragraph':
                return '<p>' . nl2br(htmlspecialchars($this->data['content'] ?? '')) . '</p>';
            default:
                return '<p>Sin detalles disponibles</p>';
        }
    }

    private function getFlightDetailsHtml(): string
    {
        $html = '<div class="flight-details">';

        // Flight route
        $html .= '<div class="flight-route">';
        $html .= '<div class="flight-segment">';
        $html .= '<div class="flight-time">' . ($this->data['departure_time'] ?? '') . '</div>';
        $html .= '<div class="flight-airport">' . ($this->data['departure_airport'] ?? '') . '</div>';
        $html .= '</div>';
        $html .= '<div class="flight-path">';
        $html .= '<div class="flight-line"></div>';
        $html .= '<div class="flight-plane">✈️</div>';
        $html .= '<div class="flight-destination">📍</div>';
        $html .= '</div>';
        $html .= '<div class="flight-segment">';
        $html .= '<div class="flight-time">' . ($this->data['arrival_time'] ?? '') . '</div>';
        $html .= '<div class="flight-airport">' . ($this->data['arrival_airport'] ?? '') . '</div>';
        $html .= '</div>';
        $html .= '</div>';

        // Reservation details
        $html .= '<div class="flight-sections">';
        $html .= '<div class="flight-section">';
        $html .= '<h4 class="section-title">Detalles de la reserva</h4>';
        $html .= '<div class="reservation-details">';

        if (!empty($this->data['confirmation_number'])) {
            $html .= '<div class="reservation-item">';
            $html .= '<span class="reservation-label">Confirmación #:</span>';
            $html .= '<span class="reservation-value">' . $this->data['confirmation_number'] . '</span>';
            $html .= '</div>';
        }

        $html .= '<div class="reservation-item">';
        $html .= '<span class="reservation-label">Aerolínea:</span>';
        $html .= '<span class="reservation-value">';
        $html .= ($this->data['airline'] ?? '') .
            (!empty($this->data['flight_number']) ? ' · ' . $this->data['flight_number'] : '');
        $html .= '</span>';
        $html .= '</div>';
        $html .= '</div>';
        $html .= '</div>';

        if (!empty($this->data['notes'])) {
            $html .= '<div class="flight-section">';
            $html .= '<h4 class="section-title">Detalles adicionales</h4>';
            $html .= '<div class="additional-details">';
            $html .= '<div class="document-link">';
            $html .= '<i class="fas fa-info-circle"></i>';
            $html .= '<span>' . $this->data['notes'] . '</span>';
            $html .= '</div>';
            $html .= '</div>';
            $html .= '</div>';
        }

        $html .= '</div>';
        $html .= '</div>';

        return $html;
    }

    private function getHotelDetailsHtml(): string
    {
        $html = '<div class="item-details">';

        // Hotel images gallery
        if (!empty($this->data['hotel_data']) && !empty($this->data['hotel_data']['images'])) {
            $images = $this->data['hotel_data']['images'];
            if (count($images) > 0) {
                $html .= '<div class="hotel-gallery">';
                $html .= '<div class="gallery-title">Galería de Fotos</div>';
                $html .= '<div class="gallery-grid">';

                // Show up to 6 images
                $displayImages = array_slice($images, 0, 6);
                foreach ($displayImages as $index => $imageUrl) {
                    $html .= '<div class="gallery-item" onclick="openHotelGallery(' . $this->data['hotel_id'] . ', ' . $index . ')">';
                    $html .= '<img src="' . htmlspecialchars($imageUrl) . '" alt="Hotel image" loading="lazy">';
                    $html .= '</div>';
                }

                if (count($images) > 6) {
                    $remaining = count($images) - 6;
                    $html .= '<div class="gallery-item more-images" onclick="openHotelGallery(' . $this->data['hotel_id'] . ', 0)">';
                    $html .= '<div class="more-overlay">';
                    $html .= '<span>+' . $remaining . ' más</span>';
                    $html .= '</div>';
                    $html .= '<img src="' . htmlspecialchars($images[5]) . '" alt="Hotel image" loading="lazy">';
                    $html .= '</div>';
                }

                $html .= '</div>';
                $html .= '</div>';
            }
        }

        // Hotel rating and reviews
        if (!empty($this->data['hotel_data'])) {
            $hotelData = $this->data['hotel_data'];
            $html .= '<div class="hotel-rating-section">';

            if (!empty($hotelData['rating'])) {
                $html .= '<div class="detail-row">';
                $html .= '<div class="detail-icon-small"><i class="fas fa-star"></i></div>';
                $html .= '<div class="detail-text-small">';
                $html .= '<div class="detail-label-small">Calificación</div>';
                $html .= '<div class="detail-value-small">';
                $html .= '<span class="rating-score">' . number_format($hotelData['rating'], 1) . '</span>';
                $html .= '<span class="rating-word"> ' . ($hotelData['reviewScoreWord'] ?? '') . '</span>';
                if (!empty($hotelData['reviewCount'])) {
                    $html .= '<span class="review-count"> (' . number_format($hotelData['reviewCount']) . ' reseñas)</span>';
                }
                $html .= '</div>';
                $html .= '</div>';
                $html .= '</div>';
            }

            if (!empty($hotelData['stars'])) {
                $html .= '<div class="detail-row">';
                $html .= '<div class="detail-icon-small"><i class="fas fa-building"></i></div>';
                $html .= '<div class="detail-text-small">';
                $html .= '<div class="detail-label-small">Categoría</div>';
                $html .= '<div class="detail-value-small">';
                for ($i = 0; $i < $hotelData['stars']; $i++) {
                    $html .= '<i class="fas fa-star star-filled"></i>';
                }
                $html .= '</div>';
                $html .= '</div>';
                $html .= '</div>';
            }

            $html .= '</div>';
        }

        if (!empty($this->data['check_in']) || !empty($this->data['check_out'])) {
            $html .= '<div class="detail-row">';
            $html .= '<div class="detail-icon-small"><i class="fas fa-clock"></i></div>';
            $html .= '<div class="detail-text-small">';
            $html .= '<div class="detail-label-small">Check-in/Check-out</div>';
            $html .= '<div class="detail-value-small">' .
                ($this->data['check_in'] ?? '') . ' · ' .
                ($this->data['check_out'] ?? '') . '</div>';
            $html .= '</div>';
            $html .= '</div>';
        }

        if (!empty($this->data['nights'])) {
            $html .= '<div class="detail-row">';
            $html .= '<div class="detail-icon-small"><i class="fas fa-moon"></i></div>';
            $html .= '<div class="detail-text-small">';
            $html .= '<div class="detail-label-small">Noches</div>';
            $html .= '<div class="detail-value-small">' . $this->data['nights'] .
                ($this->data['nights'] == 1 ? ' noche' : ' noches') . '</div>';
            $html .= '</div>';
            $html .= '</div>';
        }

        if (!empty($this->data['room_type'])) {
            $html .= '<div class="detail-row">';
            $html .= '<div class="detail-icon-small"><i class="fas fa-bed"></i></div>';
            $html .= '<div class="detail-text-small">';
            $html .= '<div class="detail-label-small">Tipo de habitación</div>';
            $html .= '<div class="detail-value-small">' . $this->data['room_type'] . '</div>';
            $html .= '</div>';
            $html .= '</div>';
        }

        if (!empty($this->data['confirmation_number'])) {
            $html .= '<div class="detail-row">';
            $html .= '<div class="detail-icon-small"><i class="fas fa-receipt"></i></div>';
            $html .= '<div class="detail-text-small">';
            $html .= '<div class="detail-label-small">Confirmación</div>';
            $html .= '<div class="detail-value-small">' . $this->data['confirmation_number'] . '</div>';
            $html .= '</div>';
            $html .= '</div>';
        }

        $html .= '</div>';
        return $html;
    }

    private function getActivityDetailsHtml(): string
    {
        $html = '<div class="item-details">';

        if (!empty($this->data['start_time']) || !empty($this->data['end_time'])) {
            $html .= '<div class="detail-row">';
            $html .= '<div class="detail-icon-small"><i class="fas fa-clock"></i></div>';
            $html .= '<div class="detail-text-small">';
            $html .= '<div class="detail-label-small">Horario</div>';
            $html .= '<div class="detail-value-small">' .
                ($this->data['start_time'] ?? '') .
                (!empty($this->data['end_time']) ? ' - ' . $this->data['end_time'] : '') . '</div>';
            $html .= '</div>';
            $html .= '</div>';
        }

        if (!empty($this->data['location'])) {
            $html .= '<div class="detail-row">';
            $html .= '<div class="detail-icon-small"><i class="fas fa-map-marker-alt"></i></div>';
            $html .= '<div class="detail-text-small">';
            $html .= '<div class="detail-label-small">Ubicación</div>';
            $html .= '<div class="detail-value-small">' . $this->data['location'] . '</div>';
            $html .= '</div>';
            $html .= '</div>';
        }

        if (!empty($this->data['description'])) {
            $html .= '<div class="detail-row">';
            $html .= '<div class="detail-icon-small"><i class="fas fa-info-circle"></i></div>';
            $html .= '<div class="detail-text-small">';
            $html .= '<div class="detail-label-small">Descripción</div>';
            $html .= '<div class="detail-value-small">' . $this->data['description'] . '</div>';
            $html .= '</div>';
            $html .= '</div>';
        }

        $html .= '</div>';
        return $html;
    }

    private function getTransportDetailsHtml(): string
    {
        $html = '<div class="item-details">';

        if (!empty($this->data['pickup_time'])) {
            $html .= '<div class="detail-row">';
            $html .= '<div class="detail-icon-small"><i class="fas fa-clock"></i></div>';
            $html .= '<div class="detail-text-small">';
            $html .= '<div class="detail-label-small">Hora de recogida</div>';
            $html .= '<div class="detail-value-small">' . $this->data['pickup_time'] . '</div>';
            $html .= '</div>';
            $html .= '</div>';
        }

        if (!empty($this->data['pickup_location'])) {
            $html .= '<div class="detail-row">';
            $html .= '<div class="detail-icon-small"><i class="fas fa-map-marker-alt"></i></div>';
            $html .= '<div class="detail-text-small">';
            $html .= '<div class="detail-label-small">Punto de recogida</div>';
            $html .= '<div class="detail-value-small">' . $this->data['pickup_location'] . '</div>';
            $html .= '</div>';
            $html .= '</div>';
        }

        if (!empty($this->data['destination'])) {
            $html .= '<div class="detail-row">';
            $html .= '<div class="detail-icon-small"><i class="fas fa-flag-checkered"></i></div>';
            $html .= '<div class="detail-text-small">';
            $html .= '<div class="detail-label-small">Destino</div>';
            $html .= '<div class="detail-value-small">' . $this->data['destination'] . '</div>';
            $html .= '</div>';
            $html .= '</div>';
        }

        $html .= '</div>';
        return $html;
    }

    private function getNoteDetailsHtml(): string
    {
        $html = '<div class="item-details">';
        $html .= '<div class="detail-row">';
        $html .= '<div class="detail-icon-small"><i class="fas fa-sticky-note"></i></div>';
        $html .= '<div class="detail-text-small">';
        $html .= '<div class="detail-value-small">' .
            ($this->data['note_content'] ?? $this->data['notes'] ?? 'Sin contenido') . '</div>';
        $html .= '</div>';
        $html .= '</div>';
        $html .= '</div>';
        return $html;
    }

    /**
     * Get the cover image URL, falling back to the pro_state's portadaPhotoUrl if empty.
     */
    public function getCoverImageUrlAttribute($value)
    {
        if (!empty($value)) {
            return $value;
        }

        if (is_array($this->pro_state) && !empty($this->pro_state['portadaPhotoUrl'])) {
            return $this->pro_state['portadaPhotoUrl'];
        }

        return null;
    }
}
