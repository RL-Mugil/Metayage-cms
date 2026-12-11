<?php

return [
    // Automatic provider for the USD to INR rate. "frankfurter" is the ECB reference rate. An official RBI/FBIL feed can be
    // added as another provider in App\Services\Fx\FxRateService without touching the documents.
    'provider' => env('FX_PROVIDER', 'frankfurter'),
    'frankfurter_url' => env('FX_FRANKFURTER_URL', 'https://api.frankfurter.dev/v1'),
];
