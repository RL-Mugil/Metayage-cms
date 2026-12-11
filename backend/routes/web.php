<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\GoogleCalendarController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FinancialController;
use App\Http\Controllers\HRMSController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectTrackerController;
use App\Http\Controllers\TaskController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Auth routes
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware(['throttle:10,1,post-login', 'throttle:login-email'])->name('login.post');

    // Password reset
    Route::get('/forgot-password', [\App\Http\Controllers\Auth\PasswordResetController::class, 'showLinkRequest'])->name('password.request');
    Route::post('/forgot-password', [\App\Http\Controllers\Auth\PasswordResetController::class, 'sendLink'])->middleware('throttle:5,1,post-forgot-password')->name('password.email');
    Route::get('/reset-password/{token}', [\App\Http\Controllers\Auth\PasswordResetController::class, 'showReset'])->name('password.reset');
    Route::post('/reset-password', [\App\Http\Controllers\Auth\PasswordResetController::class, 'reset'])->middleware('throttle:5,1,post-reset-password')->name('password.update');
});

Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');
Route::post('/impersonate/stop', [\App\Http\Controllers\ImpersonationController::class, 'stop'])->middleware('auth')->name('impersonate.stop');
Route::post('/impersonate/{user}', [\App\Http\Controllers\ImpersonationController::class, 'start'])->whereNumber('user')->middleware('auth')->name('impersonate.start');

// Public verification page for any signed report or payslip (the link printed beside the signature seal). No login;
// it shows only genuine / not valid, the kind of document, the company and the signed time.
Route::get('/verify/{code}', [\App\Http\Controllers\PublicVerifyController::class, 'show'])
    ->where('code', '[A-Za-z0-9]{8,32}')->middleware('throttle:20,1')->name('document.verify');
Route::get('/verify/payslip/{code}', [\App\Http\Controllers\PublicVerifyController::class, 'show'])   // already printed on issued payslips
    ->where('code', '[A-Za-z0-9]{8,32}')->middleware('throttle:20,1')->name('payslip.verify');
Route::get('/verify/report/{code}', [\App\Http\Controllers\PublicVerifyController::class, 'show'])
    ->where('code', '[A-Za-z0-9]{8,32}')->middleware('throttle:20,1');
Route::post('/verify/{code}/file', [\App\Http\Controllers\PublicVerifyController::class, 'file'])
    ->where('code', '[A-Za-z0-9]{8,32}')->middleware('throttle:10,1')->name('document.verify.file');

