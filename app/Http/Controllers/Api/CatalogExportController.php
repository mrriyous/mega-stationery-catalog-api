<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateCatalogExport;
use App\Models\CatalogExport;
use App\Services\MediaStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CatalogExportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $exports = CatalogExport::query()
            ->where('user_id', $request->user()->id)
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(fn (CatalogExport $export) => $this->payload($export));

        return response()->json(['data' => $exports]);
    }

    public function store(Request $request): JsonResponse
    {
        $export = CatalogExport::create([
            'user_id' => $request->user()->id,
            'status' => 'pending',
        ]);
        GenerateCatalogExport::dispatch($export->id)->afterCommit();

        return response()->json(['data' => $this->payload($export)], 202);
    }

    public function show(Request $request, CatalogExport $catalogExport): JsonResponse
    {
        $this->ensureOwner($request, $catalogExport);

        return response()->json(['data' => $this->payload($catalogExport)]);
    }

    public function download(Request $request, CatalogExport $catalogExport, MediaStorageService $media): Response
    {
        $this->ensureOwner($request, $catalogExport);
        if ($catalogExport->status !== 'completed' || $catalogExport->file_path === null) {
            return response()->json(['message' => 'Export belum selesai.'], 409);
        }

        return $media->response($catalogExport->file_path, 'katalog-mega-stationery-'.$catalogExport->id.'.xlsx', true);
    }

    private function ensureOwner(Request $request, CatalogExport $export): void
    {
        abort_unless($export->user_id === $request->user()->id, 404);
    }

    /** @return array<string, int|string|null> */
    private function payload(CatalogExport $export): array
    {
        $completed = $export->status === 'completed';

        return [
            'id' => $export->id,
            'status' => $export->status,
            'total_items' => $export->total_items,
            'processed_items' => $export->processed_items,
            'progress_percent' => $completed ? 100 : ($export->total_items > 0
                ? min(99, (int) floor($export->processed_items * 100 / $export->total_items)) : 0),
            'download_url' => $completed ? route('catalog-exports.download', $export, false) : null,
            'created_at' => $export->created_at?->toISOString(),
        ];
    }
}
