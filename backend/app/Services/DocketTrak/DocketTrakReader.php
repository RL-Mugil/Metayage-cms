<?php

namespace App\Services\DocketTrak;

use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Reads DocketTrak exports. Columns are found by header name, so the export layout and the file order do not matter.
 * Two layouts exist: one row per event ("Docketing Event" + "Docketing Event Date") and one row per record with the
 * "Event" / "Event Date" cells holding newline-separated lists paired by position.
 */
class DocketTrakReader
{
    private const HEADERS = [
        'reference' => ['reference number'],
        'country' => ['country'],
        'client' => ['client'],
        'title' => ['description/title', 'title'],
        'application_number' => ['application number', 'patent application number'],
        'patent_number' => ['patent number'],
        'pto_status' => ['pto status'],
        'pto_status_date' => ['pto status date', 'status date'],
        'priority_date' => ['earliest priority filing date'],
        'attorney' => ['attorney of record', 'attorney / agent'],
        'circle' => ['status'],
        'comments' => ['comments'],
    ];

    /** @return array<int,array<string,mixed>> records of one file */
    public function readFile(string $path, string $label = ''): array
    {
        $book = IOFactory::load($path);
        $sheet = null;
        foreach ($book->getAllSheets() as $candidate) {
            $head = $candidate->rangeToArray('A1:'.$candidate->getHighestColumn().'1', null, true, false, false)[0] ?? [];
            if (collect($head)->contains(fn ($h) => strcasecmp(trim((string) $h), 'Reference Number') === 0 || strcasecmp(trim((string) $h), 'Docketing Event') === 0)) {
                $sheet = $candidate;
                break;
            }
        }
        $sheet ??= $book->getSheet(0);
        // raw values: dates stay as Excel serials, which DocketReference::date() understands
        $raw = $sheet->toArray(null, true, false, false);
        if (count($raw) < 2) {
            return [];
        }
        $headers = array_map(fn ($h) => trim((string) ($h ?? '')), array_shift($raw));

        return $this->records($headers, $raw, $label);
    }

    /** @param string[] $headers @param array<int,array<int,mixed>> $rows */
    public function records(array $headers, array $rows, string $label = ''): array
    {
        $col = [];
        foreach ($headers as $i => $h) {
            $col[strtolower($h)] ??= $i;
        }
        $find = function (array $names) use ($col): ?int {
            foreach ($names as $n) {
                if (isset($col[$n])) {
                    return $col[$n];
                }
            }

            return null;
        };
        $idx = [];
        foreach (self::HEADERS as $field => $names) {
            $idx[$field] = $find($names);
        }
        $eventName = $find(['docketing event']);
        $eventDate = $find(['docketing event date']);
        $listName = $find(['event']);
        $listDate = $find(['event date']);
        $nextName = $find(['next event']);
        $nextDate = $find(['next event date']);
        // In the event-per-row layout the first column is the event date and "Status" is the circle.
        if ($eventName !== null && $eventDate === null) {
            $eventDate = 0;
        }

        $out = [];
        foreach ($rows as $row) {
            $get = fn (?int $i) => $i === null ? '' : trim((string) ($row[$i] ?? ''));
            $rec = ['file' => $label];
            foreach ($idx as $field => $i) {
                $rec[$field] = $get($i);
            }
            if ($rec['reference'] === '') {
                continue;
            }
            $rec['title'] = trim((string) preg_replace('/\s+/', ' ', $rec['title']));
            foreach (['pto_status_date', 'priority_date'] as $f) {
                $rec[$f] = DocketReference::date($rec[$f]) ?? '';
            }
            $rec['events'] = [];
            if ($eventName !== null && $get($eventName) !== '') {
                $d = DocketReference::date($row[$eventDate] ?? null);
                if ($d) {
                    $rec['events'][] = ['name' => $this->cleanName($get($eventName)), 'date' => $d];
                }
            }
            if ($listName !== null && $listDate !== null) {
                $names = preg_split('/\R/', (string) ($row[$listName] ?? '')) ?: [];
                $dates = preg_split('/\R/', (string) ($row[$listDate] ?? '')) ?: [];
                $names = array_values(array_filter(array_map('trim', $names), fn ($v) => $v !== ''));
                $dates = array_values(array_filter(array_map('trim', $dates), fn ($v) => $v !== ''));
                foreach ($names as $i => $name) {
                    $d = DocketReference::date($dates[$i] ?? null);
                    if ($d) {
                        $rec['events'][] = ['name' => $this->cleanName($name), 'date' => $d];
                    }
                }
            }
            if ($nextName !== null && $get($nextName) !== '' && ($d = DocketReference::date($row[$nextDate] ?? null))) {
                $rec['events'][] = ['name' => $this->cleanName($get($nextName)), 'date' => $d];
            }
            $out[] = $rec;
        }

        return $out;
    }

    private function cleanName(string $name): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $name));
    }
}
