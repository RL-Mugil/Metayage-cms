<?php

namespace App\Http\Controllers;

use App\Support\CaseStatuses;
use App\Support\DocketRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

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
            // Offices and service codes as the admin keeps them in Settings → Codes.
            'offices' => $this->setting('dropdown_country_codes'),
            'services' => $this->setting('dropdown_service_codes'),
        ]);
    }

    /** @return array<int,array<string,mixed>> */
    private function setting(string $key): array
    {
        $json = DB::table('system_settings')->where('key', $key)->value('value');
        $list = $json ? json_decode((string) $json, true) : [];

        return is_array($list) ? array_values(array_filter($list, fn ($i) => is_array($i) && ! empty($i['code']))) : [];
    }
}
