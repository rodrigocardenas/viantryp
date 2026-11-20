<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCopilotRequest;
use App\Models\Trip;
use App\Models\TripDocument;
use App\Services\TripAiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class TripAiController extends Controller
{
    protected TripAiService $aiService;

    public function __construct(TripAiService $aiService)
    {
        $this->aiService = $aiService;
    }

    /**
     * Handle AI chat agent requests with optional files.
     */
    public function handleChat(StoreCopilotRequest $request, Trip $trip): JsonResponse
    {
        // 1. Authorization check
        if (!$trip->canEdit(Auth::id())) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para editar este itinerario.',
                'response_text' => 'No tienes permiso para editar este itinerario.',
                'suggested_actions' => []
            ], 403);
        }

        if ($trip->isLockedByPlan()) {
            return response()->json([
                'success' => false,
                'error_code' => 'LIMIT_REACHED',
                'limit_type' => 'trip_locked',
                'message' => 'Este itinerario está bloqueado en tu Plan Básico. Mejora tu plan para editar este viaje.',
                'response_text' => 'Este itinerario está bloqueado en tu Plan Básico (solo tu último itinerario creado está activo para edición). Mejora tu plan para desbloquearlo.',
                'suggested_actions' => []
            ], 403);
        }

        // 1.2 Check AI queries limit for this trip
        if ($trip->hasReachedAiLimit(Auth::user())) {
            return response()->json([
                'success' => false,
                'error_code' => 'LIMIT_REACHED',
                'message' => 'Has alcanzado el límite de 5 interacciones con Tryp IA (Asistente de Viantryp) para este viaje en el Plan Básico. Actualiza a Viajero Pro para asistencia ilimitada.',
                'response_text' => 'Has alcanzado el límite de 5 interacciones con Tryp IA (Asistente de Viantryp) para este viaje en el Plan Básico. Actualiza tu plan a Viajero Pro para disfrutar de asistencia IA ilimitada.',
                'suggested_actions' => []
            ], 403);
        }

        // 1.1 Limpieza de Historial de chat previo para este viaje
        session()->forget("trip_copilot_history_{$trip->id}");
        \Illuminate\Support\Facades\Cache::forget("trip_copilot_history_{$trip->id}");

        $message = $request->input('message');
        $uploadedFilesInfo = [];
        $createdDocuments = [];

        // 2. Process and save uploaded files within a database transaction
        if ($request->hasFile('files')) {
            $files = $request->file('files');
            if (!is_array($files)) {
                $files = [$files];
            }
            if (count($files) > 4) {
                $files = array_slice($files, 0, 4);
            }

            DB::transaction(function () use ($files, $trip, &$uploadedFilesInfo, &$createdDocuments) {
                foreach ($files as $file) {
                    if (!$file || !$file->isValid()) {
                        continue;
                    }

                    $originalName = $file->getClientOriginalName();
                    $extension = $file->extension() ?: $file->getClientOriginalExtension() ?: 'bin';
                    $filename = Str::random(40) . '.' . $extension;
                    $path = $file->storeAs('trip-documents', $filename, 'local');

                    if ($path) {
                        $fullDiskPath = Storage::disk('local')->path($path);

                        // Create TripDocument record
                        $doc = TripDocument::create([
                            'trip_id' => $trip->id,
                            'user_id' => Auth::id(),
                            'type' => 'pro_attachment',
                            'item_id' => null,
                            'original_name' => $originalName,
                            'filename' => $filename,
                            'path' => $path,
                            'mime_type' => $file->getMimeType(),
                            'size' => $file->getSize()
                        ]);

                        $docData = [
                            'id' => $doc->id,
                            'original_name' => $originalName,
                            'filename' => $filename,
                            'path' => $fullDiskPath,
                            'url' => route('documents.download', $doc->id),
                            'mime_type' => $file->getMimeType(),
                            'size' => $file->getSize()
                        ];

                        $uploadedFilesInfo[] = $docData;
                        $createdDocuments[] = $docData;
                    }
                }
            });
        }

        // Check if there is anything to process
        if (empty($message) && empty($uploadedFilesInfo)) {
            return response()->json([
                'success' => false,
                'message' => 'Por favor escribe un mensaje o adjunta al menos un archivo.'
            ], 422);
        }

        // 4. Send to TripAiService
        $aiResult = $this->aiService->processConversation($trip, $message, $uploadedFilesInfo);

        // Increment AI queries counter for this trip
        if ($aiResult && !empty($aiResult['success'])) {
            $trip->increment('ai_queries_count');
        }

        // 5. Link document attachments to action data
        if (!empty($aiResult['actions']) && is_array($aiResult['actions'])) {
            foreach ($aiResult['actions'] as &$action) {
                $fileIndex = $action['attach_file_index'] ?? null;
                if ($fileIndex !== null && isset($createdDocuments[$fileIndex])) {
                    $matchedDoc = $createdDocuments[$fileIndex];
                    $action['data']['attachment_url'] = $matchedDoc['url'];
                    $action['data']['attachment_name'] = $matchedDoc['original_name'];
                    $action['data']['document_id'] = $matchedDoc['id'];
                } elseif (count($createdDocuments) === 1) {
                    // If exactly one file was uploaded, attach it by default
                    $matchedDoc = $createdDocuments[0];
                    $action['data']['attachment_url'] = $matchedDoc['url'];
                    $action['data']['attachment_name'] = $matchedDoc['original_name'];
                    $action['data']['document_id'] = $matchedDoc['id'];
                }
            }
        }

        $respText = $aiResult['response_text'] ?? ($aiResult['message'] ?? 'He procesado tu información.');
        $actions = $aiResult['actions'] ?? ($aiResult['suggested_actions'] ?? []);
        $hasMoreItems = !empty($aiResult['has_more_items']) || (count($actions) > 4);
        if (count($actions) > 4) {
            $actions = array_slice($actions, 0, 4);
        }

        $trip->refresh();
        $isLimitReached = $trip->hasReachedAiLimit(Auth::user());

        return response()->json([
            'success' => $aiResult['success'] ?? true,
            'message' => $respText,
            'response_text' => $respText,
            'has_more_items' => $hasMoreItems,
            'items' => $actions,
            'actions' => $actions,
            'suggested_actions' => $actions,
            'suggestions' => $aiResult['suggestions'] ?? [],
            'documents' => $createdDocuments,
            'ai_limit_reached' => $isLimitReached,
            'ai_queries_count' => $trip->ai_queries_count,
        ]);
    }
}
