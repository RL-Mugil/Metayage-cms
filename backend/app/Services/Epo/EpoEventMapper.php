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

    /** @return array{event:string,reference:string,date:string}|null */
    public static function toEvent(array $publication): ?array
    {
        $event = self::KIND_EVENTS[$publication['kind']] ?? null;

        return $event ? ['event' => $event, 'reference' => 'EP'.$publication['number'].$publication['kind'], 'date' => $publication['date']] : null;
    }
}
