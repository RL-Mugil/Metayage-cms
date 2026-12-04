<?php

namespace App\Http\Controllers;

use App\Support\CaseStatuses;
use App\Support\DocketRules;
use Illuminate\Http\JsonResponse;

/**
 * The lists every screen needs to stay consistent with what admins configure: case statuses (with which ones end a case)
 * and event types. Screens read this instead of keeping their own copies.
 */
class VocabularyController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'statuses' => CaseStatuses::all(),
            'event_types' => DocketRules::allEventTypes(),
        ]);
    }
}
