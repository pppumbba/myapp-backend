<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MetaType;
use Illuminate\Http\JsonResponse;

class MetaTypeController extends Controller
{
    /** GET /meta-types — active types for the type dropdown. */
    public function index(): JsonResponse
    {
        return response()->json(
            // Sub types (a chart's kind) are picked inside their type, not as types.
            MetaType::where('is_active', true)->whereNull('parent_id')->orderBy('name')->get(['id', 'code', 'name', 'description'])
        );
    }
}
