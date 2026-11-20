<?php

namespace App\Http\Controllers;

use App\Models\Trip;
use App\Models\Person;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Http\Controllers\AirlineController;
use App\Http\Controllers\GooglePlacesController;
use App\Notifications\TripOwnershipTransferredNotification;
use App\Mail\SendTripLink;
use App\Models\TripCollaborator;
use App\Mail\TripCollaborationInvite;

class TripController extends Controller
{
    /**
     * Display a listing of trips
     */
    public function index(Request $request): View
    {
        $userId = Auth::id();
        $filter = $request->get('filter', 'personal'); // Changed default to personal

        // Lightweight columns needed to render the list in index.blade.php
        // Omit pro_state, items_data, and days_dates which are heavy JSONs
        $columns = [
            'id', 'user_id', 'code', 'title', 'start_date', 'end_date',
            'travelers', 'destination', 'status', 'summary', 'price',
            'currency', 'cover_image_url', 'share_token', 'short_token',
            'is_pro', 'views_count', 'created_at', 'updated_at'
        ];

        if ($filter === 'shared') {
            $query = Trip::select($columns)->whereHas('collaborators', function($q) use ($userId) {
                $q->where('user_id', $userId);
            })->with(['user', 'persons', 'collaborators' => function($q) use ($userId) {
                $q->where('user_id', $userId);
            }]);
        } else {
            $query = Trip::select($columns)->with(['user', 'persons'])->where('user_id', $userId);
        }

        // Calculate stats before filtering
        $allTripsQuery = Trip::where('user_id', $userId);
        $stats = [
            'total' => (clone $allTripsQuery)->count(),
            'draft' => (clone $allTripsQuery)->where('status', 'draft')->count(),
            'sent' => (clone $allTripsQuery)->where('status', 'sent')->count(),
            'reserved' => (clone $allTripsQuery)->where('status', 'reserved')->count(),
            'completed' => (clone $allTripsQuery)->where('status', 'completed')->count(),
            'discarded' => (clone $allTripsQuery)->where('status', 'discarded')->count(),
        ];

        // Apply status filter
        $status = $request->get('status', 'all');
        $query->byStatus($status);

        // Apply search
        $search = $request->get('search');
        $query->search($search);

        $trips = $query->orderBy('created_at', 'desc')->get();

        // Get header title based on filter
        $headerTitles = [
            'all' => 'Todos los Viajes',
            'draft' => 'Viajes en Diseño',
            'sent' => 'Propuestas Enviadas',
            'reserved' => 'Viajes Pagados Parcialmente',
            'completed' => 'Viajes Completados',
            'discarded' => 'Viajes Descartados'
        ];

        return view('trips.index', [
            'trips' => $trips,
            'activeTab' => $status,
            'activeMainTab' => $filter,
            'headerTitle' => $headerTitles[$status] ?? 'Todos los Viajes',
            'stats' => $stats
        ]);
    }


    /**
     * Show the new PRO editor for creating a new trip
     */
    public function createPro(): View
    {
        $isFirstTrip = Trip::where('user_id', Auth::id())->count() === 0;

        return view('trips.pro-editor', [
            'trip' => null,
            'isFirstTrip' => $isFirstTrip
        ]);
    }