// Protected app pages
Route::middleware(['auth', 'firm.context'])->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/clients', [ClientController::class, 'inertiaIndex'])->name('clients.index');
    Route::get('/clients/{id}', [ClientController::class, 'inertiaShow'])->name('clients.show');
    Route::get('/projects', [ProjectController::class, 'inertiaIndex'])->name('projects.index');
    Route::get('/projects/{id}', [ProjectController::class, 'inertiaShow'])->name('projects.show');
    Route::get('/renewals', [ProjectController::class, 'inertiaRenewals'])->name('renewals.index');
    Route::get('/tasks', [TaskController::class, 'inertiaIndex'])->name('tasks.index');
    Route::get('/kanban', fn () => Inertia::render('Kanban'))->name('kanban');
    Route::get('/project-tracker', [ProjectTrackerController::class, 'inertiaIndex'])->name('project-tracker');
    Route::get('/calendar', fn () => Inertia::render('Calendar'))->name('calendar');
    Route::get('/financial', [FinancialController::class, 'inertiaIndex'])->name('financial.index');
    Route::get('/pending-payments', fn () => Inertia::render('PendingPayments'))->name('pending-payments');
    Route::get('/payments-received', fn () => Inertia::render('PaymentsReceived'))->name('payments-received');
    Route::get('/tds', fn () => Inertia::render('Tds'))->name('tds');
    Route::get('/costs', fn () => Inertia::render('Costs'))->name('costs');
    Route::get('/profitability', fn () => Inertia::render('Profitability'))->name('profitability');
    Route::get('/documents', fn () => Inertia::render('Documents'))->name('documents');
    Route::get('/ai', fn () => Inertia::render('AI'))->name('ai');
    // Claude connector sign-in (OAuth consent).
    Route::get('/oauth/authorize', [\App\Http\Controllers\OAuthController::class, 'consent'])->name('oauth.authorize');
    Route::post('/oauth/authorize', [\App\Http\Controllers\OAuthController::class, 'decide'])->middleware('throttle:20,1,post-oauth-authorize')->name('oauth.decide');
    Route::get('/analytics', fn () => Inertia::render('Analytics'))->name('analytics');
    Route::get('/reports', fn () => Inertia::render('Reports'))->name('reports');
    Route::get('/team', fn () => Inertia::render('Team'))->name('team');
    Route::get('/portal', fn () => Inertia::render('Portal'))->name('portal');
    Route::get('/discussions', fn () => Inertia::render('Discussions'))->name('discussions');
    Route::get('/approvals', fn () => Inertia::render('Approvals'))->name('approvals');
    Route::get('/feedback', fn () => Inertia::render('Feedback'))->name('feedback');
    Route::get('/reminders', fn () => Inertia::render('Reminders'))->name('reminders');
    Route::get('/notifications', fn () => Inertia::render('Notifications'))->name('notifications');
    Route::get('/bulk', fn () => Inertia::render('Bulk'))->name('bulk');
    Route::get('/compliance', fn () => Inertia::render('Compliance'))->name('compliance');
    Route::get('/integrations', fn () => Inertia::render('Integrations'))->name('integrations');
    Route::get('/settings', fn () => Inertia::render('Settings'))->name('settings');
    // System admins can preview the maintenance page without turning the mode on.
    Route::get('/maintenance-preview', fn () => response()->view('maintenance', ['state' => \App\Services\SiteSettings::maintenance(), 'userName' => auth()->user()->name]))
        ->middleware('can:manage-site')->name('maintenance.preview');
    Route::get('/patent-portfolio', fn () => Inertia::render('PatentPortfolio'))->name('patent-portfolio');
    Route::get('/patent-lifecycle', fn () => Inertia::render('PatentLifecycle'))->name('patent-lifecycle');
    Route::get('/portal-users', fn () => Inertia::render('PortalUsers'))->name('portal-users');
    Route::get('/portal-audit', fn () => Inertia::render('PortalAudit'))->name('portal-audit');
    Route::get('/my-integrations', fn () => Inertia::render('MyIntegrations'))->name('my-integrations');
    Route::get('/staff-users', fn () => Inertia::render('StaffUsers'))->name('staff-users');
    Route::get('/audit-logs', fn () => Inertia::render('AuditLogs'))->name('audit-logs');
    Route::get('/analytics/turnaround', fn () => Inertia::render('Turnaround'))->middleware('can:view-client-intelligence')->name('analytics-turnaround');
    Route::get('/analytics/client-health', fn () => Inertia::render('ClientHealth'))->middleware('can:view-client-intelligence')->name('analytics-client-health');
    Route::get('/analytics/collections-forecast', fn () => Inertia::render('CollectionsForecast'))->name('analytics-collections-forecast');
    Route::get('/analytics/capacity', fn () => Inertia::render('Capacity'))->middleware('can:view-client-intelligence')->name('analytics-capacity');
    Route::get('/rules-workflows', fn () => Inertia::render('RulesWorkflows'))->middleware('can:view-rules')->name('rules-workflows');
    Route::get('/skills', fn () => Inertia::render('Skills'))->middleware('can:use-skills')->name('skills');
    Route::get('/client-tips', fn () => Inertia::render('ClientTips'))->middleware('can:view-client-tips')->name('client-tips');
    Route::get('/error-log', fn () => Inertia::render('ErrorLog'))->middleware('can:manage-site')->name('error-log');
    Route::get('/beta-readiness', fn () => Inertia::render('BetaReadiness'))->middleware('can:manage-site')->name('beta-readiness');
    Route::get('/recycle-bin', fn () => Inertia::render('RecycleBin'))->name('recycle-bin');

    // Google Calendar OAuth
    Route::get('/integrations/google/connect', [GoogleCalendarController::class, 'connect'])->name('gcal.connect');
    Route::get('/integrations/google/disconnect', [GoogleCalendarController::class, 'disconnect'])->name('gcal.disconnect');

    // HRMS sub-routes
    Route::get('/hrms', [HRMSController::class, 'inertiaIndex'])->name('hrms.index');
    Route::get('/hrms/employees', [HRMSController::class, 'inertiaEmployees'])->name('hrms.employees');
    Route::get('/hrms/attendance', [HRMSController::class, 'inertiaAttendance'])->name('hrms.attendance');
    Route::get('/hrms/leave', fn () => Inertia::render('HRMS/Leave'))->name('hrms.leave');
    Route::get('/hrms/payroll', fn () => Inertia::render('HRMS/Payroll'))->name('hrms.payroll');
    Route::get('/hrms/performance', fn () => Inertia::render('HRMS/Performance'))->name('hrms.performance');
    Route::get('/hrms/recruitment', fn () => Inertia::render('HRMS/Recruitment'))->name('hrms.recruitment');
    Route::get('/hrms/offboarding', fn () => Inertia::render('HRMS/Offboarding'))->name('hrms.offboarding');

    // Payroll Portal — Zoho-style shell, opened from the sidebar in a new tab.
    // Reads/writes the same payroll data as the main app (see PayrollPortalController).
    Route::get('/payroll-portal', fn () => Inertia::render('PayrollPortal/Dashboard'))->name('payroll-portal.dashboard');
    Route::get('/payroll-portal/employees', fn () => Inertia::render('PayrollPortal/Employees'))->name('payroll-portal.employees');
    Route::get('/payroll-portal/employees/{id}', fn ($id) => Inertia::render('PayrollPortal/EmployeeDetail', ['employeeId' => (int) $id]))->name('payroll-portal.employees.show');
    Route::get('/payroll-portal/contractors', fn () => Inertia::render('PayrollPortal/Contractors'))->name('payroll-portal.contractors');
    Route::get('/payroll-portal/pay-runs', fn () => Inertia::render('PayrollPortal/PayRuns'))->name('payroll-portal.pay-runs');
    Route::get('/payroll-portal/approvals/reimbursements', fn () => Inertia::render('PayrollPortal/ApprovalsReimbursements'))->name('payroll-portal.approvals.reimbursements');
    Route::get('/payroll-portal/approvals/proof-of-investments', fn () => Inertia::render('PayrollPortal/ApprovalsProofOfInvestments'))->name('payroll-portal.approvals.proof-of-investments');
    Route::get('/payroll-portal/salary-management', fn () => Inertia::render('PayrollPortal/SalaryManagement'))->name('payroll-portal.salary-management');
    Route::get('/payroll-portal/approvals/salary-revisions', fn () => Inertia::render('PayrollPortal/ApprovalsSalaryRevisions'))->name('payroll-portal.approvals.salary-revisions');
    Route::get('/payroll-portal/taxes/tds-liabilities', fn () => Inertia::render('PayrollPortal/TaxesTdsLiabilities'))->name('payroll-portal.taxes.tds-liabilities');
    Route::get('/payroll-portal/taxes/challans', fn () => Inertia::render('PayrollPortal/TaxesChallans'))->name('payroll-portal.taxes.challans');
    Route::get('/payroll-portal/taxes/form-24q', fn () => Inertia::render('PayrollPortal/TaxesForm24Q'))->name('payroll-portal.taxes.form-24q');
    Route::get('/payroll-portal/form-16', fn () => Inertia::render('PayrollPortal/Form16'))->name('payroll-portal.form-16');
    Route::get('/payroll-portal/loans', fn () => Inertia::render('PayrollPortal/Loans'))->name('payroll-portal.loans');
});

// Google Calendar OAuth callback — auth middleware included, session already present
Route::get('/integrations/google/callback', [GoogleCalendarController::class, 'callback'])
    ->middleware(['auth', 'firm.context'])
    ->name('gcal.callback');

// DigiLocker consent callback — same pattern as the Google Calendar callback above
Route::get('/digilocker/callback', [\App\Http\Controllers\DigiLockerConsentController::class, 'callback'])
    ->middleware(['auth', 'firm.context'])
    ->name('digilocker.callback');

// Horizon dashboard (admin only)
Route::middleware(['auth', 'firm.context'])->group(function () {
    Route::get('/horizon', function () {
        return redirect('/horizon/dashboard');
    });
});
