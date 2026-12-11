<?php

return [
    // Automatic provider for the USD to INR rate. "fbil" is the FBIL reference rate (the rate RBI used to publish), read through
    // Frankfurter's provider API; "frankfurter" is the ECB reference rate.
    'provider' => env('FX_PROVIDER', 'fbil'),
    'frankfurter_v2_url' => env('FX_FRANKFURTER_V2_URL', 'https://api.frankfurter.dev/v2'),
    'frankfurter_url' => env('FX_FRANKFURTER_URL', 'https://api.frankfurter.dev/v1'),
];