    /**
     * Store a quickly created PRO trip
     */
    public function storePro(Request $request): JsonResponse
    {
        if ($request->user()->hasReachedTripLimit()) {
            return response()->json([
                'success' => false,
                'error_code' => 'LIMIT_REACHED',
                'message' => 'Has alcanzado el límite de itinerarios de tu plan.'
            ], 403);
        }

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'destination' => 'nullable|string|max:255',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'client_name' => 'nullable|string|max:255',
            'client_email' => 'nullable|email|max:255',
        ]);

        return DB::transaction(function () use ($validated) {
            $clientId = null;
            if (!empty($validated['client_name']) || !empty($validated['client_email'])) {
                if (!empty($validated['client_email'])) {
                    $client = Person::updateOrCreate(
                        [
                            'user_id' => Auth::id(),
                            'email' => $validated['client_email'],
                        ],
                        [
                            'name' => !empty($validated['client_name']) ? $validated['client_name'] : 'Viajero',
                            'type' => 'client',
                        ]
                    );
                } else {
                    $client = Person::create([
                        'user_id' => Auth::id(),
                        'name' => $validated['client_name'],
                        'email' => null,
                        'type' => 'client',
                    ]);
                }
                $clientId = $client->id;
            }

            $startDate = !empty($validated['start_date']) ? $validated['start_date'] : null;
            $endDate = !empty($validated['end_date']) ? $validated['end_date'] : $startDate;
            $destination = !empty($validated['destination']) ? $validated['destination'] : null;

            $initialProState = [
                'title' => $validated['title'],
                'destination' => $destination,
                'fechaInicio' => $startDate,
                'fechaFin' => $endDate,
                'precio' => null,
                'moneda' => 'USD',
                'totalViajeros' => 2,
                'hasPortada' => true,
                'hasCierre' => true,
                'showDefaultCierre' => true,
                'totalItems' => 0,
                'numericTabs' => [['label' => 'Día 1', 'idx' => 0]],
                'days' => [[]],
                'dayDates' => [$startDate ?? ''],
                'portadaAdultos' => 2,
                'portadaNinos' => 0,
                'portadaPhotoUrl' => '',
                'portadaItems' => [],
                'cierreItems' => [],
                'status' => 'draft'
            ];

            $trip = Trip::create([
                'user_id' => Auth::id(),
                'title' => $validated['title'],
                'destination' => $destination,
                'is_pro' => true,
                'status' => 'draft',
                'start_date' => $startDate,
                'end_date' => $endDate,
                'travelers' => 1,
                'currency' => 'USD',
                'pro_state' => $initialProState
            ]);

            $trip->generateCode();

            if ($clientId) {
                $trip->persons()->attach($clientId);
            }

            return response()->json([
                'success' => true,
                'redirect_url' => route('trips.edit', $trip->id),
                'trip_id' => $trip->id
            ]);
        });
    }


    /**
     * Show the form for editing the specified trip
     */
    public function edit(Trip $trip): View|\Illuminate\Http\RedirectResponse
    {
        // Ensure the trip belongs to the authenticated user or has edit permission
        if (!$trip->canEdit(Auth::id())) {
            abort(403, 'No tienes permiso para editar este viaje.');
        }

        if ($trip->isLockedByPlan()) {
            return redirect()->route('trips.index', ['locked_trip' => 1]);
        }

        $isFirstTrip = Trip::where('user_id', Auth::id())->count() <= 1;

        return view('trips.pro-editor', [
            'trip' => $trip->load(['persons']),
            'isFirstTrip' => $isFirstTrip
        ]);
    }

    /**
     * Get PRO data for a trip (JSON)
     */
    public function getProData(Trip $trip): JsonResponse
    {
        // Ensure the trip belongs to the authenticated user or has permission
        if (!$trip->canView(Auth::id())) {
            return response()->json(['success' => false, 'message' => 'No autorizado'], 403);
        }

        if (!$trip->is_pro) {
            return response()->json(['success' => false, 'message' => 'Este viaje no es PRO'], 400);
        }

        if (!$trip->pro_state) {
            return response()->json(['success' => false, 'message' => 'El viaje no tiene contenido diseñado aún. Por favor, edítalo primero.'], 400);
        }

        return response()->json([
            'success' => true,
            'pro_state' => $trip->pro_state,
            'status' => $trip->status,
            'user_name' => $trip->user->display_name ?? 'Viantryp',
            'user_full_name' => ($trip->user->name ?? '') . ' ' . ($trip->user->last_name ?? ''),
            'theme_color' => $trip->user->theme_color ?? '#2b2d42',
            'display_name_type' => $trip->user->display_name_type ?? 'personal',
            'agency_logo' => $trip->user->agency_logo ? asset('storage/' . $trip->user->agency_logo) : null,
            'agency_name' => $trip->user->agency_name ?? '',
            'user_plan' => $trip->user->plan ?? 'básico',
            'is_trial_active' => $trip->user->isTrialActive(),
            'carto_api_key' => config('services.carto.api_key', '')
        ]);
    }


    /**
     * Remove the specified trip
     */
    public function destroy(Trip $trip): JsonResponse
    {
        // Ensure the trip belongs to the authenticated user
        if ($trip->user_id !== Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para eliminar este viaje.'
            ], 403);
        }

        $trip->delete();

        return response()->json([
            'success' => true,
            'message' => 'Viaje eliminado exitosamente'
        ]);
    }

    /**
     * Update trip status
     */
    public function updateStatus(Request $request, Trip $trip): JsonResponse
    {
        // Ensure the trip belongs to the authenticated user
        if ($trip->user_id !== Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para actualizar este viaje.'
            ], 403);
        }

        if ($trip->isLockedByPlan()) {
            return response()->json([
                'success' => false,
                'error_code' => 'LIMIT_REACHED',
                'limit_type' => 'trip_locked',
                'message' => 'Este itinerario está bloqueado en tu Plan Básico (solo tu último itinerario creado está activo para edición). Mejora tu plan para desbloquear todos tus viajes.'
            ], 403);
        }

        $userStatuses = Auth::user()->getCustomStatuses();
        $validKeys = implode(',', array_keys($userStatuses));

        $validated = $request->validate([
            'status' => 'required|string|in:' . $validKeys
        ]);

        $trip->update(['status' => $validated['status']]);

        return response()->json([
            'success' => true,
            'message' => 'Estado del viaje actualizado exitosamente',
            'trip' => $trip
        ]);
    }

    /**
     * Update user's custom status labels and custom statuses list
     */
    public function updateCustomStatuses(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'statuses' => 'required|array',
            'statuses.*.key' => 'required|string|max:50',
            'statuses.*.label' => 'required|string|max:50',
            'statuses.*.color' => 'nullable|string|max:20',
        ]);

        $statusesMap = [];
        foreach ($validated['statuses'] as $item) {
            $key = trim($item['key']);
            $label = trim($item['label']);
            $color = trim($item['color'] ?? 'blue');
            if (!empty($key) && !empty($label)) {
                $statusesMap[$key] = [
                    'label' => $label,
                    'color' => $color
                ];
            }
        }

        $user = Auth::user();
        $user->custom_statuses = $statusesMap;
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Nombres y colores de estados guardados correctamente.',
            'custom_statuses' => $user->getCustomStatuses(),
        ]);
    }

    /**
     * Update trip code
     */
    public function updateCode(Request $request, Trip $trip): JsonResponse
    {
        // Ensure the trip belongs to the authenticated user
        if ($trip->user_id !== Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para actualizar este viaje.'
            ], 403);
        }

        if ($trip->isLockedByPlan()) {
            return response()->json([
                'success' => false,
                'error_code' => 'LIMIT_REACHED',
                'limit_type' => 'trip_locked',
                'message' => 'Este itinerario está bloqueado en tu Plan Básico. Mejora tu plan para editarlo.'
            ], 403);
        }

        $validated = $request->validate([
            'code' => 'required|string|max:20|unique:trips,code,' . $trip->id
        ]);

        $trip->update(['code' => strtoupper($validated['code'])]);

        return response()->json([
            'success' => true,
            'message' => 'Identificador del viaje actualizado exitosamente',
            'trip' => $trip
        ]);
    }

    /**
     * Inline update for trip fields (title, client email)
     */
    public function inlineUpdate(Request $request, Trip $trip): JsonResponse
    {
        // Ensure the trip belongs to the authenticated user
        if ($trip->user_id !== Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para actualizar este viaje.'
            ], 403);
        }

        if ($trip->isLockedByPlan()) {
            return response()->json([
                'success' => false,
                'error_code' => 'LIMIT_REACHED',
                'limit_type' => 'trip_locked',
                'message' => 'Este itinerario está bloqueado en tu Plan Básico. Mejora tu plan para editarlo.'
            ], 403);
        }

        $validated = $request->validate([
            'field' => 'required|in:title,client_email,client_name',
            'value' => 'nullable|string|max:255'
        ]);

        $field = $validated['field'];
        $value = $validated['value'];

        if ($field === 'title') {
            if (empty($value)) {
                return response()->json(['success' => false, 'message' => 'El título es requerido'], 422);
            }
            $trip->update(['title' => $value]);
        }
        elseif ($field === 'client_email') {
            $ownerId = $trip->user_id;
            if (empty($value)) {
                // If clearing email, we can just null it out on the existing client if any
                $client = $trip->persons()->where('type', 'client')->where('user_id', $ownerId)->first();
                if ($client) {
                    $client->update(['email' => null]);
                }
            } else {
                // Check if a person with this email already exists for this trip owner
                $existingPerson = Person::where('user_id', $ownerId)->where('email', $value)->first();
                if ($existingPerson) {
                    // Switch trip to this existing person
                    $trip->persons()->where('type', 'client')->detach();
                    $trip->persons()->attach($existingPerson->id);
                } else {
                    // Update current client owned by this user or create new one
                    $client = $trip->persons()->where('type', 'client')->where('user_id', $ownerId)->first();
                    if ($client) {
                        $client->update(['email' => $value]);
                    } else {
                        $trip->persons()->where('type', 'client')->detach();
                        $newClient = Person::create([
                            'user_id' => $ownerId,
                            'name' => 'Viajero',
                            'email' => $value,
                            'type' => 'client'
                        ]);
                        $trip->persons()->attach($newClient->id);
                    }
                }
            }
        }
        elseif ($field === 'client_name') {
            $ownerId = $trip->user_id;
            $client = $trip->persons()->where('type', 'client')->where('user_id', $ownerId)->first();
            if ($client) {
                $client->update(['name' => $value ?: 'Viajero']);
            }
            else if (!empty($value)) {
                $trip->persons()->where('type', 'client')->detach();
                $newClient = Person::create([
                    'user_id' => $ownerId,
                    'name' => $value,
                    'email' => null, // Now allowed after migration
                    'type' => 'client'
                ]);
                $trip->persons()->attach($newClient->id);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Actualizado exitosamente'
        ]);
    }

    /**
     * Update or assign client details (name and email) for a trip
     */
    public function updateClient(Request $request, Trip $trip): JsonResponse
    {
        // Ensure the trip belongs to the authenticated user or can edit
        if ($trip->user_id !== Auth::id() && !$trip->canEdit(Auth::id())) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para actualizar este viaje.'
            ], 403);
        }

        if ($trip->isLockedByPlan()) {
            return response()->json([
                'success' => false,
                'error_code' => 'LIMIT_REACHED',
                'limit_type' => 'trip_locked',
                'message' => 'Este itinerario está bloqueado en tu Plan Básico. Mejora tu plan para editarlo.'
            ], 403);
        }

        $validated = $request->validate([
            'client_name' => 'nullable|string|max:255',
            'client_email' => 'nullable|email|max:255',
        ]);

        $name = trim($validated['client_name'] ?? '');
        $email = !empty($validated['client_email']) ? trim($validated['client_email']) : null;

        if (empty($name) && empty($email)) {
            // Unlink any existing client
            $trip->persons()->where('type', 'client')->detach();
            return response()->json([
                'success' => true,
                'message' => 'Cliente desvinculado exitosamente.',
                'client' => null
            ]);
        }

        $ownerId = $trip->user_id;
        $client = null;
        if ($email) {
            $existingPerson = Person::where('user_id', $ownerId)->where('email', $email)->first();
            if ($existingPerson) {
                if (!empty($name)) {
                    $existingPerson->update(['name' => $name]);
                }
                $trip->persons()->where('type', 'client')->detach();
                $trip->persons()->syncWithoutDetaching([$existingPerson->id]);
                $client = $existingPerson;
            }
        }

        if (!$client) {
            $client = $trip->persons()->where('type', 'client')->where('user_id', $ownerId)->first();
            if ($client) {
                $client->update([
                    'name' => !empty($name) ? $name : ($client->name ?: 'Viajero'),
                    'email' => $email
                ]);
            } else {
                $trip->persons()->where('type', 'client')->detach();
                $client = Person::create([
                    'user_id' => $ownerId,
                    'name' => !empty($name) ? $name : 'Viajero',
                    'email' => $email,
                    'type' => 'client'
                ]);
                $trip->persons()->attach($client->id);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Cliente actualizado exitosamente.',
            'client' => [
                'id' => $client->id,
                'name' => $client->name,
                'email' => $client->email
            ]
        ]);
    }


    /**
     * Share trip preview (public access via token)
     */
    public function share(Request $request): View
    {
        $token = $request->route('token');

        $trip = Trip::findByShareToken($token);

        if (!$trip) {
            abort(404, 'Enlace de compartición no válido o expirado.');
        }

        // Increment views count
        $trip->incrementViews();

        return view('trips.pro-share', [
            'trip' => $trip->load('user', 'documents')
        ]);
    }

    /**
     * Duplicate trip
     */
    public function duplicate(Trip $trip): JsonResponse
    {
        // Ensure the trip belongs to the authenticated user or has view permission
        if (!$trip->canView(Auth::id())) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para duplicar este viaje.'
            ], 403);
        }

        if (Auth::user()->hasReachedTripLimit()) {
            return response()->json([
                'success' => false,
                'error_code' => 'LIMIT_REACHED',
                'message' => 'Has alcanzado el límite de itinerarios de tu plan. Por favor, sube de nivel para duplicar viajes.'
            ], 403);
        }

        $newTrip = $trip->replicate();
        $newTrip->title = $trip->title . ' (Copia)';
        $newTrip->status = Trip::STATUS_DRAFT;
        $newTrip->user_id = Auth::id(); // Ensure the duplicate belongs to the current user
        $newTrip->code = null; 
        $newTrip->share_token = null;
        $newTrip->short_token = null;
        $newTrip->save();

        // Generate a new unique code for the duplicated trip
        $newTrip->generateCode();

        return response()->json([
            'success' => true,
            'message' => 'Viaje duplicado exitosamente',
            'trip' => $newTrip
        ]);
    }

    /**
     * Bulk delete trips
     */
    public function bulkDelete(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'trip_ids' => 'required|array',
            'trip_ids.*' => 'integer|exists:trips,id'
        ]);

        // Ensure all trips belong to the authenticated user
        $userTrips = Trip::whereIn('id', $validated['trip_ids'])
            ->where('user_id', Auth::id())
            ->pluck('id')
            ->toArray();

        if (count($userTrips) !== count($validated['trip_ids'])) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para eliminar algunos de los viajes seleccionados.'
            ], 403);
        }

        $deletedCount = Trip::whereIn('id', $userTrips)->delete();

        return response()->json([
            'success' => true,
            'message' => "{$deletedCount} viajes eliminados exitosamente"
        ]);
    }

    /**
     * Bulk duplicate trips
     */
    public function bulkDuplicate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'trip_ids' => 'required|array',
            'trip_ids.*' => 'integer|exists:trips,id'
        ]);

        // Ensure all trips belong to the authenticated user
        $trips = Trip::whereIn('id', $validated['trip_ids'])
            ->where('user_id', Auth::id())
            ->get();

        if ($trips->count() !== count($validated['trip_ids'])) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para duplicar algunos de los viajes seleccionados.'
            ], 403);
        }

        $user = Auth::user();
        if ($user->hasReachedTripLimit()) {
            return response()->json([
                'success' => false,
                'error_code' => 'LIMIT_REACHED',
                'message' => 'Has alcanzado el límite de itinerarios de tu plan. Por favor, sube de nivel para duplicar viajes.'
            ], 403);
        }

        $limits = $user->getPlanLimits();
        $currentCount = Trip::where('user_id', $user->id)->count();

        if ($limits['max_trips'] < 1000000 && ($currentCount + $trips->count()) > $limits['max_trips']) {
            return response()->json([
                'success' => false,
                'error_code' => 'LIMIT_REACHED',
                'message' => "No puedes duplicar {$trips->count()} viaje(s) porque superaría el límite de {$limits['max_trips']} itinerarios de tu plan."
            ], 403);
        }

        $duplicatedCount = 0;

        foreach ($trips as $trip) {
            $newTrip = $trip->replicate();
            $newTrip->title = $trip->title . ' (Copia)';
            $newTrip->status = Trip::STATUS_DRAFT;
            $newTrip->user_id = Auth::id(); // Ensure the duplicate belongs to the current user
            $newTrip->code = null;
            $newTrip->share_token = null;
            $newTrip->short_token = null;
            $newTrip->save();

            // Generate a new unique code for the duplicated trip
            $newTrip->generateCode();

            $duplicatedCount++;
        }

        return response()->json([
            'success' => true,
            'message' => "{$duplicatedCount} viajes duplicados exitosamente"
        ]);
    }

    /**
     * Generate share token for trip (supports optional regenerate flag to rotate/revoke previous link)
     */
    public function generateShareToken(Request $request, Trip $trip): JsonResponse
    {
        // Ensure the trip belongs to the authenticated user
        if ($trip->user_id !== Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para compartir este viaje.'
            ], 403);
        }

        if ($request->boolean('regenerate')) {
            $trip->generateShareToken();
        }

        $shareUrl = $trip->getShareUrl();

        return response()->json([
            'success' => true,
            'message' => 'Enlace de compartición generado exitosamente',
            'share_url' => $shareUrl,
            'share_token' => $trip->share_token
        ]);
    }

    /**
     * Save PRO trip state and return share URL
     */
    public function saveProState(Request $request, Trip $trip): JsonResponse
    {
        // Ensure the trip belongs to the authenticated user or has edit permission
        if (!$trip->canEdit(Auth::id())) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para guardar cambios en este viaje.'
            ], 403);
        }

        if ($trip->isLockedByPlan()) {
            return response()->json([
                'success' => false,
                'error_code' => 'LIMIT_REACHED',
                'limit_type' => 'trip_locked',
                'message' => 'Este itinerario está bloqueado porque supera el límite de tu Plan Básico (solo tu último itinerario creado está habilitado para edición). Mejora tu plan para desbloquear todos tus viajes.'
            ], 403);
        }

        $validated = $request->validate([
            'pro_state' => 'required|array'
        ]);

        // Evaluate plan limits against the trip owner so collaborators inherit the owner's plan limits
        $owner = $trip->user ?: Auth::user();
        $effectivePlan = $owner ? $owner->effective_plan : 'básico';

        if (!in_array($effectivePlan, [\App\Models\User::PLAN_COLABORATIVO, \App\Models\User::PLAN_CORPORATIVO])) {
            $tempTrip = clone $trip;
            $tempTrip->pro_state = $validated['pro_state'];
            $maxPlaces = ($effectivePlan === \App\Models\User::PLAN_AVANZADO) ? 50 : 5;

            if ($tempTrip->countGooglePlacesItems() > $maxPlaces) {
                $msg = ($effectivePlan === \App\Models\User::PLAN_AVANZADO)
                    ? 'Has alcanzado el límite de 50 consultas de Google Places por itinerario para el Plan Viajero Pro. Actualiza al Plan Negocios para consultas ilimitadas.'
                    : 'Has alcanzado el límite de 5 consultas de Google Places por itinerario para el Plan Básico. Actualiza al Plan Viajero Pro para hasta 50 consultas.';

                return response()->json([
                    'success' => false,
                    'error_code' => 'LIMIT_REACHED',
                    'limit_type' => 'google_places',
                    'message' => $msg
                ], 403);
            }
        }

        $tripData = [
            'pro_state' => $validated['pro_state']
        ];

        // Sync title and destination from pro_state to trips table if present
        if (isset($validated['pro_state']['title'])) {
            $tripData['title'] = $validated['pro_state']['title'];
        }
        if (isset($validated['pro_state']['destination'])) {
            $tripData['destination'] = $validated['pro_state']['destination'];
        }

        // Sync dates from pro_state to trips table
        if (isset($validated['pro_state']['fechaInicio'])) {
            $tripData['start_date'] = $validated['pro_state']['fechaInicio'];
        }
        if (isset($validated['pro_state']['fechaFin'])) {
            $tripData['end_date'] = $validated['pro_state']['fechaFin'];
        }

        // Sync cover image from pro_state to trips table
        if (isset($validated['pro_state']['portadaPhotoUrl'])) {
            $tripData['cover_image_url'] = $validated['pro_state']['portadaPhotoUrl'];
        }

        // Sync price and currency from pro_state to trips table
        if (isset($validated['pro_state']['precio'])) {
            $tripData['price'] = $validated['pro_state']['precio'];
        }
        if (isset($validated['pro_state']['moneda'])) {
            $tripData['currency'] = $validated['pro_state']['moneda'];
        }

        $trip->update($tripData);

        $shareUrl = $trip->getShareUrl();

        return response()->json([
            'success' => true,
            'message' => 'Estado PRO guardado exitosamente',
            'share_url' => $shareUrl,
            'share_token' => $trip->share_token
        ]);
    }
    /**
     * Upload attachment for PRO editor elements (PDF/Images)
     */
    public function uploadAttachment(Request $request, Trip $trip): JsonResponse
    {
        // Ensure the trip belongs to the authenticated user or has edit permission
        if (!$trip->canEdit(Auth::id())) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para subir documentos a este viaje.'
            ], 403);
        }

        if ($trip->isLockedByPlan()) {
            return response()->json([
                'success' => false,
                'error_code' => 'LIMIT_REACHED',
                'limit_type' => 'trip_locked',
                'message' => 'Este itinerario está bloqueado en tu Plan Básico. Mejora tu plan para subir archivos en este viaje.'
            ], 403);
        }

        $owner = $trip->user ?: $request->user();
        $effectivePlan = $owner ? $owner->effective_plan : 'básico';
        if ($trip->hasReachedAttachmentLimit($owner) || ($owner && $owner->hasReachedAttachmentLimit($trip))) {
            $msg = ($effectivePlan === \App\Models\User::PLAN_AVANZADO)
                ? 'Has alcanzado el límite de 20 archivos adjuntos por itinerario para el Plan Viajero Pro. Actualiza al Plan Negocios para adjuntos ilimitados.'
                : 'Has alcanzado el límite de 5 archivos adjuntos por itinerario para el Plan Básico. Actualiza al Plan Viajero Pro para hasta 20 adjuntos por viaje.';

            return response()->json([
                'success' => false,
                'error_code' => 'LIMIT_REACHED',
                'limit_type' => 'attachments',
                'message' => $msg
            ], 403);
        }

        $request->validate([
            'file' => 'required|file|max:5120|mimes:pdf,jpg,jpeg,png,webp,doc,docx,txt'
        ]);

        $file = $request->file('file');

        // Generate a unique filename using server-detected extension
        $extension = $file->extension() ?: $file->getClientOriginalExtension() ?: 'bin';
        $filename = \Illuminate\Support\Str::uuid() . '.' . $extension;
        $path = 'documents/' . $filename;

        // Store file in private local disk (outside public/storage)
        $stored = \Illuminate\Support\Facades\Storage::disk('local')->put($path, $file->get());

        if (!$stored) {
            return response()->json([
                'success' => false,
                'message' => 'Error al guardar el archivo.'
            ], 500);
        }

        // Create document record
        $document = \App\Models\TripDocument::create([
            'trip_id' => $trip->id,
            'user_id' => Auth::id(),
            'type' => 'pro_attachment',
            'item_id' => null,
            'original_name' => $file->getClientOriginalName(),
            'filename' => $filename,
            'path' => $path,
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize()
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Archivo subido exitosamente.',
            'document_id' => $document->id,
            'url' => route('documents.download', $document->id),
            'original_name' => $file->getClientOriginalName()
        ]);
    }


    /**
     * Send trip link via email
     */
    public function sendEmail(Request $request, Trip $trip): JsonResponse
    {
        // Ensure the trip belongs to the authenticated user
        if ($trip->user_id !== Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para enviar este viaje.'
            ], 403);
        }


        $validated = $request->validate([
            'email' => 'required|email',
            'message' => 'nullable|string|max:1000'
        ]);

        try {
            Mail::to($validated['email'])->send(new SendTripLink($trip, $validated['message'] ?? null));

            return response()->json([
                'success' => true,
                'message' => 'El enlace del viaje ha sido enviado exitosamente.'
            ]);
        }
        catch (\Exception $e) {
            Log::error('Error sending trip email: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'No se pudo enviar el correo. Por favor intenta de nuevo.'
            ], 500);
        }
    }

    /**
     * Upload or update trip cover image
     */
    public function uploadCover(Request $request, Trip $trip): JsonResponse
    {
        // Ensure the trip belongs to the authenticated user or has edit permission
        if (!$trip->canEdit(Auth::id())) {
            return response()->json(['success' => false, 'message' => 'No tienes permiso para actualizar este viaje.'], 403);
        }

        if ($trip->isLockedByPlan()) {
            return response()->json([
                'success' => false,
                'error_code' => 'LIMIT_REACHED',
                'limit_type' => 'trip_locked',
                'message' => 'Este itinerario está bloqueado en tu Plan Básico. Mejora tu plan para editarlo.'
            ], 403);
        }

        $validated = $request->validate([
            'cover' => 'required|image|max:5120' // max 5MB
        ]);

        $file = $request->file('cover');

        // Fallback: allow a base64 data URL in 'cover_data_url' (set by client FileReader preview)
        $coverDataUrl = $request->input('cover_data_url');

        if (!$file && !$coverDataUrl) {
            return response()->json(['success' => false, 'message' => 'Archivo no encontrado.'], 422);
        }

        // If the client sent a data URL (preview), store that instead of relying on UploadedFile
        if (!$file && $coverDataUrl) {
            try {
                if (preg_match('/^data:(image\/[^;]+);base64,(.*)$/', $coverDataUrl, $matches)) {
                    $mime = strtolower($matches[1]);
                    $data = base64_decode($matches[2]);
                    $rawExt = strtolower(explode('/', $mime)[1] ?? 'png');
                    if ($rawExt === 'jpeg') {
                        $rawExt = 'jpg';
                    }
                    $extension = in_array($rawExt, ['jpg', 'png', 'webp', 'gif'], true) ? $rawExt : 'png';
                    $filename = 'cover_' . $trip->id . '_' . time() . '.' . $extension;
                    $relativePath = 'trip-covers/' . $filename;
                    \Illuminate\Support\Facades\Storage::disk('public')->put($relativePath, $data);
                    $coverUrl = asset('storage/' . $relativePath);
                }
                else {
                    Log::error('Invalid cover_data_url format', ['trip_id' => $trip->id]);
                    return response()->json(['success' => false, 'message' => 'Formato de imagen inválido.'], 422);
                }
            }
            catch (\Exception $e) {
                Log::error('Cover upload (data URL) exception: ' . $e->getMessage(), ['trip_id' => $trip->id, 'exception' => $e]);
                return response()->json(['success' => false, 'message' => 'Error al guardar la portada desde data URL.'], 500);
            }
        }
        else {
            // Guard against missing temporary path (can happen in some PHP configs)
            try {
                $real = $file->getRealPath();
            }
            catch (\Exception $e) {
                $real = null;
            }

            // If real path is empty, try alternative pathname and manual storage
            if (empty($real)) {
                $altPath = $file->getPathname();
                if ($altPath && file_exists($altPath)) {
                    try {
                        $rawExt = strtolower($file->extension() ?: $file->getClientOriginalExtension() ?: pathinfo($altPath, PATHINFO_EXTENSION) ?: 'png');
                        $extension = in_array($rawExt, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true) ? $rawExt : 'png';
                        $filename = 'cover_' . $trip->id . '_' . time() . '.' . $extension;
                        $relativePath = 'trip-covers/' . $filename;
                        \Illuminate\Support\Facades\Storage::disk('public')->put($relativePath, fopen($altPath, 'r'));
                        $coverUrl = asset('storage/' . $relativePath);
                    }
                    catch (\Exception $e) {
                        Log::error('Cover upload manual put failed', ['trip_id' => $trip->id, 'exception' => $e->getMessage()]);
                        return response()->json(['success' => false, 'message' => 'No se pudo guardar la imagen desde el archivo temporal.'], 500);
                    }
                }
                else {
                    Log::error('Cover upload failed: uploaded file has no real path and no pathname', ['trip_id' => $trip->id]);
                    return response()->json(['success' => false, 'message' => 'Archivo temporal no disponible en el servidor.'], 500);
                }
            }
            else {
                // Store in public disk under trip-covers
                try {
                    $path = $file->store('trip-covers', 'public');
                    if (!$path) {
                        Log::error('Cover upload store returned false', ['trip_id' => $trip->id]);
                        return response()->json(['success' => false, 'message' => 'No se pudo guardar la imagen en el disco.'], 500);
                    }
                    $coverUrl = asset('storage/' . $path);
                }
                catch (\Exception $e) {
                    Log::error('Cover upload exception: ' . $e->getMessage(), ['trip_id' => $trip->id, 'exception' => $e]);
                    return response()->json(['success' => false, 'message' => 'Error al guardar la portada.'], 500);
                }
            }
        }

        // Persist to trip
        $trip->cover_image_url = $coverUrl;
        $trip->save();

        return response()->json(['success' => true, 'cover_url' => $coverUrl]);
    }

    /**
     * Search Unsplash for cover images
     */
    public function searchUnsplash(Request $request)
    {
        $query = $request->input('query', 'travel');
        $page = $request->input('page', 1);
        $perPage = $request->input('per_page', 24);

        $tripId = $request->input('trip_id');
        if ($tripId) {
            $trip = Trip::find($tripId);
            if (!$trip || !$trip->canEdit(Auth::id())) {
                return response()->json([
                    'success' => false,
                    'message' => 'No autorizado para este viaje.'
                ], 403);
            }
            if ($trip->hasReachedUnsplashLimit($request->user())) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'LIMIT_REACHED',
                    'limit_type' => 'unsplash',
                    'message' => 'Has alcanzado el límite de 10 fotos de Unsplash por itinerario para el Plan Básico. Actualiza a Viajero Pro para imágenes ilimitadas.'
                ], 403);
            }
        }

        $accessKey = config('services.unsplash.access_key');

        if (empty($accessKey)) {
            return response()->json([
                'success' => false,
                'message' => 'Unsplash API key not configured.'
            ], 400);
        }

        try {
            $response = \Illuminate\Support\Facades\Http::get('https://api.unsplash.com/search/photos', [
                'client_id' => $accessKey,
                'query' => $query,
                'page' => $page,
                'per_page' => $perPage,
                'orientation' => 'landscape'
            ]);

            if ($response->successful()) {
                $data = $response->json();

                // Format response to only send exactly what we need
                $images = [];
                if (isset($data['results'])) {
                    foreach ($data['results'] as $result) {
                        $images[] = [
                            'id' => $result['id'],
                            'url_thumb' => $result['urls']['small'],
                            'url_full' => $result['urls']['regular'],
                            'author_name' => $result['user']['name'] ?? 'Unknown',
                            'author_link' => ($result['user']['links']['html'] ?? '#') . '?utm_source=viantryp&utm_medium=referral',
                        ];
                    }
                }

                return response()->json([
                    'success' => true,
                    'images' => $images,
                    'total_pages' => $data['total_pages'] ?? 1
                ]);
            }

            Log::warning('Unsplash API non-200 response', ['status' => $response->status(), 'body' => $response->body()]);
            return response()->json([
                'success' => false,
                'message' => 'Error fetching images from Unsplash.'
            ], $response->status());

        }
        catch (\Exception $e) {
            Log::error('Unsplash API Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Internal server error while fetching images.'
            ], 500);
        }
    }


    /**
     * Invite a collaborator to a trip
     */
    public function inviteCollaborator(Request $request, Trip $trip): JsonResponse
    {
        if ($trip->user_id != Auth::id()) {
            return response()->json(['success' => false, 'message' => 'No autorizado'], 403);
        }

        $validated = $request->validate([
            'email' => 'required|email',
            'role' => 'required|in:editor,viewer'
        ]);

        if ($validated['role'] === 'editor') {
            $limits = Auth::user()->getPlanLimits();
            if (($limits['max_editors'] ?? 0) <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tu plan actual no incluye colaboradores de edición. Por favor, mejora tu plan para añadir colaboradores.'
                ], 403);
            }

            // Check if this email is already a collaborator for ANY trip of this user
            $alreadyCollaborator = \DB::table('trip_collaborators')
                ->join('trips', 'trip_collaborators.trip_id', '=', 'trips.id')
                ->where('trips.user_id', Auth::id())
                ->where('trip_collaborators.email', $validated['email'])
                ->where('trip_collaborators.role', 'editor')
                ->exists();

            if (!$alreadyCollaborator && Auth::user()->hasReachedEditorLimit()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Has alcanzado el límite de editores de tu plan. Por favor, sube de nivel para añadir más colaboradores.'
                ], 403);
            }
        }

        $token = \Illuminate\Support\Str::random(40);
        $invitedUser = \App\Models\User::where('email', $validated['email'])->first();

        \App\Models\TripCollaborator::updateOrCreate(
            ['trip_id' => $trip->id, 'email' => $validated['email']],
            [
                'user_id' => $invitedUser ? $invitedUser->id : null,
                'role' => $validated['role'],
                'token' => $token,
                'accepted_at' => null // Reset if re-inviting
            ]
        );

        $inviteUrl = route('trips.accept-invite', ['token' => $token]);

        try {
            \Illuminate\Support\Facades\Mail::to($validated['email'])->send(new \App\Mail\TripCollaborationInvite($trip, $validated['role'], $inviteUrl));
            
            // Send database notification if user exists
            if ($invitedUser) {
                $invitedUser->notify(new \App\Notifications\TripSharedNotification($trip, Auth::user(), $validated['role'], $inviteUrl));
            }
            
            return response()->json(['success' => true, 'message' => 'Invitación enviada con éxito.']);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Error sending collaboration invite: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error al enviar el correo.'], 500);
        }
    }

    /**
     * Accept a collaboration invitation
     */
    public function acceptInvite(string $token)
    {
        if (!\Illuminate\Support\Facades\Auth::check()) {
            return redirect()->route('login')->with('info', 'Por favor, inicia sesión para aceptar la invitación.');
        }

        $collaborator = \App\Models\TripCollaborator::where('token', $token)->first();

        if (!$collaborator) {
            abort(404, 'Invitación no válida.');
        }

        if ($collaborator->email !== \Illuminate\Support\Facades\Auth::user()->email) {
            abort(403, 'Esta invitación no es para tu correo actual.');
        }

        $collaborator->update([
            'user_id' => \Illuminate\Support\Facades\Auth::id(),
            'accepted_at' => now(),
            'token' => null // Clear token after acceptance
        ]);

        return redirect()->route('trips.index', ['filter' => 'shared'])
            ->with('success', "Ahora colaboras en el viaje: {$collaborator->trip->title}");
    }

    /**
     * Transfer ownership of a trip to another user
     */
    public function transferOwnership(Request $request, Trip $trip): JsonResponse
    {
        if ($trip->user_id !== Auth::id()) {
            return response()->json(['success' => false, 'message' => 'No autorizado'], 403);
        }

        $validated = $request->validate([
            'email' => 'required|email'
        ]);

        $newOwner = \App\Models\User::where('email', $validated['email'])->first();

        if (!$newOwner) {
            return response()->json(['success' => false, 'message' => 'El usuario no existe en el sistema.'], 404);
        }

        if ($newOwner->id === Auth::id()) {
            return response()->json(['success' => false, 'message' => 'Ya eres el propietario de este viaje.'], 400);
        }

        $oldOwnerId = $trip->user_id;

        // Perform transfer
        $trip->user_id = $newOwner->id;
        $trip->save();

        // Ensure old owner remains as editor
        TripCollaborator::updateOrCreate(
            ['trip_id' => $trip->id, 'user_id' => $oldOwnerId],
            [
                'email' => Auth::user()->email,
                'role' => 'editor',
                'accepted_at' => now(),
                'token' => null
            ]
        );

        // Remove new owner from collaborators if they were there
        TripCollaborator::where('trip_id', $trip->id)
            ->where('user_id', $newOwner->id)
            ->delete();

        // Notify new owner
        $newOwner->notify(new TripOwnershipTransferredNotification($trip, Auth::user()));

        return response()->json(['success' => true, 'message' => "Viaje transferido a {$newOwner->name} exitosamente."]);
    }

    /**
     * Get collaborators for a trip
     */
    public function getCollaborators(Trip $trip): JsonResponse
    {
        if ($trip->user_id !== Auth::id()) {
            return response()->json(['success' => false, 'message' => 'No autorizado'], 403);
        }

        $collaborators = $trip->collaborators()->get(['id', 'email', 'role', 'accepted_at']);

        return response()->json([
            'success' => true,
            'collaborators' => $collaborators
        ]);
    }

    /**
     * Remove a collaborator from a trip
     */
    public function removeCollaborator(Request $request, Trip $trip): JsonResponse
    {
        if ($trip->user_id !== Auth::id()) {
            return response()->json(['success' => false, 'message' => 'No autorizado'], 403);
        }

        $validated = $request->validate([
            'email' => 'required|email'
        ]);

        $deleted = $trip->collaborators()->where('email', $validated['email'])->delete();

        if ($deleted) {
            return response()->json(['success' => true, 'message' => 'Colaborador eliminado exitosamente.']);
        }

        return response()->json(['success' => false, 'message' => 'Colaborador no encontrado.'], 404);
    }

    /**
     * Leave a shared trip collaboration
     */
    public function leaveCollaboration(Trip $trip): JsonResponse
    {
        $userId = Auth::id();
        $userEmail = Auth::user()->email;

        // Verify that the user is actually a collaborator on this trip
        $collaborator = $trip->collaborators()
            ->where(function($q) use ($userId, $userEmail) {
                $q->where('user_id', $userId)
                  ->orWhere('email', $userEmail);
            })->first();

        if (!$collaborator) {
            return response()->json(['success' => false, 'message' => 'No colaboras en este viaje'], 403);
        }

        // Send a notification to the owner of the trip BEFORE deleting the collaboration
        $owner = $trip->user;
        if ($owner) {
            $owner->notify(new \App\Notifications\CollaboratorLeftTripNotification($trip, Auth::user()));
        }

        // Delete the collaboration entry
        $collaborator->delete();

        return response()->json(['success' => true, 'message' => 'Has dejado de colaborar en este viaje exitosamente.']);
    }
}
