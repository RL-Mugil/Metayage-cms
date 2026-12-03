<?php

namespace App\Support;

use App\Http\Controllers\FeatureSwitchController;

/**
 * The super admin's "Stop Zoho sync" switch (Settings, Firm-wide). While it is on, nothing is
 * PULLED from Zoho Books: no scheduled or manual sync, no polling, no deleted-in-Zoho or payment
 * checks, and saved deletion notices wait unprocessed. Writing TO Zoho is untouched, so a quote
 * created in the portal still lands in Zoho Quotes as a draft. CSV imports are not a sync and
 * keep working.
 */
class ZohoSyncSwitch
{
    public const KEY = 'zoho_sync_paused';

    public const MESSAGE = 'Zoho sync is stopped by an administrator (Settings, Firm-wide). Nothing is read from Zoho until it is resumed.';

    public static function paused(): bool
    {
        return FeatureSwitchController::on(self::KEY);
    }
}
