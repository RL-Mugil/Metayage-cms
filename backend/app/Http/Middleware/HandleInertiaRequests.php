<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'impersonator' => $request->hasSession() && $request->session()->has('impersonator_id') && $user
                    ? ['id' => (int) $request->session()->get('impersonator_id'), 'name' => \App\Models\User::whereKey($request->session()->get('impersonator_id'))->value('name')] : null,
                'user' => $user ? [
                    'id'         => $user->id,
                    'name'       => $user->name,
                    'email'      => $user->email,
                    'role'       => $user->role,
                    'status'     => $user->status,
                    'avatar_url' => $user->avatar_url,
                    // What this login may see (App\Support\DataAccess) — drives the sidebar and pages.
                    'access'     => fn () => \App\Support\DataAccess::forFrontend($user),
                    // Client logins: their designation's access checkboxes (sidebar and pages).
                    'client_access' => fn () => $user->isClientRole() || $user->isInventor() ? \App\Support\ClientAccess::permissions($user) : null,
                    'unread_notifications' => fn () => DB::table('ip_notifications')
                        ->where('user_id', $user->id)
                        ->whereNull('read_at')
                        ->count(),
                ] : null,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error'   => fn () => $request->session()->get('error'),
            ],
            'systemSettings' => fn () => $this->loadSystemSettings(),
            // Plain-language meaning of each service code, so any list can say what a docket / UIN is for.
            'serviceExplainer' => fn () => $user ? \App\Support\ServiceExplainer::forFrontend() : null,
            // Public key only — safe on every page including the guest login screen. The
            // matching secret_key never leaves the server (see AuthController::verifyTurnstile()).
            'turnstileSiteKey' => config('services.turnstile.site_key'),
        ];
    }

    private function loadSystemSettings(): array
    {
        return Cache::remember('system_settings_shared', 300, function () {
            $rows = DB::table('system_settings')->pluck('value', 'key');

            $decode = fn ($key, $default) => isset($rows[$key])
                ? (json_decode($rows[$key], true) ?? $rows[$key])
                : $default;

            return [
                'env_badge'                   => \App\Services\SiteSettings::badge(),
                'feature_link_predecessor'    => ($rows['feature_link_predecessor']    ?? 'true') === 'true',
                'feature_legacy_case'         => ($rows['feature_legacy_case']         ?? 'true') === 'true',
                'feature_existing_client'     => ($rows['feature_existing_client']     ?? 'true') === 'true',
                'feature_lock_code_dropdowns' => ($rows['feature_lock_code_dropdowns'] ?? 'true') === 'true',
                'dropdown_service_codes'      => $decode('dropdown_service_codes',  []),
                'dropdown_country_codes'      => $decode('dropdown_country_codes',  []),
                'renewal_fee_rates'           => $decode('renewal_fee_rates', ['government_fee' => 0, 'professional_fee' => 0, 'currency' => 'INR']),
                'renewal_late_fees'           => $decode('renewal_late_fees', null),
                'project_tabs'                => $decode('project_tabs', []),
                // Display/edit only — PayrollService/GeneratePayrollJob always read
                // PF/ESI toggles directly from the DB (currentPfEnabled()/currentEsiEnabled()),
                // never this cached prop, for the same queue-worker-cache reason as PT.
                'payroll_pf_enabled'          => ($rows['payroll_pf_enabled'] ?? 'false') === 'true',
                'payroll_esi_enabled'         => ($rows['payroll_esi_enabled'] ?? 'false') === 'true',
                'payroll_company_name'        => $rows['payroll_company_name'] ?? '',
                'payroll_company_address'     => $rows['payroll_company_address'] ?? '',
                'payroll_company_logo_url'    => $rows['payroll_company_logo_url'] ?? '',
                'payroll_company_tan'         => $rows['payroll_company_tan'] ?? '',
                'payroll_pay_day'             => isset($rows['payroll_pay_day']) ? (int) $rows['payroll_pay_day'] : 1,
                'payroll_signatory_name'         => $rows['payroll_signatory_name'] ?? '',
                'payroll_signatory_designation'  => $rows['payroll_signatory_designation'] ?? '',
                // Settings → System → Open access switches (App\Support\DataAccess).
                'open_access'                    => \App\Support\DataAccess::openAccess(),
                // Settings → System → Quote-first billing (App\Services\QuoteFirst).
                'quote_first'                    => \App\Services\QuoteFirst::settings(),
                // Settings → System → Open access → Financial access: logins that see all finance.
                'finance_access_user_ids'        => array_values(array_map('intval', (array) $decode('finance_access_user_ids', []))),
                'payroll_signatory_user_id'      => isset($rows['payroll_signatory_user_id']) && $rows['payroll_signatory_user_id'] !== '' ? (int) $rows['payroll_signatory_user_id'] : null,
            ];
        });
    }
}
