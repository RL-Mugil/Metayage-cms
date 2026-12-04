<?php

namespace App\Services\DocketTrak;

use App\Http\Controllers\ProjectDocketImportController;
use App\Models\Client;
use App\Models\Project;
use Illuminate\Support\Collection;

/**
 * Finds the portal case for each merged DocketTrak record: by docket number (client code + matter number + office,
 * any service code) and by application number. Application numbers decide between siblings such as an EP number
 * shared by the ES / GB / UP validations, and the DIV token separates a divisional from its parent.
 */
class DocketTrakMatcher
{
    /** @var array<string,?Client> */
    private array $clients = [];

    /**
     * @param array<string,mixed> $record a merged record
     * @return array{status:string,method:string,reason:string,project:?Project,client:?Client,candidates:array<int,int>,parsed:array<string,mixed>,office:string}
     */
    public function match(array $record): array
    {
        $parsed = DocketReference::parse((string) $record['reference']);
        $office = $parsed['office'] ?? '';
        $office = $office !== '' && $office !== null ? $office : DocketReference::officeFromCountry((string) $record['country']);
        $out = ['status' => 'unmatched', 'method' => 'none', 'reason' => '', 'project' => null, 'client' => null, 'candidates' => [], 'parsed' => $parsed, 'office' => (string) $office];

        $client = $this->client((string) $record['client']);
        if (! $client) {
            $out['reason'] = 'Client "'.$record['client'].'" was not found in the portal.';

            return $out;
        }
        $out['client'] = $client;
        $appNo = DocketReference::normalizeApplicationNumber($record['application_number'] ?? '');

        /** @var Collection<int,Project> $docketPool */
        $docketPool = collect();
        if ($parsed['seq'] !== null) {
            $docketPool = Project::with('patentApplication')->where('client_id', $client->id)
                ->where('docket_number', 'like', $client->client_code.$parsed['seq'].'%')
                ->when($office, fn ($q) => $q->where('patent_office_code', $office))->get();
        }
        $isDiv = fn (Project $p) => strtoupper((string) $p->service_code) === 'DIV' || str_ends_with(strtoupper((string) $p->docket_number), 'DIV');
        $hasApp = fn (Project $p) => $appNo !== '' && ($appNo === DocketReference::normalizeApplicationNumber($p->application_number)
            || $appNo === DocketReference::normalizeApplicationNumber($p->patentApplication?->application_number));

        // A divisional record belongs to a divisional case only, and any other record never to one: a missing divisional
        // is reported as unmatched (to be created), never folded into its parent.
        $side = fn (Collection $c) => $parsed['divisional'] ? $c->filter($isDiv) : $c->reject($isDiv);
        $pool = $side($docketPool);
        if ($pool->count() > 1) {
            $byApp = $pool->filter($hasApp);
            if ($byApp->isNotEmpty()) {
                $pool = $byApp;
            }
        }
        if ($pool->count() === 1) {
            $p = $pool->first();
            $out['project'] = $p;
            $out['status'] = 'matched';
            $out['method'] = $hasApp($p) ? 'docket+application' : 'docket';
            $out['candidates'] = [$p->id];

            return $out;
        }
        if ($pool->count() > 1) {
            $out['status'] = 'ambiguous';
            $out['candidates'] = $pool->pluck('id')->all();
            $out['reason'] = 'Several portal cases fit this reference: '.$pool->pluck('docket_number')->implode(', ').'.';

            return $out;
        }
        // No docket fit: the application number alone (same client, same office when known)
        if ($appNo !== '') {
            $byApp = $side(Project::with('patentApplication')->where('client_id', $client->id)->when($office, fn ($q) => $q->where('patent_office_code', $office))->get())->filter($hasApp);
            if ($byApp->count() === 1) {
                $out['project'] = $byApp->first();
                $out['status'] = 'matched';
                $out['method'] = 'application';
                $out['candidates'] = [$byApp->first()->id];

                return $out;
            }
            if ($byApp->count() > 1) {
                $out['status'] = 'ambiguous';
                $out['candidates'] = $byApp->pluck('id')->all();
                $out['reason'] = 'Several portal cases have this application number: '.$byApp->pluck('docket_number')->implode(', ').'.';

                return $out;
            }
        }
        $out['reason'] = 'No portal case for '.$client->client_code.($parsed['seq'] ?? '???').' at '.($office ?: 'an unknown office').($parsed['divisional'] ? ' as a divisional: create it (e.g. '.$client->client_code.($parsed['seq'] ?? '???').$office.'DIV).' : '.');

        return $out;
    }

    private function client(string $name): ?Client
    {
        $key = strtolower(trim($name));
        if (! array_key_exists($key, $this->clients)) {
            $this->clients[$key] = $key === '' ? null : app(ProjectDocketImportController::class)->clientForName($name);
        }

        return $this->clients[$key];
    }
}
