<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\SyncPayload;
use Illuminate\Http\JsonResponse;

class SyncCatalogController extends Controller
{
    /**
     * The catalog's size alone, for devices that sync products only when asked.
     */
    public function __invoke(): JsonResponse
    {
        return response()->json(['catalog' => SyncPayload::catalog()]);
    }
}
