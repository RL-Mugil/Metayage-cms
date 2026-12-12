<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Inventor;
use App\Models\PatentInvoiceIn;
use App\Models\Project;
use App\Services\Fx\FxRateService;
use App\Support\DataAccess;
use App\Support\UsdBilling;
use Illuminate\Http\Request;

/**
 * Everything the invoice / quotation form can fill by itself once a client (and then a case) is chosen: the client's details,
 * their cases and inventors, the case's particulars, the last quote's fees, the person raising it and today's USD rate.
 * The form lets staff change any of it; nothing here is a restriction.
 */
class DocumentPrefillController extends Controller
{
    public function show(Request $request, FxRateService $fx)
    {
        $user = $request->user();
        abort_unless(DataAccess::canActOnFinance($user) || $user->isGalvanizer(), 403, 'Only Accounts, a Director, a System Admin or someone on the Financial access list can raise documents.');
        $v = $request->validate(['client_id' => 'required|integer|exists:clients,id', 'project_id' => 'nullable|integer|exists:projects,id', 'type' => 'nullable|in:invoice,quote']);

        $client = Client::with('accountManager:id,name')->findOrFail($v['client_id']);
        $usd = (bool) $client->isForeign();
        $projects = Project::where('client_id', $client->id)->orderBy('docket_number')->limit(500)
            ->get(['id', 'docket_number', 'project_name', 'invention_number', 'patent_office_code', 'service_code']);

        $case = null;
        $caseInventors = collect();
        if (! empty($v['project_id'])) {
            $project = Project::with('inventors')->findOrFail($v['project_id']);
            abort_unless($project->client_id === $client->id, 422, 'That case belongs to a different client.');
            $caseInventors = $project->inventors;
            $quote = ($v['type'] ?? 'invoice') === 'invoice' ? PatentInvoiceIn::where('docket_number', $project->docket_number)->where('type', 'quote')
                ->whereNotIn('status', ['Cancelled', 'Rejected'])->where('currency', $usd ? '!=' : '=', 'INR')->latest('id')->first() : null;
            $last = PatentInvoiceIn::where('client_id', $client->id)->whereNotNull('client_reference')->where('client_reference', '!=', '')
                ->orderByRaw('CASE WHEN project_id = ? THEN 0 ELSE 1 END', [$project->id])->latest('id')->first();
            $case = [
                'project_id' => $project->id, 'docket_number' => $project->docket_number, 'invention_number' => $project->invention_number,
                'patent_office_code' => $project->patent_office_code, 'service_code' => $project->service_code, 'title' => $project->project_name,
                'first_inventor' => $caseInventors->first()?->full_name ?: $project->invention_title, 'application_number' => $project->application_number,
                'circle' => $project->circle ?: $client->circle, 'client_manager_id' => $project->assigned_manager_id ?: $client->account_manager_id,
                'client_reference' => $last?->client_reference,
                'fees' => $quote ? ['patent_office_fees' => (float) $quote->patent_office_fees, 'service_fees' => (float) $quote->service_fees, 'other_expenses' => (float) $quote->other_expenses,
                    'discount_percentage' => (float) $quote->discount_percentage, 'from' => $quote->invoice_uin] : null,
            ];
        }

        $inventors = $caseInventors->map(fn ($i) => ['id' => $i->id, 'full_name' => $i->full_name])
            ->concat(Inventor::where('client_id', $client->id)->whereNotIn('id', $caseInventors->pluck('id'))->orderBy('full_name')->limit(300)->get(['id', 'full_name'])
                ->map(fn ($i) => ['id' => $i->id, 'full_name' => $i->full_name]))->values();

        $settings = UsdBilling::settings();

        return response()->json([
            'client' => ['id' => $client->id, 'code' => $client->client_code, 'name' => $client->legal_name ?: $client->company_name, 'circle' => $client->circle,
                'payment_terms' => $client->payment_terms, 'account_manager_id' => $client->account_manager_id, 'account_manager_name' => $client->accountManager?->name,
                'state_of_supply' => $client->state, 'country' => $client->country, 'is_usd' => $usd],
            'projects' => $projects, 'case' => $case, 'inventors' => $inventors,
            'entered_by' => ['id' => $user->id, 'name' => $user->name],
            'rate' => $usd ? $fx->at(now()) : null,
            'defaults' => ['forex_charge_pct' => $settings['forex_charge_pct'], 'lut_number' => $settings['lut_number'], 'sac_code' => $settings['sac_code'], 'place_of_supply' => $settings['place_of_supply']],
        ]);
    }
}
