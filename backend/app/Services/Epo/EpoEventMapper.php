<?php

namespace App\Services\Epo;

/** Turns EP publication kind codes into portal docket events. Only listed codes produce anything; the rest are ignored. */
class EpoEventMapper
{
    /** EP kind code => docket event type. A1/A2/A3 = application publication; B1/B2 = mention of grant. */
    public const KIND_EVENTS = ['A1' => 'published', 'A2' => 'published', 'A3' => 'published', 'B1' => 'granted', 'B2' => 'granted'];

    /** @return array<int, array{kind:string,number:string,date:string}> */
    public static function parsePublications(string $xml): array
    {
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml);
        libxml_use_internal_errors($prev);
        if ($doc === false) {
            return [];
        }
        $out = [];
        foreach ($doc->xpath('//*[local-name()="exchange-document"]') ?: [] as $d) {
            $kind = (string) ($d['kind'] ?? '');
            $country = (string) ($d['country'] ?? '');
            $number = (string) ($d['doc-number'] ?? '');
            $date = '';
            foreach ($d->xpath('.//*[local-name()="publication-reference"]/*[local-name()="document-id"][@document-id-type="epodoc"]/*[local-name()="date"]') ?: [] as $n) {
                $date = (string) $n;
            }
            if ($date === '') {
                foreach ($d->xpath('.//*[local-name()="publication-reference"]/*[local-name()="document-id"]/*[local-name()="date"]') ?: [] as $n) {
                    $date = (string) $n;
                    break;
                }
            }
            if ($country === 'EP' && $kind !== '' && $number !== '' && preg_match('/^\d{8}$/', $date)) {
                $out[] = ['kind' => $kind, 'number' => $number, 'date' => substr($date, 0, 4).'-'.substr($date, 4, 2).'-'.substr($date, 6, 2)];
            }
        }

        return $out;
    }

    /** Current status and dossier events from the EPO Register. @return array{status:string,code:string,changed:?string,events:array<int,array{code:string,text:string,date:?string}>}|null */
    public static function parseRegister(string $xml): ?array
    {
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml);
        libxml_use_internal_errors($prev);
        if ($doc === false) {
            return null;
        }
        $st = ($doc->xpath('//*[local-name()="ep-patent-status"]') ?: [])[0] ?? null;
        if ($st === null) {
            return null;
        }
        $changed = (string) ($st['change-date'] ?? '');
        $events = [];
        foreach ($doc->xpath('//*[local-name()="dossier-event"]') ?: [] as $e) {
            $date = (string) (($e->xpath('.//*[local-name()="date"]') ?: [''])[0] ?? '');
            $events[] = [
                'code' => (string) (($e->xpath('./*[local-name()="event-code"]') ?: [''])[0] ?? ''),
                'text' => (string) (($e->xpath('./*[local-name()="event-text"]') ?: [''])[0] ?? ''),
                'date' => preg_match('/^\d{8}$/', $date) ? substr($date, 0, 4).'-'.substr($date, 4, 2).'-'.substr($date, 6, 2) : null,
            ];
        }

        return ['status' => trim((string) $st), 'code' => (string) ($st['status-code'] ?? ''),
            'changed' => preg_match('/^\d{8}$/', $changed) ? substr($changed, 0, 4).'-'.substr($changed, 4, 2).'-'.substr($changed, 6, 2) : null, 'events' => $events];
    }

    /** Statuses that end the application: refused, or withdrawn / deemed withdrawn. Anything else is not acted on. */
    public static function endedStatus(string $status): ?string
    {
        $s = strtolower($status);
        if (str_contains($s, 'refused')) {
            return 'refused';
        }

        return str_contains($s, 'withdrawn') ? 'withdrawn' : null;
    }

    /** Statuses meaning the patent is granted, so EP renewal fees to the EPO have stopped (Art. 86(2) EPC). */
    public static function isGrantedStatus(string $status): bool
    {
        $s = strtolower($status);

        return str_contains($s, 'granted') || str_contains($s, 'opposition');
    }

    /** Dates on which the EPO recorded a renewal fee as paid. @return string[] */
    public static function renewalPaidDates(array $events): array
    {
        $out = [];
        foreach ($events as $e) {
            if ($e['date'] && (($e['code'] ?? '') === 'EPIDOSNRFE2' || stripos($e['text'] ?? '', 'Renewal fee paid') !== false)) {
                $out[$e['date']] = $e['date'];
            }
        }
        sort($out);

        return array_values($out);
    }

    /** @return array{event:string,reference:string,date:string}|null */
    public static function toEvent(array $publication): ?array
    {
        $event = self::KIND_EVENTS[$publication['kind']] ?? null;

        return $event ? ['event' => $event, 'reference' => 'EP'.$publication['number'].$publication['kind'], 'date' => $publication['date']] : null;
    }
}
