<?php

namespace App\Services;

use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * Decides how one in-app notification reaches one person, from their saved choices:
 *  - the channel for that kind of notification (in_app, email, both, digest, off), and
 *  - quiet hours (a daily window in their own timezone when nothing buzzes or emails).
 *
 * Pure decision logic: Notifier::push does the writing and sending. Urgent notifications
 * (statutory deadlines) ignore quiet hours, but never ignore "off".
 */
class NotificationDelivery
{
    public const CATEGORIES = [
        'deadlines' => 'Deadlines and renewals',
        'payments' => 'Invoices and payments',
        'approvals' => 'Approvals and decisions',
        'tasks' => 'Tasks and assignments',
        'messages' => 'Discussions and questions',
        'other' => 'Everything else',
    ];

    public const CHANNELS = ['in_app', 'email', 'both', 'digest', 'off'];

    public const DEFAULT_TIMEZONE = 'Asia/Kolkata';

    /** Notifier's category names differ slightly from the settings screen ("system" is "other"). */
    public static function settingsCategory(string $notifierCategory): string
    {
        return $notifierCategory === 'system' ? 'other' : $notifierCategory;
    }

    public static function channelFor(?array $prefs, string $category): string
    {
        $choice = $prefs['channels'][$category] ?? 'in_app';

        return in_array($choice, self::CHANNELS, true) ? $choice : 'in_app';
    }

    /** @return array{enabled: bool, start: string, end: string} */
    public static function quietHours(?array $prefs): array
    {
        $q = $prefs['quiet_hours'] ?? [];

        return [
            'enabled' => (bool) ($q['enabled'] ?? false),
            'start' => self::validTime($q['start'] ?? null) ?? '21:00',
            'end' => self::validTime($q['end'] ?? null) ?? '07:00',
        ];
    }

    public static function validTime(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) ? $value : null;
    }

    /**
     * When quiet hours are active at $now for this person, the moment they end (UTC); otherwise null.
     */
    public static function quietUntil(?array $prefs, ?string $timezone, ?CarbonImmutable $now = null): ?Carbon
    {
        $q = self::quietHours($prefs);
        if (! $q['enabled'] || $q['start'] === $q['end']) {
            return null;
        }
        $tz = self::timezone($timezone);
        $local = ($now ?? CarbonImmutable::now())->setTimezone($tz);

        [$sh, $sm] = array_map('intval', explode(':', $q['start']));
        [$eh, $em] = array_map('intval', explode(':', $q['end']));
        $startToday = $local->setTime($sh, $sm);
        $endToday = $local->setTime($eh, $em);

        if ($startToday < $endToday) {                 // same-day window, e.g. 13:00 - 15:00
            if ($local >= $startToday && $local < $endToday) {
                return Carbon::instance($endToday)->utc();
            }

            return null;
        }
        // Overnight window, e.g. 21:00 - 07:00
        if ($local >= $startToday) {
            return Carbon::instance($endToday->addDay())->utc();
        }
        if ($local < $endToday) {
            return Carbon::instance($endToday)->utc();
        }

        return null;
    }

    /**
     * @param array{notification_prefs?: mixed, timezone?: ?string, email?: ?string, status?: ?string} $user
     * @return array{read: bool, alert: bool, email: bool, defer_until: ?Carbon}
     *   read: file the row as already read; alert: live push + phone push; email: send an email copy;
     *   defer_until: hold the alert and email until then (the row is still written now).
     */
    public static function plan(array $user, string $notifierCategory, bool $urgent = false, ?CarbonImmutable $now = null): array
    {
        $prefs = is_array($user['notification_prefs'] ?? null) ? $user['notification_prefs'] : [];
        $channel = self::channelFor($prefs, self::settingsCategory($notifierCategory));
        $canEmail = ! empty($user['email']) && ($user['status'] ?? 'Active') === 'Active';

        $plan = match ($channel) {
            'off' => ['read' => true, 'alert' => false, 'email' => false],
            'digest' => ['read' => false, 'alert' => false, 'email' => false],
            'email' => ['read' => true, 'alert' => false, 'email' => $canEmail],
            'both' => ['read' => false, 'alert' => true, 'email' => $canEmail],
            default => ['read' => false, 'alert' => true, 'email' => false],
        };
        $plan['defer_until'] = null;

        if (! $urgent && ($plan['alert'] || $plan['email'])) {
            $plan['defer_until'] = self::quietUntil($prefs, $user['timezone'] ?? null, $now);
        }

        return $plan;
    }

    private static function timezone(?string $tz): string
    {
        return $tz && in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : self::DEFAULT_TIMEZONE;
    }
}
