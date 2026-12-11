<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\InventionFamilyController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\HRMSController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\LeaveController;
use App\Http\Controllers\FinancialController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\AIController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProjectTrackerController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\PatentPortfolioController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\GoogleCalendarController;
use App\Http\Controllers\MobileDeviceController;
use App\Http\Controllers\MobileAuthController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\PatentInvoiceController;

// Login happens through the web route (session-based, see routes/web.php).
// The old public POST /api/login pointed at the same session login and
// always 500'd outside a browser — removed.

// Public webhook receiver — no auth, for external integrations
Route::post('/webhooks/zoho/deletions', [\App\Http\Controllers\ZohoDeletionWebhookController::class, 'receive'])->middleware('throttle:120,1');
// Liveness/readiness probe for the uptime monitor (reports ok/fail only).
Route::get('/health', \App\Http\Controllers\HealthController::class)->middleware('throttle:120,1');
// Browser errors from pages with no logged-in user (e.g. the login page). Tight limits; see ClientErrorController::storePublic.
Route::post('/client-errors/public', [\App\Http\Controllers\ClientErrorController::class, 'storePublic'])->middleware('throttle:5,1,post-client-errors-public');
// Public marketing-site enquiry form (CORS-limited to myipstrategy.com, see config/cors.php).
Route::post('/public/contact', [\App\Http\Controllers\PublicContactController::class, 'store'])->middleware(['throttle:public-contact', 'throttle:5,1,post-public-contact']);
Route::prefix('public/cpi')->group(function () {
    Route::get('/days', [\App\Http\Controllers\CpiBookingController::class, 'days'])->middleware('throttle:60,1,get-days');
    Route::get('/slots', [\App\Http\Controllers\CpiBookingController::class, 'slots'])->middleware('throttle:60,1,get-slots');
    Route::post('/book', [\App\Http\Controllers\CpiBookingController::class, 'book'])->middleware(['throttle:public-contact', 'throttle:5,1,post-book']);
    Route::get('/range', [\App\Http\Controllers\CpiBookingController::class, 'range'])->middleware('throttle:60,1,get-range');
    Route::get('/manage/{id}/{token}', [\App\Http\Controllers\CpiBookingController::class, 'manage'])->whereNumber('id')->middleware('throttle:30,1,get-manage-id-token');
    Route::post('/manage/{id}/{token}/reschedule', [\App\Http\Controllers\CpiBookingController::class, 'rescheduleByVisitor'])->whereNumber('id')->middleware('throttle:10,1,post-manage-id-token-reschedule');
    Route::post('/manage/{id}/{token}/cancel', [\App\Http\Controllers\CpiBookingController::class, 'cancelByVisitor'])->whereNumber('id')->middleware('throttle:10,1,post-manage-id-token-cancel');
    Route::get('/cancel/{id}/{token}', [\App\Http\Controllers\CpiBookingController::class, 'cancelPage'])->whereNumber('id')->middleware('throttle:30,1,get-cancel-id-token');
    Route::post('/cancel/{id}/{token}', [\App\Http\Controllers\CpiBookingController::class, 'cancel'])->whereNumber('id')->middleware('throttle:10,1,post-cancel-id-token');
});
Route::post('/cpi-admin/login', [\App\Http\Controllers\CpiAdminController::class, 'login'])->middleware('throttle:5,1,post-cpi-admin-login');
Route::middleware(['auth:sanctum', \Laravel\Sanctum\Http\Middleware\CheckAbilities::class.':cpi-admin', 'throttle:60,1'])->prefix('cpi-admin')->group(function () {
    Route::post('/logout', [\App\Http\Controllers\CpiAdminController::class, 'logout']);
    Route::get('/overview', [\App\Http\Controllers\CpiAdminController::class, 'overview']);
    Route::get('/enquiries', [\App\Http\Controllers\CpiAdminController::class, 'index']);
    Route::patch('/enquiries/{id}', [\App\Http\Controllers\CpiAdminController::class, 'update'])->whereNumber('id');
    Route::get('/enquiries/export', [\App\Http\Controllers\CpiAdminController::class, 'export']);
    Route::get('/patent-domains', [\App\Http\Controllers\CpiPatentController::class, 'domains']);
    Route::get('/patents', [\App\Http\Controllers\CpiPatentController::class, 'index']);
    Route::post('/patents', [\App\Http\Controllers\CpiPatentController::class, 'store']);
    Route::get('/patents/{id}', [\App\Http\Controllers\CpiPatentController::class, 'show'])->whereNumber('id');
    Route::put('/patents/{id}', [\App\Http\Controllers\CpiPatentController::class, 'update'])->whereNumber('id');
    Route::post('/patents/{id}/publish', [\App\Http\Controllers\CpiPatentController::class, 'publish'])->whereNumber('id');
    Route::post('/patents/{id}/unpublish', [\App\Http\Controllers\CpiPatentController::class, 'unpublish'])->whereNumber('id');
    Route::delete('/patents/{id}', [\App\Http\Controllers\CpiPatentController::class, 'destroy'])->whereNumber('id');
    Route::get('/faqs-pages',[\App\Http\Controllers\CpiFaqController::class, 'pages']);
    Route::get('/faqs', [\App\Http\Controllers\CpiFaqController::class, 'index']);
    Route::post('/faqs', [\App\Http\Controllers\CpiFaqController::class, 'store']);
    Route::put('/faqs-order', [\App\Http\Controllers\CpiFaqController::class, 'reorder']);
    Route::put('/faqs/{id}', [\App\Http\Controllers\CpiFaqController::class, 'update'])->whereNumber('id');
    Route::delete('/faqs/{id}', [\App\Http\Controllers\CpiFaqController::class, 'destroy'])->whereNumber('id');
    Route::post('/images',[\App\Http\Controllers\CpiArticleController::class, 'uploadImage'])->middleware('throttle:30,1,post-images');
    Route::get('/articles', [\App\Http\Controllers\CpiArticleController::class, 'index']);
    Route::post('/articles', [\App\Http\Controllers\CpiArticleController::class, 'store']);
    Route::get('/articles/{id}', [\App\Http\Controllers\CpiArticleController::class, 'show'])->whereNumber('id');
    Route::put('/articles/{id}', [\App\Http\Controllers\CpiArticleController::class, 'update'])->whereNumber('id');
    Route::post('/articles/{id}/publish', [\App\Http\Controllers\CpiArticleController::class, 'publish'])->whereNumber('id');
    Route::post('/articles/{id}/unpublish', [\App\Http\Controllers\CpiArticleController::class, 'unpublish'])->whereNumber('id');
    Route::delete('/articles/{id}', [\App\Http\Controllers\CpiArticleController::class, 'destroy'])->whereNumber('id');
    Route::get('/bookings', [\App\Http\Controllers\CpiBookingController::class, 'adminIndex']);
    Route::post('/bookings/{id}/cancel', [\App\Http\Controllers\CpiBookingController::class, 'adminCancel'])->whereNumber('id');
    Route::get('/booking-options', [\App\Http\Controllers\CpiBookingController::class, 'adminOptions']);
    Route::post('/bookings/{id}/reschedule', [\App\Http\Controllers\CpiBookingController::class, 'adminReschedule'])->whereNumber('id');
    Route::put('/bookings/{id}/staff', [\App\Http\Controllers\CpiBookingController::class, 'adminAssignStaff'])->whereNumber('id');
    Route::put('/availability', [\App\Http\Controllers\CpiBookingController::class, 'saveAvailability']);
});
Route::get('/public/pages/{slug}', [\App\Http\Controllers\SiteAdminController::class, 'publicPage'])->middleware('throttle:60,1,get-public-pages-slug');
Route::post('/webhooks/razorpay', [\App\Http\Controllers\RazorpayPaymentController::class, 'webhook'])->middleware('throttle:120,1');
Route::post('/webhooks/{slug}', [\App\Http\Controllers\WebhookController::class, 'receive'])->middleware('throttle:120,1');

// Authenticated routes protected by Sanctum
Route::prefix('mobile')->middleware('throttle:20,1')->group(function () {
    Route::post('/auth/login', [MobileAuthController::class, 'login']);
    Route::post('/auth/logout', [MobileAuthController::class, 'logout'])->middleware('auth:sanctum');

    Route::middleware(['auth:sanctum', 'firm.context'])->group(function () {
        Route::get('/me', [MobileAuthController::class, 'me']);
        Route::post('/push-tokens', [MobileDeviceController::class, 'register']);
        Route::delete('/push-tokens', [MobileDeviceController::class, 'unregister']);
    });
});

Route::post('/logout', [AuthController::class, 'logout'])
    ->middleware(['auth:sanctum', 'throttle:120,1']);

// (The public check of a payslip or report by code is the web page /verify/{code}; the detailed JSON below is staff only.)

Route::middleware(['auth:sanctum', 'firm.context', 'throttle:120,1'])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/session/ping', fn () => response()->noContent());
    Route::post('/client-errors', [\App\Http\Controllers\ClientErrorController::class, 'store'])->middleware('throttle:20,1,post-client-errors');
    Route::get('/users', [AuthController::class, 'users']);
    Route::put('/users/{id}/reset-password', [\App\Http\Controllers\SettingsController::class, 'resetUserPassword']);

    // Staff user administration (system admin only)
    Route::get('/staff-users', [\App\Http\Controllers\StaffUserController::class, 'index']);
    Route::post('/staff-users', [\App\Http\Controllers\StaffUserController::class, 'store']);
    Route::put('/staff-users/{id}', [\App\Http\Controllers\StaffUserController::class, 'update']);
    Route::delete('/staff-users/{id}', [\App\Http\Controllers\StaffUserController::class, 'destroy']);

    // Global search
    Route::get('/search', [SearchController::class, 'search'])->middleware('throttle:30,1,get-search');

    // Dashboard
    Route::get('/dashboard/metrics', [DashboardController::class, 'metrics'])->middleware('read.cache:60');
    // Dashboard drill-downs and Financial tab (portal register).
    Route::get('/dashboard/deadlines', [\App\Http\Controllers\DashboardInsightsController::class, 'deadlines'])->middleware('read.cache:60');
    Route::get('/dashboard/drill/quoted', [\App\Http\Controllers\DashboardInsightsController::class, 'quoted'])->middleware('read.cache:60');
    Route::get('/dashboard/drill/collected', [\App\Http\Controllers\DashboardInsightsController::class, 'collected'])->middleware('read.cache:60');
    Route::get('/dashboard/finance', [\App\Http\Controllers\DashboardInsightsController::class, 'finance'])->middleware('read.cache:60');
    Route::get('/dashboard/trends', [\App\Http\Controllers\DashboardInsightsController::class, 'trends'])->middleware('read.cache:60');
    Route::get('/settings/switches', [\App\Http\Controllers\FeatureSwitchController::class, 'index']);
    // Client hub: approvals, quotes, renewal decisions, invoices to pay, questions, scorecard PDF.
    Route::get('/client-hub', [\App\Http\Controllers\ClientHubController::class, 'index']);
    Route::get('/my-billing', [\App\Http\Controllers\ClientBillingController::class, 'summary']);
    Route::post('/client-hub/renewals/{scheduleId}/decision', [\App\Http\Controllers\ClientHubController::class, 'decide']);
    Route::post('/client-hub/comment', [\App\Http\Controllers\ClientHubController::class, 'comment']);
    Route::get('/client-hub/scorecard', [\App\Http\Controllers\ClientHubController::class, 'scorecard'])->middleware('throttle:20,1,get-client-hub-scorecard');
    Route::get('/settings/notification-channels', [\App\Http\Controllers\NotificationChannelController::class, 'index']);
    Route::put('/settings/notification-channels', [\App\Http\Controllers\NotificationChannelController::class, 'update']);
    // Dashboard → Team, saved views.
    Route::get('/dashboard/team', [\App\Http\Controllers\TeamInsightsController::class, 'index'])->middleware('read.cache:60');
    Route::get('/dashboard/team/{userId}/cases', [\App\Http\Controllers\TeamInsightsController::class, 'cases'])->middleware('read.cache:60');
    Route::get('/beta-readiness', [\App\Http\Controllers\BetaReadinessController::class, 'index']);
    Route::get('/beta-readiness/storage-preview', [\App\Http\Controllers\BetaReadinessController::class, 'storagePreview']);
    Route::put('/beta-readiness/checklist', [\App\Http\Controllers\BetaReadinessController::class, 'updateChecklist']);
    Route::get('/server-workspace', [\App\Http\Controllers\ServerWorkspaceController::class, 'index']);
    Route::get('/server-workspace/activity', [\App\Http\Controllers\ServerWorkspaceController::class, 'activity']);
    Route::get('/server-workspace/file', [\App\Http\Controllers\ServerWorkspaceController::class, 'file']);
    Route::post('/server-workspace/upload', [\App\Http\Controllers\ServerWorkspaceController::class, 'upload']);
    Route::post('/server-workspace/folder', [\App\Http\Controllers\ServerWorkspaceController::class, 'folder']);
    Route::post('/server-workspace/rename', [\App\Http\Controllers\ServerWorkspaceController::class, 'rename']);
    Route::post('/server-workspace/move', [\App\Http\Controllers\ServerWorkspaceController::class, 'move']);
    Route::post('/server-workspace/trash', [\App\Http\Controllers\ServerWorkspaceController::class, 'trash']);
    Route::post('/server-workspace/restore', [\App\Http\Controllers\ServerWorkspaceController::class, 'restore']);
    Route::get('/saved-views', [\App\Http\Controllers\SavedViewController::class, 'index']);
    Route::post('/saved-views', [\App\Http\Controllers\SavedViewController::class, 'store']);
    Route::delete('/saved-views/{id}', [\App\Http\Controllers\SavedViewController::class, 'destroy']);
    Route::get('/settings/payment-details', [\App\Http\Controllers\ClientHubController::class, 'getPaymentDetails']);
    Route::put('/settings/payment-details', [\App\Http\Controllers\ClientHubController::class, 'updatePaymentDetails']);
    Route::post('/settings/payment-details/qr', [\App\Http\Controllers\ClientHubController::class, 'uploadPaymentQr']);
    Route::get('/payments/razorpay/config', [\App\Http\Controllers\RazorpayPaymentController::class, 'config']);
    Route::post('/payments/razorpay/orders/{id}', [\App\Http\Controllers\RazorpayPaymentController::class, 'createOrder'])->whereNumber('id');
    Route::post('/payments/razorpay/verify', [\App\Http\Controllers\RazorpayPaymentController::class, 'verify']);
    Route::post('/payments/razorpay/{paymentId}/revoke-test', [\App\Http\Controllers\RazorpayPaymentController::class, 'revokeTestPayment'])->where('paymentId', '[A-Za-z0-9_]+');
    Route::put('/settings/switches', [\App\Http\Controllers\FeatureSwitchController::class, 'update']);

    // CRM / Clients
    Route::get('/clients/stats', [ClientController::class, 'stats']);
    Route::post('/clients/import', [ClientController::class, 'import'])->middleware('throttle:1000,1,post-clients-import');
    Route::get('/clients', [ClientController::class, 'index']);
    Route::post('/clients', [ClientController::class, 'store']);
    Route::get('/clients/{id}', [ClientController::class, 'show']);
    Route::put('/clients/{id}', [ClientController::class, 'update']);
    Route::delete('/clients/{id}', [ClientController::class, 'destroy']);
    Route::get('/clients/{id}/detail', [ClientController::class, 'detail']);
    Route::get('/clients/{id}/statement', [ClientController::class, 'statement'])->middleware('throttle:20,1,get-clients-id-statement');
    Route::post('/clients/{id}/contacts', [ClientController::class, 'addContact']);

    // Cases / Projects
    Route::get('/projects/stats', [ProjectController::class, 'stats']);
    Route::get('/projects/lifecycle-stats', [ProjectController::class, 'lifecycleStats']);
    Route::get('/projects/lifecycle-service-stats', [ProjectController::class, 'lifecycleServiceStats']);
    Route::get('/projects/import-template', [\App\Http\Controllers\ProjectImportController::class, 'template']);
    Route::post('/projects/import/sheets', [\App\Http\Controllers\ProjectImportController::class, 'inspectSheets'])->middleware('throttle:60,1,post-projects-import-sheets');
    Route::post('/projects/import', [\App\Http\Controllers\ProjectImportController::class, 'import'])->middleware('throttle:60,1,post-projects-import');
    // Docket chains (a matter's service steps linked as predecessor -> successor). These three were called by the
    // Projects page but never registered (a 404). Declared before /projects/{id} so the literal path wins.
    Route::get('/projects/detect-chains', [ProjectController::class, 'detectChains']);
    Route::post('/projects/bulk-link-chains', [ProjectController::class, 'bulkLinkChains']);
    Route::post('/projects/{id}/link-predecessor', [ProjectController::class, 'linkPredecessor'])->whereNumber('id');
    Route::get('/projects', [ProjectController::class, 'index']);
    Route::post('/projects', [ProjectController::class, 'store']);
    Route::get('/projects/{id}', [ProjectController::class, 'show']);
    Route::get('/projects/{id}/workspace', [ProjectController::class, 'workspace']);
    Route::get('/invention-families/{family}', [InventionFamilyController::class, 'show']);
    Route::post('/invention-families/{family}/engagements', [InventionFamilyController::class, 'storeBranch']);
    Route::put('/projects/{id}', [ProjectController::class, 'update']);
    Route::get('/projects/{id}/service-change-preview', [ProjectController::class, 'serviceChangePreview']);
    Route::delete('/projects/{id}', [ProjectController::class, 'destroy']);
    Route::post('/projects/{id}/stage', [ProjectController::class, 'updateStage']);
    // Work-stage log (case Lifecycle tab): record / back-log stage dates.
    Route::get('/projects/{id}/stage-events', [\App\Http\Controllers\ProjectStageEventController::class, 'index']);
    Route::post('/projects/{id}/stage-events', [\App\Http\Controllers\ProjectStageEventController::class, 'store']);
    Route::put('/projects/{id}/stage-events/bulk', [\App\Http\Controllers\ProjectStageEventController::class, 'bulk']);
    Route::delete('/stage-events/{id}', [\App\Http\Controllers\ProjectStageEventController::class, 'destroy']);
    Route::get('/projects/{id}/detail', [ProjectController::class, 'detail']);
    Route::get('/projects/{id}/insights', [\App\Http\Controllers\CaseInsightsController::class, 'show']);
    // Was never actually registered despite the frontend "Elevate" button/modal calling it —
    // a pre-existing 404. Fixed here since the new renewal-paid flow relies on the same
    // InventionFamilyService::createBranch() this wraps.
    Route::post('/projects/{id}/elevate', [ProjectController::class, 'elevate']);
    Route::post('/projects/{id}/require-document', [ProjectController::class, 'requireDocument']);
    Route::get('/projects/{id}/trademark', [\App\Http\Controllers\TrademarkMarkController::class, 'show']);
    Route::put('/projects/{id}/trademark', [\App\Http\Controllers\TrademarkMarkController::class, 'update']);
    Route::post('/projects/{id}/trademark/mark-image', [\App\Http\Controllers\TrademarkMarkController::class, 'storeImage'])->middleware('throttle:30,1,post-projects-id-trademark-mark-image');
    Route::get('/projects/docket-import/sample', [\App\Http\Controllers\ProjectDocketImportController::class, 'sample']);
    Route::post('/projects/docket-import/preview', [\App\Http\Controllers\ProjectDocketImportController::class, 'preview'])->middleware('throttle:60,1,post-projects-docket-import-preview');
    Route::post('/projects/docket-import/import', [\App\Http\Controllers\ProjectDocketImportController::class, 'import'])->middleware('throttle:30,1,post-projects-docket-import-import');
    Route::post('/projects/docket-import/reconcile/preview', [\App\Http\Controllers\DocketTrakReconcileController::class, 'preview'])->middleware('throttle:20,1,post-projects-docket-reconcile-preview');
    Route::post('/projects/docket-import/reconcile/apply', [\App\Http\Controllers\DocketTrakReconcileController::class, 'apply'])->middleware('throttle:20,1,post-projects-docket-reconcile-apply');


    // Docketing engine — events, statutory deadlines, renewals
    Route::get('/docket/upcoming', [\App\Http\Controllers\DocketController::class, 'upcoming']);
    Route::get('/docket/worklist', \App\Http\Controllers\DocketWorklistController::class);
    Route::get('/projects/{id}/docket', [\App\Http\Controllers\DocketController::class, 'show']);
    Route::post('/projects/{id}/docket/events', [\App\Http\Controllers\DocketController::class, 'storeEvent']);
    Route::post('/projects/{id}/docket/renewal-paid', [\App\Http\Controllers\DocketController::class, 'storeRenewalPaid']);
    Route::put('/docket/events/{id}', [\App\Http\Controllers\DocketController::class, 'updateEvent']);
    Route::delete('/docket/events/{id}', [\App\Http\Controllers\DocketController::class, 'destroyEvent']);
    Route::post('/projects/{id}/docket/deadlines', [\App\Http\Controllers\DocketController::class, 'storeDeadline']);
    Route::patch('/docket/deadlines/{id}', [\App\Http\Controllers\DocketController::class, 'updateDeadline']);
    Route::delete('/docket/deadlines/{id}', [\App\Http\Controllers\DocketController::class, 'destroyDeadline']);
    Route::get('/docket/rules', [\App\Http\Controllers\DocketController::class, 'rules']);
    Route::patch('/docket/rules/{id}', [\App\Http\Controllers\DocketController::class, 'approveRule']);
    Route::post('/docket/rules/{id}/copy', [\App\Http\Controllers\DocketController::class, 'copyRule']);
    Route::post('/docket/rules/{id}/simulate', [\App\Http\Controllers\DocketController::class, 'simulateRule']);
    // Rules & Workflows editor (super_admin, partner)
    Route::get('/rules-editor/rules/meta', [\App\Http\Controllers\DeadlineRuleController::class, 'meta']);
    Route::get('/rules-editor/rules/builtin', [\App\Http\Controllers\DeadlineRuleController::class, 'builtin']);
    Route::get('/rules-editor/rules', [\App\Http\Controllers\DeadlineRuleController::class, 'index']);
    Route::post('/rules-editor/rules', [\App\Http\Controllers\DeadlineRuleController::class, 'store']);
    Route::put('/rules-editor/rules/{id}', [\App\Http\Controllers\DeadlineRuleController::class, 'update']);
    Route::delete('/rules-editor/rules/{id}', [\App\Http\Controllers\DeadlineRuleController::class, 'destroy']);
    Route::get('/rules-editor/holidays', [\App\Http\Controllers\DeadlineRuleController::class, 'holidays']);
    Route::post('/rules-editor/holidays', [\App\Http\Controllers\DeadlineRuleController::class, 'storeHoliday']);
    Route::delete('/rules-editor/holidays/{id}', [\App\Http\Controllers\DeadlineRuleController::class, 'destroyHoliday']);
    Route::get('/rules-editor/templates/meta', [\App\Http\Controllers\LifecycleTemplateController::class, 'meta']);
    Route::get('/rules-editor/templates', [\App\Http\Controllers\LifecycleTemplateController::class, 'index']);
    Route::post('/rules-editor/templates', [\App\Http\Controllers\LifecycleTemplateController::class, 'store']);
    Route::put('/rules-editor/templates/{id}', [\App\Http\Controllers\LifecycleTemplateController::class, 'update']);
    Route::delete('/rules-editor/templates/{id}', [\App\Http\Controllers\LifecycleTemplateController::class, 'destroy']);
    Route::post('/rules-editor/templates/{id}/approve', [\App\Http\Controllers\LifecycleTemplateController::class, 'approve']);
    Route::get('/rules-editor/templates/{id}/restage', [\App\Http\Controllers\LifecycleTemplateController::class, 'restagePreview']);
    Route::post('/rules-editor/templates/{id}/restage', [\App\Http\Controllers\LifecycleTemplateController::class, 'restageApply']);
    Route::post('/rules-editor/restage/revert', [\App\Http\Controllers\LifecycleTemplateController::class, 'restageRevert']);
    Route::get('/rules-editor/calendars', [\App\Http\Controllers\RenewalCalendarController::class, 'index']);
    Route::post('/rules-editor/calendars', [\App\Http\Controllers\RenewalCalendarController::class, 'store']);
    Route::put('/rules-editor/calendars/{id}', [\App\Http\Controllers\RenewalCalendarController::class, 'update']);
    Route::post('/rules-editor/calendars/{id}/approve', [\App\Http\Controllers\RenewalCalendarController::class, 'approve']);
    Route::delete('/rules-editor/calendars/{id}', [\App\Http\Controllers\RenewalCalendarController::class, 'discard']);
    Route::post('/rules-editor/calendars/{id}/simulate', [\App\Http\Controllers\RenewalCalendarController::class, 'simulate']);
    Route::get('/rules-editor/calendars/{id}/preview', [\App\Http\Controllers\RenewalCalendarController::class, 'preview']);
    Route::post('/rules-editor/calendars/{id}/regenerate', [\App\Http\Controllers\RenewalCalendarController::class, 'regenerate']);
    // Stage list editor on a case (super_admin, partner)
    Route::get('/projects/{project}/stage-list', [\App\Http\Controllers\StageListController::class, 'show']);
    Route::put('/projects/{project}/stage-list', [\App\Http\Controllers\StageListController::class, 'update']);
    Route::post('/projects/{project}/stage-list/undo', [\App\Http\Controllers\StageListController::class, 'undo']);
    Route::get('/vocabulary', [\App\Http\Controllers\VocabularyController::class, 'index']);
    Route::get('/rules-editor/statuses', [\App\Http\Controllers\CaseStatusController::class, 'index']);
    Route::put('/rules-editor/statuses', [\App\Http\Controllers\CaseStatusController::class, 'update']);
    Route::get('/lifecycle-node-codes', [\App\Http\Controllers\LifecycleNodeCodesController::class, 'show']);
    Route::put('/lifecycle-node-codes', [\App\Http\Controllers\LifecycleNodeCodesController::class, 'update']);
    Route::get('/rules-editor/transitions', [\App\Http\Controllers\ServiceTransitionController::class, 'index']);
    Route::post('/rules-editor/transitions', [\App\Http\Controllers\ServiceTransitionController::class, 'store']);
    Route::put('/rules-editor/transitions/{id}', [\App\Http\Controllers\ServiceTransitionController::class, 'update']);
    Route::delete('/rules-editor/transitions/{id}', [\App\Http\Controllers\ServiceTransitionController::class, 'destroy']);
    Route::get('/rules-editor/event-types', [\App\Http\Controllers\EventTypeController::class, 'index']);
    Route::put('/rules-editor/event-types', [\App\Http\Controllers\EventTypeController::class, 'update']);
    Route::patch('/projects/{id}/docket/application', [\App\Http\Controllers\DocketController::class, 'updateApplication']);
    Route::post('/projects/{id}/docket/renewals', [\App\Http\Controllers\DocketController::class, 'storeRenewal']);
    Route::patch('/docket/renewals/{id}', [\App\Http\Controllers\DocketController::class, 'updateRenewal']);
    Route::patch('/docket/renewals/{id}/due-date', [\App\Http\Controllers\DocketController::class, 'setRenewalDueDate']);
    Route::post('/docket/renewals/{id}/unlock', [\App\Http\Controllers\DocketController::class, 'unlockRenewalDueDate']);
    Route::post('/docket/renewals/{id}/paid', [\App\Http\Controllers\DocketController::class, 'markRenewalPaid']);
    Route::post('/docket/renewals/{id}/unpaid', [\App\Http\Controllers\DocketController::class, 'markRenewalUnpaid']);
    Route::post('/docket/renewals/{id}/decision', [\App\Http\Controllers\DocketController::class, 'recordRenewalDecision']);
    Route::post('/renewals/bulk-paid', [\App\Http\Controllers\RenewalTrackingController::class, 'bulkPaid']);
    Route::get('/renewals/export', [\App\Http\Controllers\RenewalTrackingController::class, 'export']);
    Route::get('/reminder-profile', [\App\Http\Controllers\ReminderProfileController::class, 'show']);
    Route::put('/reminder-profile', [\App\Http\Controllers\ReminderProfileController::class, 'update']);
    Route::post('/reminder-profile/preview', [\App\Http\Controllers\ReminderProfileController::class, 'preview']);

    // Renewal approve -> invoice -> proof -> confirm loop (RenewalActionController, on PatentInvoiceIn)
    Route::get('/pending-payments', [\App\Http\Controllers\RenewalActionController::class, 'index']);
    Route::post('/projects/{id}/renewals/approve', [\App\Http\Controllers\RenewalActionController::class, 'approve']);
    Route::post('/pending-payments/{id}/approve-quote', [\App\Http\Controllers\RenewalActionController::class, 'approveQuote']);
    Route::post('/pending-payments/{id}/proof', [\App\Http\Controllers\RenewalActionController::class, 'submitProof']);
    Route::post('/pending-payments/{id}/confirm', [\App\Http\Controllers\RenewalActionController::class, 'confirmReceipt']);
    Route::post('/pending-payments/{id}/status-note', [\App\Http\Controllers\RenewalActionController::class, 'postStatusNote']);
    // Settling an invoice from the portal (written back to Zoho Books).
    Route::post('/pending-payments/mark-paid-bulk', [\App\Http\Controllers\SettlementController::class, 'markPaidBulk']);
    Route::post('/pending-payments/{id}/mark-paid', [\App\Http\Controllers\SettlementController::class, 'markPaid']);
    Route::post('/pending-payments/{id}/waiver', [\App\Http\Controllers\SettlementController::class, 'requestWaiver']);
    Route::post('/pending-payments/{id}/waiver/decision', [\App\Http\Controllers\SettlementController::class, 'decideWaiver']);
    Route::post('/pending-payments/{id}/zoho-retry', [\App\Http\Controllers\SettlementController::class, 'retryZoho']);
    // Financial Suite → Close & controls (month close, review, quote approvals, ledger check, FX).
    Route::get('/finance/controls', [\App\Http\Controllers\FinanceControlsController::class, 'index']);
    Route::post('/finance/controls/lock/{month}', [\App\Http\Controllers\FinanceControlsController::class, 'lock']);
    Route::post('/finance/controls/unlock/{month}', [\App\Http\Controllers\FinanceControlsController::class, 'unlock']);
    Route::post('/finance/controls/review', [\App\Http\Controllers\FinanceControlsController::class, 'review']);
    Route::post('/finance/quote-approvals/{id}/decide', [\App\Http\Controllers\FinanceControlsController::class, 'decide'])->whereNumber('id');
    // Matter costs (official fees, associate bills), time cost rates and profitability.
    Route::get('/finance/costs', [\App\Http\Controllers\MatterCostController::class, 'index']);
    Route::post('/finance/costs', [\App\Http\Controllers\MatterCostController::class, 'store']);
    Route::put('/finance/costs/{id}', [\App\Http\Controllers\MatterCostController::class, 'update'])->whereNumber('id');
    Route::delete('/finance/costs/{id}', [\App\Http\Controllers\MatterCostController::class, 'destroy'])->whereNumber('id');
    Route::post('/finance/costs/{id}/confirm', [\App\Http\Controllers\MatterCostController::class, 'confirm'])->whereNumber('id');
    Route::get('/finance/costs/{id}/case-suggestions', [\App\Http\Controllers\MatterCostController::class, 'caseSuggestions'])->whereNumber('id');
    Route::post('/finance/costs/assign', [\App\Http\Controllers\MatterCostController::class, 'assign']);
    Route::get('/finance/time-cost-rates', [\App\Http\Controllers\MatterCostController::class, 'rates']);
    Route::put('/finance/time-cost-rates', [\App\Http\Controllers\MatterCostController::class, 'saveRates']);
    Route::get('/finance/profitability/trends', [\App\Http\Controllers\ProfitabilityController::class, 'trends'])->middleware('throttle:60,1,get-finance-profitability-trends')->middleware('read.cache:60');
    Route::get('/finance/profitability', [\App\Http\Controllers\ProfitabilityController::class, 'index'])->middleware('throttle:60,1,get-finance-profitability')->middleware('read.cache:60');
    // Collections: payment reminders (drafted daily, sent after approval), client pause, settings, follow-up history.
    Route::get('/collections/reminders', [\App\Http\Controllers\CollectionReminderController::class, 'index']);
    Route::put('/collections/reminders/{id}', [\App\Http\Controllers\CollectionReminderController::class, 'update'])->whereNumber('id');
    Route::post('/collections/reminders/send', [\App\Http\Controllers\CollectionReminderController::class, 'send'])->middleware('throttle:20,1,post-collections-reminders-send');
    Route::post('/collections/reminders/{id}/skip', [\App\Http\Controllers\CollectionReminderController::class, 'skip'])->whereNumber('id');
    Route::put('/collections/clients/{clientId}', [\App\Http\Controllers\CollectionReminderController::class, 'clientSettings'])->whereNumber('clientId');
    Route::put('/collections/settings', [\App\Http\Controllers\CollectionReminderController::class, 'saveSettings']);
    Route::get('/pending-payments/{id}/follow-ups', [\App\Http\Controllers\RenewalActionController::class, 'followUps'])->whereNumber('id');
    // TDS tracker (Form 26AS / 16A).
    Route::get('/tds', [\App\Http\Controllers\TdsController::class, 'index']);
    Route::post('/tds/26as', [\App\Http\Controllers\TdsController::class, 'upload'])->middleware('throttle:10,1,post-tds-26as');
    Route::put('/tds/deductors/{tan}', [\App\Http\Controllers\TdsController::class, 'mapDeductor']);
    Route::put('/tds/{id}/form16a', [\App\Http\Controllers\TdsController::class, 'form16a'])->whereNumber('id');
    Route::post('/tds/chase/{clientId}', [\App\Http\Controllers\TdsController::class, 'chase'])->whereNumber('clientId');
    // Payments received (one row per payment) and advances earmarked for proforma quotes.
    Route::get('/payments-received', [\App\Http\Controllers\PaymentsReceivedController::class, 'index'])->middleware('throttle:60,1,get-payments-received');
    Route::get('/payments-received/quotes', [\App\Http\Controllers\PaymentsReceivedController::class, 'quotes']);
    Route::post('/payments-received/{paymentId}/links', [\App\Http\Controllers\PaymentsReceivedController::class, 'link']);
    Route::delete('/advance-links/{id}', [\App\Http\Controllers\PaymentsReceivedController::class, 'unlink']);
    Route::post('/advance-links/{id}/apply', [\App\Http\Controllers\PaymentsReceivedController::class, 'apply'])->whereNumber('id')->middleware('throttle:zoho-write');
    Route::post('/quotes/{id}/invoice-from-payment', [\App\Http\Controllers\QuoteInvoiceController::class, 'fromPayment'])->whereNumber('id')->middleware('throttle:zoho-write');
    Route::put('/finance/controls/renewal-quotes', [\App\Http\Controllers\FinanceControlsController::class, 'renewalQuotes']);
    Route::get('/finance/tally-export', [\App\Http\Controllers\TallyExportController::class, 'export'])->middleware('throttle:20,1,get-finance-tally-export');
    Route::put('/finance/tally-ledgers', [\App\Http\Controllers\TallyExportController::class, 'saveLedgers']);

    // Inventor role (Phase 3) — staff manage a case's inventors here.
    Route::get('/inventors', [\App\Http\Controllers\InventorController::class, 'index']);
    Route::post('/inventors', [\App\Http\Controllers\InventorController::class, 'store']);
    Route::put('/inventors/{id}', [\App\Http\Controllers\InventorController::class, 'update']);
    Route::delete('/inventors/{id}', [\App\Http\Controllers\InventorController::class, 'destroy']);
    Route::post('/inventors/{id}/portal-access', [\App\Http\Controllers\InventorController::class, 'grantPortalAccess']);
    Route::get('/projects/{id}/inventors', [\App\Http\Controllers\InventorController::class, 'forProject']);
    Route::put('/projects/{id}/inventors', [\App\Http\Controllers\InventorController::class, 'syncProject']);

    // IPO filing forms (Form 1) — prefilled from the case, client, inventors and agents.
    Route::get('/projects/{id}/ipo-forms/form1', [\App\Http\Controllers\Ipo\Form1Controller::class, 'show']);
    Route::put('/projects/{id}/ipo-forms/form1', [\App\Http\Controllers\Ipo\Form1Controller::class, 'save']);
    Route::post('/projects/{id}/ipo-forms/form1/generate', [\App\Http\Controllers\Ipo\Form1Controller::class, 'generate'])->middleware('throttle:30,1,post-projects-id-ipo-forms-form1-generate');
    Route::post('/projects/{id}/ipo-forms/form2/generate', [\App\Http\Controllers\Ipo\Form2Controller::class, 'generate'])->middleware('throttle:30,1,post-projects-id-ipo-forms-form2-generate');
    Route::get('/projects/{id}/ipo-forms/filing', [\App\Http\Controllers\Ipo\FilingFormsController::class, 'show']);
    Route::post('/projects/{id}/ipo-forms/{name}/generate', [\App\Http\Controllers\Ipo\FilingFormsController::class, 'generate'])->whereIn('name', ['form3', 'form5', 'form9', 'form18', 'form18a', 'form26', 'form28', 'form4', 'form15'])->middleware('throttle:30,1,post-projects-id-ipo-forms-filing-generate');
    Route::put('/projects/{id}/ipo-forms/applicant', [\App\Http\Controllers\Ipo\FormPartyController::class, 'updateApplicant']);

    // Tasks & Time tracking
    Route::get('/tasks', [TaskController::class, 'index']);
    Route::post('/tasks', [TaskController::class, 'store']);
    Route::get('/tasks/{id}', [TaskController::class, 'show'])->whereNumber('id');
    Route::put('/tasks/{id}', [TaskController::class, 'update']);
    Route::post('/tasks/{id}/client-action', [TaskController::class, 'clientAction'])->whereNumber('id');
    Route::delete('/tasks/{id}', [TaskController::class, 'destroy']);
    Route::post('/tasks/time-entries', [TaskController::class, 'addTimeEntry']);

    // Enterprise HRMS
    Route::get('/hrms/stats', [HRMSController::class, 'stats'])->middleware('read.cache:60');
    Route::get('/hrms/employees', [HRMSController::class, 'employees']);
    Route::get('/hrms/employees/workload', [HRMSController::class, 'employeeWorkload']);
    Route::post('/hrms/employees', [HRMSController::class, 'createEmployee']);
    Route::post('/hrms/invitations', [HRMSController::class, 'inviteMember']);
    Route::put('/hrms/employees/{id}', [HRMSController::class, 'updateEmployee']);
    Route::put('/hrms/employees/{id}/portal-access', [HRMSController::class, 'updatePortalAccess']);
    // Registered Patent Agent's signature image for the IPO forms (private; PNG/JPG up to 2 MB).
    Route::get('/hrms/employees/{id}/agent-signature', [\App\Http\Controllers\PatentAgentSignatureController::class, 'show']);
    Route::post('/hrms/employees/{id}/agent-signature', [\App\Http\Controllers\PatentAgentSignatureController::class, 'store'])->middleware('throttle:30,1,post-hrms-employees-id-agent-signature');
    Route::delete('/hrms/employees/{id}/agent-signature', [\App\Http\Controllers\PatentAgentSignatureController::class, 'destroy']);
    Route::delete('/hrms/employees/{id}', [HRMSController::class, 'deleteEmployee']);
    Route::get('/hrms/attendance', [AttendanceController::class, 'index']);
    Route::post('/hrms/clock-in', [AttendanceController::class, 'clockIn']);
    Route::post('/hrms/clock-out', [AttendanceController::class, 'clockOut']);
    // Admin attendance management
    Route::get('/hrms/attendance/settings', [AttendanceController::class, 'getSettings']);
    Route::put('/hrms/attendance/settings', [AttendanceController::class, 'updateSettings']);
    Route::get('/hrms/admin-attendance', [AttendanceController::class, 'adminIndex']);
    Route::post('/hrms/admin-attendance', [AttendanceController::class, 'adminStore']);
    Route::put('/hrms/admin-attendance/{id}', [AttendanceController::class, 'adminUpdate']);
    Route::delete('/hrms/admin-attendance/{id}', [AttendanceController::class, 'adminDestroy']);
    Route::get('/hrms/attendance/report', [AttendanceController::class, 'report']);
    Route::post('/hrms/employees/{id}/reset-today', [AttendanceController::class, 'resetToday']);
    Route::get('/hrms/leaves', [LeaveController::class, 'index']);
    Route::post('/hrms/leaves', [LeaveController::class, 'store']);
    Route::put('/hrms/leaves/{id}', [LeaveController::class, 'update']);

    // Financial Suite
    Route::get('/financial/stats', [FinancialController::class, 'stats']);
    Route::get('/financial/kpi-list', [FinancialController::class, 'kpiList']);
    // Zoho Books export files (Invoice / Quote / Customer Payment CSV) into the portal register.
    Route::get('/finance/zoho-export/status', [\App\Http\Controllers\ZohoExportController::class, 'status']);
    Route::post('/finance/zoho-export/preview', [\App\Http\Controllers\ZohoExportController::class, 'preview'])->middleware('throttle:zoho-export');
    Route::post('/finance/zoho-export/import', [\App\Http\Controllers\ZohoExportController::class, 'import'])->middleware('throttle:zoho-export');
    Route::get('/financial/analytics', [FinancialController::class, 'analytics'])->middleware('read.cache:60');
    Route::get('/financial/invoices', [FinancialController::class, 'invoices']);
    Route::post('/financial/invoices', [FinancialController::class, 'createInvoice']);
    Route::post('/financial/invoices/batch', [FinancialController::class, 'batchUpdate']);
    Route::get('/financial/invoices/{id}', [FinancialController::class, 'showInvoice']);
    Route::put('/financial/invoices/{id}', [FinancialController::class, 'updateInvoice']);
    Route::delete('/financial/invoices/{id}', [FinancialController::class, 'deleteInvoice']);
    Route::get('/financial/quotations', [FinancialController::class, 'quotations']);
    Route::post('/financial/quotations', [FinancialController::class, 'storeQuotation']);
    Route::post('/financial/quotations/{id}/convert', [FinancialController::class, 'convertToInvoice']);
    Route::put('/financial/quotations/{id}', [FinancialController::class, 'updateQuotation']);
    Route::delete('/financial/quotations/{id}', [FinancialController::class, 'deleteQuotation']);
    Route::post('/financial/payments', [FinancialController::class, 'recordPayment']);

    // Reports
    Route::get('/reports/data', [ReportsController::class, 'getData'])->middleware('read.cache:60');
    Route::post('/reports/generate', [ReportsController::class, 'generate']);
    Route::get('/reports/history', [ReportsController::class, 'history']);
    // Signed letterhead exports (PIN tries limited) and their verification.
    Route::post('/reports/download', [ReportsController::class, 'download'])->middleware('throttle:report-download');
    Route::post('/reports/history/{id}/download', [ReportsController::class, 'downloadHistory'])->middleware('throttle:report-download');
    Route::get('/reports/verify/{code}', [ReportsController::class, 'verify'])->middleware('throttle:30,1,get-reports-verify-code');
    Route::get('/payslips/verify/{code}', [\App\Http\Controllers\PayslipPdfController::class, 'verify'])->middleware('throttle:30,1,get-payslips-verify-code');
    Route::get('/reports/history/{id}', [ReportsController::class, 'showHistory']);

    // Patent Portfolio
    Route::get('/patent-portfolio/stats', [PatentPortfolioController::class, 'stats'])->middleware('read.cache:60');
    Route::get('/patent-portfolio/insights', [PatentPortfolioController::class, 'insights'])->middleware('read.cache:60');

    // My IP Assets: granted-patent showcase and pending-patent progress (clients read, staff write the showcase)
    Route::get('/ip-assets', [\App\Http\Controllers\IpAssetController::class, 'index']);
    Route::get('/ip-assets/{project}', [\App\Http\Controllers\IpAssetController::class, 'show'])->whereNumber('project');
    Route::put('/ip-assets/{project}', [\App\Http\Controllers\IpAssetController::class, 'update'])->whereNumber('project');
    Route::delete('/ip-assets/{project}/figure', [\App\Http\Controllers\IpAssetController::class, 'removeFigure'])->whereNumber('project');
    Route::post('/ip-assets/{project}/gallery', [\App\Http\Controllers\IpAssetController::class, 'addGallery'])->whereNumber('project')->middleware('throttle:20,1,post-ip-asset-gallery');
    Route::delete('/ip-assets/{project}/gallery/{figure}', [\App\Http\Controllers\IpAssetController::class, 'deleteGallery'])->whereNumber('project')->whereNumber('figure');
    Route::post('/ip-assets/{project}/figure', [\App\Http\Controllers\IpAssetController::class, 'uploadFigure'])->whereNumber('project')->middleware('throttle:20,1,post-ip-asset-figure');

    // My Portal (client_admin self-service user management)
    Route::get('/my-portal/users', [\App\Http\Controllers\MyPortalController::class, 'users']);
    Route::post('/my-portal/users', [\App\Http\Controllers\MyPortalController::class, 'store']);
    Route::delete('/my-portal/users/{userId}', [\App\Http\Controllers\MyPortalController::class, 'destroy']);
    Route::get('/my-portal/inventor-users/{userId}/cases', [\App\Http\Controllers\MyPortalController::class, 'inventorCases'])->whereNumber('userId');
    Route::put('/my-portal/inventor-users/{userId}/cases', [\App\Http\Controllers\MyPortalController::class, 'assignInventorCases'])->whereNumber('userId');
    Route::put('/my-portal/users/{userId}', [\App\Http\Controllers\ClientDesignationController::class, 'assign'])->whereNumber('userId');
    Route::get('/my-portal/designations', [\App\Http\Controllers\ClientDesignationController::class, 'index']);
    Route::post('/my-portal/designations', [\App\Http\Controllers\ClientDesignationController::class, 'store']);
    Route::put('/my-portal/designations/{designationId}', [\App\Http\Controllers\ClientDesignationController::class, 'update'])->whereNumber('designationId');
    Route::delete('/my-portal/designations/{designationId}', [\App\Http\Controllers\ClientDesignationController::class, 'destroy'])->whereNumber('designationId');
    Route::get('/my-portal/audit', [\App\Http\Controllers\ClientAuditController::class, 'index']);
    Route::get('/my-portal/api-keys', [\App\Http\Controllers\ClientApiController::class, 'keys']);
    Route::post('/my-portal/api-keys', [\App\Http\Controllers\ClientApiController::class, 'createKey'])->middleware('throttle:10,1,post-my-portal-api-keys');
    Route::delete('/my-portal/api-keys/{id}', [\App\Http\Controllers\ClientApiController::class, 'revokeKey'])->whereNumber('id');
    // Read-only client API (a client API key, ability client:read): their own cases, deadlines, billing, approvals.
    Route::get('/client-api/v1/{endpoint}', [\App\Http\Controllers\ClientApiController::class, 'read'])->where('endpoint', '[a-z]+')->middleware('throttle:60,1,get-client-api-v1-endpoint');

    // AI Chat — stricter limit: 10 requests per minute
    Route::post('/ai/query', [AIController::class, 'query'])->middleware('throttle:ai');
    Route::post('/ai/stream', [AIController::class, 'stream'])->middleware('throttle:ai');
    Route::get('/ai/pool-status', [AIController::class, 'poolStatus'])->middleware('throttle:30,1,get-ai-pool-status');
    Route::get('/ai/providers', [AIController::class, 'providers']);
    Route::get('/ai/personal', [AIController::class, 'personalConfig']);
    Route::put('/ai/personal', [AIController::class, 'savePersonalConfig']);
    Route::delete('/ai/personal', [AIController::class, 'clearPersonalConfig']);
    Route::get('/ai/branding', [AIController::class, 'brandingShow']);
    Route::put('/ai/branding', [AIController::class, 'brandingUpdate']);
    Route::get('/ai/icon', [AIController::class, 'icon']);
    Route::post('/ai/icon', [AIController::class, 'iconUpdate'])->middleware('throttle:10,1,post-ai-icon');
    Route::delete('/ai/icon', [AIController::class, 'iconReset']);
    Route::get('/oauth/connections', [\App\Http\Controllers\OAuthController::class, 'connections']);
    Route::delete('/oauth/connections/{clientId}', [\App\Http\Controllers\OAuthController::class, 'disconnect'])->where('clientId', 'mcp_[A-Za-z0-9]{40}');

    // Calendar
    Route::get('/calendar/events', [ProjectTrackerController::class, 'calendarEvents']);

    // Analytics
    Route::get('/analytics/tracker', [ProjectTrackerController::class, 'trackerAnalytics'])->middleware('read.cache:60');

    // Notifications
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllRead']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead']);
    Route::delete('/notifications/{id}', [NotificationController::class, 'dismiss']);

    // Project Tracker
    Route::get('/tracker/projects', [ProjectTrackerController::class, 'projects']);
    Route::get('/tracker/circles', [ProjectTrackerController::class, 'circles']);
    Route::post('/tracker/circles/{id}/members', [ProjectTrackerController::class, 'addMember']);
    Route::delete('/tracker/circles/{id}/members/{userId}', [ProjectTrackerController::class, 'removeMember']);
    Route::get('/tracker/rows', [ProjectTrackerController::class, 'rows']);
    Route::post('/tracker/rows', [ProjectTrackerController::class, 'createRow']);
    Route::put('/tracker/rows/{id}', [ProjectTrackerController::class, 'updateRow']);
    Route::delete('/tracker/rows/{id}', [ProjectTrackerController::class, 'deleteRow']);

    // Documents
    Route::get('/documents', [DocumentController::class, 'index']);
    Route::post('/documents', [DocumentController::class, 'store']);
    Route::delete('/documents', [DocumentController::class, 'destroy']);
    Route::get('/documents/download', [DocumentController::class, 'download']);
    Route::get('/documents/view', [DocumentController::class, 'view']);

    // Approvals
    Route::get('/approvals', [\App\Http\Controllers\ApprovalController::class, 'index']);
    Route::post('/approvals', [\App\Http\Controllers\ApprovalController::class, 'store']);
    Route::put('/approvals/{id}', [\App\Http\Controllers\ApprovalController::class, 'update']);
    Route::post('/approvals/{id}/cancel', [\App\Http\Controllers\ApprovalController::class, 'cancel']);
    Route::post('/approvals/resolve', [\App\Http\Controllers\ApprovalController::class, 'resolve']);

    // Discussions
    Route::get('/discussions', [\App\Http\Controllers\DiscussionController::class, 'index']);
    Route::post('/discussions', [\App\Http\Controllers\DiscussionController::class, 'store']);
    Route::post('/discussions/{id}/reply', [\App\Http\Controllers\DiscussionController::class, 'reply']);
    Route::put('/discussions/{id}', [\App\Http\Controllers\DiscussionController::class, 'update']);
    Route::delete('/discussions/{id}', [\App\Http\Controllers\DiscussionController::class, 'destroy']);

    // Unread chat badge (case chats the user is assigned to + their DMs)
    Route::get('/chat/unread-count',        [\App\Http\Controllers\ThreadChatController::class, 'unreadCount']);

    // The Discussions list: direct messages and group discussions as one conversation list.
    Route::get('/conversations',            [\App\Http\Controllers\ConversationController::class, 'index']);

    // Direct messages + real-time thread chat (global Discussions)
    Route::get('/dm',                       [\App\Http\Controllers\ThreadChatController::class, 'dmIndex']);
    Route::get('/dm/contacts',              [\App\Http\Controllers\ThreadChatController::class, 'contacts']);
    Route::post('/dm/open/{userId}',        [\App\Http\Controllers\ThreadChatController::class, 'openDm']);
    Route::get('/threads/{threadId}/chat',          [\App\Http\Controllers\ThreadChatController::class, 'show']);
    Route::get('/threads/{threadId}/chat/history',  [\App\Http\Controllers\ThreadChatController::class, 'history']);
    Route::post('/threads/{threadId}/chat', [\App\Http\Controllers\ThreadChatController::class, 'send'])->middleware('throttle:60,1,post-threads-threadid-chat');
    Route::put('/threads/{threadId}/chat/messages/{messageId}',    [\App\Http\Controllers\ThreadChatController::class, 'update']);
    Route::delete('/threads/{threadId}/chat/messages/{messageId}', [\App\Http\Controllers\ThreadChatController::class, 'destroy']);
    Route::post('/threads/{threadId}/chat/read',       [\App\Http\Controllers\ThreadChatController::class, 'markRead']);
    Route::get('/threads/{threadId}/chat/attachment',  [\App\Http\Controllers\ThreadChatController::class, 'downloadAttachment']);

    // Per-case real-time chat (Google-Chat-style room, restricted to case people)
    Route::get('/projects/{projectId}/chat',                      [\App\Http\Controllers\ProjectChatController::class, 'show']);
    Route::get('/projects/{projectId}/chat/history',              [\App\Http\Controllers\ProjectChatController::class, 'history']);
    Route::post('/projects/{projectId}/chat',                     [\App\Http\Controllers\ProjectChatController::class, 'send'])->middleware('throttle:60,1,post-projects-projectid-chat');
    Route::put('/projects/{projectId}/chat/messages/{messageId}', [\App\Http\Controllers\ProjectChatController::class, 'update']);
    Route::delete('/projects/{projectId}/chat/messages/{messageId}', [\App\Http\Controllers\ProjectChatController::class, 'destroy']);
    Route::post('/projects/{projectId}/chat/read',                [\App\Http\Controllers\ProjectChatController::class, 'markRead']);
    Route::get('/projects/{projectId}/chat/attachment',           [\App\Http\Controllers\ProjectChatController::class, 'downloadAttachment']);

    // Settings
    Route::get('/settings',               [\App\Http\Controllers\SettingsController::class, 'getSettings']);
    Route::put('/settings/profile',       [\App\Http\Controllers\SettingsController::class, 'updateProfile']);
    Route::put('/settings/password',      [\App\Http\Controllers\SettingsController::class, 'updatePassword']);
    Route::put('/settings/internal-signature-pin', [\App\Http\Controllers\SettingsController::class, 'resetInternalSignaturePin']);
    Route::put('/settings/notifications', [\App\Http\Controllers\SettingsController::class, 'updateNotifications']);
    Route::put('/settings/system',         [\App\Http\Controllers\SettingsController::class, 'updateSystem']);
    Route::get('/settings/site',                  [\App\Http\Controllers\SiteAdminController::class, 'show']);
    Route::put('/settings/badge',                 [\App\Http\Controllers\SiteAdminController::class, 'updateBadge']);
    Route::put('/settings/maintenance',           [\App\Http\Controllers\SiteAdminController::class, 'updateMaintenance']);
    Route::put('/settings/pages/{slug}',          [\App\Http\Controllers\SiteAdminController::class, 'updatePage']);
    Route::delete('/settings/pages/{slug}',       [\App\Http\Controllers\SiteAdminController::class, 'resetPage']);
    Route::put('/settings/feature-flags', [\App\Http\Controllers\SettingsController::class, 'updateFeatureFlags']);
    Route::put('/settings/dropdown',      [\App\Http\Controllers\SettingsController::class, 'updateDropdown']);
    Route::get('/settings/codes',                 [\App\Http\Controllers\SettingsController::class, 'codesIndex']);
    Route::post('/settings/codes/rename-preview', [\App\Http\Controllers\SettingsController::class, 'previewCodeRename']);
    Route::put('/settings/codes/rename',          [\App\Http\Controllers\SettingsController::class, 'executeCodeRename']);
    Route::post('/settings/codes/merge-preview',  [\App\Http\Controllers\SettingsController::class, 'previewCodeMerge']);
    Route::put('/settings/codes/merge',           [\App\Http\Controllers\SettingsController::class, 'executeCodeMerge']);
    Route::put('/settings/project-tabs',  [\App\Http\Controllers\SettingsController::class, 'updateProjectTabs']);
    Route::post('/usd-billing/import/preview', [\App\Http\Controllers\UsdInvoiceImportController::class, 'preview'])->middleware('throttle:zoho-export');
    Route::post('/usd-billing/import', [\App\Http\Controllers\UsdInvoiceImportController::class, 'import'])->middleware('throttle:zoho-export');
    Route::get('/usd-billing/import/template', [\App\Http\Controllers\UsdInvoiceImportController::class, 'template']);
    Route::get('/usd-billing/export', [\App\Http\Controllers\UsdInvoiceImportController::class, 'export'])->middleware('throttle:zoho-export');
    Route::get('/usd-billing/documents/{id}/pdf', [\App\Http\Controllers\UsdBillingController::class, 'pdf'])->whereNumber('id');
    Route::post('/usd-billing/documents/{id}/send', [\App\Http\Controllers\UsdBillingController::class, 'send'])->whereNumber('id')->middleware('throttle:zoho-export');
    Route::get('/usd-billing/context', [\App\Http\Controllers\UsdBillingController::class, 'context']);
    Route::put('/usd-billing/payments/{paymentId}/firc', [\App\Http\Controllers\UsdBillingController::class, 'updateFirc'])->whereNumber('paymentId');
    Route::post('/usd-billing/rate', [\App\Http\Controllers\UsdBillingController::class, 'storeRate']);
    Route::put('/usd-billing/settings', [\App\Http\Controllers\UsdBillingController::class, 'updateSettings']);
    Route::put('/settings/renewal-late-fees', [\App\Http\Controllers\SettingsController::class, 'updateRenewalLateFees']);
    Route::put('/settings/renewal-fee-rates', [\App\Http\Controllers\SettingsController::class, 'updateRenewalFeeRates']);
    Route::put('/settings/payroll', [\App\Http\Controllers\SettingsController::class, 'updatePayrollSettings']);
    Route::put('/settings/finance-access', [\App\Http\Controllers\SettingsController::class, 'updateFinanceAccess']);
    Route::put('/settings/open-access', [\App\Http\Controllers\SettingsController::class, 'updateOpenAccess']);
    Route::put('/settings/quote-first', [\App\Http\Controllers\SettingsController::class, 'updateQuoteFirst']);
    Route::get('/settings/ipo', [\App\Http\Controllers\Ipo\IpoSettingsController::class, 'show']);
    Route::put('/settings/ipo/service', [\App\Http\Controllers\Ipo\IpoSettingsController::class, 'updateService']);
    Route::put('/settings/escalation-cadence', [\App\Http\Controllers\SettingsController::class, 'updateEscalationCadence']);
    Route::apiResource('fee-rate-cards', \App\Http\Controllers\FeeRateCardController::class)->except(['show']);
    Route::post('/settings/avatar',       [\App\Http\Controllers\SettingsController::class, 'uploadAvatar']);
    Route::delete('/settings/avatar',     [\App\Http\Controllers\SettingsController::class, 'removeAvatar']);

    // Google Calendar
    Route::get('/integrations/google-calendar/status',     [GoogleCalendarController::class, 'status']);
    Route::post('/integrations/google-calendar/disconnect',[GoogleCalendarController::class, 'disconnect']);

    // Compliance
    Route::get('/compliance/stats', [\App\Http\Controllers\ComplianceController::class, 'stats'])->middleware('read.cache:60');
    Route::get('/compliance', [\App\Http\Controllers\ComplianceController::class, 'index']);
    Route::post('/compliance', [\App\Http\Controllers\ComplianceController::class, 'store']);
    Route::put('/compliance/{id}', [\App\Http\Controllers\ComplianceController::class, 'update']);
    Route::post('/compliance/{id}/remind', [\App\Http\Controllers\ComplianceController::class, 'remind']);
    Route::post('/compliance/{id}/verify', [\App\Http\Controllers\ComplianceController::class, 'verify']);

    // Reminders
    Route::get('/reminders', [\App\Http\Controllers\ReminderController::class, 'index']);
    Route::post('/reminders', [\App\Http\Controllers\ReminderController::class, 'store']);
    Route::put('/reminders/{id}', [\App\Http\Controllers\ReminderController::class, 'update']);
    Route::delete('/reminders/{id}', [\App\Http\Controllers\ReminderController::class, 'destroy']);
    Route::post('/reminders/{id}/help-request', [\App\Http\Controllers\ReminderController::class, 'helpRequest']);

    // Feedback / CSAT
    Route::get('/feedback', [\App\Http\Controllers\FeedbackController::class, 'index']);
    Route::post('/feedback', [\App\Http\Controllers\FeedbackController::class, 'storeEntry']);
    Route::post('/feedback/request', [\App\Http\Controllers\FeedbackController::class, 'requestFeedback']);
    Route::get('/feedback/requests', [\App\Http\Controllers\FeedbackController::class, 'requests']);
    Route::post('/feedback/requests/{id}/rate', [\App\Http\Controllers\FeedbackController::class, 'rate']);

    // Performance
    Route::get('/performance', [\App\Http\Controllers\PerformanceController::class, 'index']);
    Route::post('/performance/reviews', [\App\Http\Controllers\PerformanceController::class, 'storeReview']);
    Route::post('/performance/reviews/{id}/submit', [\App\Http\Controllers\PerformanceController::class, 'submitReview']);
    Route::post('/performance/goals', [\App\Http\Controllers\PerformanceController::class, 'storeGoal']);
    Route::put('/performance/goals/{id}', [\App\Http\Controllers\PerformanceController::class, 'updateGoal']);
    Route::post('/performance/feedback360', [\App\Http\Controllers\PerformanceController::class, 'storeFeedback360']);
    Route::delete('/performance/goals/{id}', [\App\Http\Controllers\PerformanceController::class, 'deleteGoal']);

    // Recruitment
    Route::get('/recruitment', [\App\Http\Controllers\RecruitmentController::class, 'index']);
    Route::post('/recruitment/jobs', [\App\Http\Controllers\RecruitmentController::class, 'storeJob']);
    Route::put('/recruitment/jobs/{id}', [\App\Http\Controllers\RecruitmentController::class, 'updateJob']);
    Route::post('/recruitment/candidates', [\App\Http\Controllers\RecruitmentController::class, 'storeCandidate']);
    Route::put('/recruitment/candidates/{id}', [\App\Http\Controllers\RecruitmentController::class, 'updateCandidate']);

    // Offboarding
    Route::get('/offboarding', [\App\Http\Controllers\OffboardingController::class, 'index']);
    Route::post('/offboarding', [\App\Http\Controllers\OffboardingController::class, 'store']);
    Route::put('/offboarding/{id}/checklist', [\App\Http\Controllers\OffboardingController::class, 'updateChecklist']);

    // Leave Management (aliases for /hrms/leaves)
    Route::get('/leaves', [LeaveController::class, 'index']);
    Route::post('/leaves', [LeaveController::class, 'store']);
    Route::put('/leaves/{id}', [LeaveController::class, 'update']);

    // Integrations
    Route::get('/integrations', [\App\Http\Controllers\IntegrationController::class, 'index']);
    Route::post('/integrations/{slug}/toggle', [\App\Http\Controllers\IntegrationController::class, 'toggle']);
    Route::post('/integrations/{slug}/config', [\App\Http\Controllers\IntegrationController::class, 'saveConfig']);
    Route::post('/integrations/{slug}/test', [\App\Http\Controllers\IntegrationController::class, 'test'])->middleware('throttle:integration-test');
    Route::get('/integrations/epo/proposals', [\App\Http\Controllers\EpoSyncController::class, 'index']);
    Route::post('/integrations/epo/sync', [\App\Http\Controllers\EpoSyncController::class, 'sync'])->middleware('throttle:integration-test');
    Route::get('/integrations/epo/sync-status', [\App\Http\Controllers\EpoSyncController::class, 'syncStatus']);
    Route::post('/integrations/epo/proposals/{id}/approve', [\App\Http\Controllers\EpoSyncController::class, 'approve']);
    Route::post('/integrations/epo/proposals/{id}/reject', [\App\Http\Controllers\EpoSyncController::class, 'reject']);
    Route::get('/integrations/{slug}/logs', [\App\Http\Controllers\WebhookController::class, 'logs']);
    Route::get('/integrations/zoho/all', [\App\Http\Controllers\ZohoBooksController::class, 'index']);
    Route::get('/integrations/zoho/opening-balances', [\App\Http\Controllers\ZohoBooksController::class, 'openingBalances']);
    Route::put('/integrations/zoho/{id}/link-project', [\App\Http\Controllers\ZohoBooksController::class, 'linkProject']);
    Route::get('/integrations/zoho/clients/{clientId}/summary', [\App\Http\Controllers\ZohoBooksController::class, 'clientSummary']);
    Route::get('/integrations/zoho/me/summary', [\App\Http\Controllers\ZohoBooksController::class, 'mySummary']);
    Route::get('/integrations/zoho/projects/{projectId}/summary', [\App\Http\Controllers\ZohoBooksController::class, 'projectSummary']);
    Route::post('/integrations/zoho/match', [\App\Http\Controllers\ZohoBooksController::class, 'matchBatch']);
    Route::post('/integrations/zoho/sync', [\App\Http\Controllers\ZohoBooksController::class, 'sync'])->middleware('throttle:zoho-full-sync');
    Route::post('/integrations/zoho/emergency-sync', [\App\Http\Controllers\ZohoBooksController::class, 'emergencySync'])->middleware('throttle:zoho-full-sync');
    Route::post('/integrations/zoho/addon-limit', [\App\Http\Controllers\ZohoBooksController::class, 'configureAddon'])->middleware('throttle:zoho-full-sync');
    Route::post('/integrations/zoho/addon-sync', [\App\Http\Controllers\ZohoBooksController::class, 'addonSync'])->middleware('throttle:zoho-full-sync');
    Route::post('/integrations/zoho/records/{record}/sync', [\App\Http\Controllers\ZohoSyncController::class, 'refresh'])->middleware('throttle:zoho-refresh');
    Route::get('/integrations/zoho/sync-status', [\App\Http\Controllers\ZohoSyncController::class, 'status'])->middleware('throttle:zoho-read');
    Route::get('/integrations/zoho/quotes/{kind}/{id}', [\App\Http\Controllers\ZohoQuoteController::class, 'preview'])->whereIn('kind', ['standard', 'in'])->whereNumber('id')->middleware('throttle:zoho-read');
      Route::post('/integrations/zoho/quotes/{kind}/{id}', [\App\Http\Controllers\ZohoQuoteController::class, 'send'])->whereIn('kind', ['standard', 'in'])->whereNumber('id')->middleware('throttle:zoho-write');
      Route::post('/integrations/zoho/quotes/{kind}/{id}/delete-in-zoho', [\App\Http\Controllers\ZohoQuoteController::class, 'deleteInZoho'])->whereIn('kind', ['standard', 'in'])->whereNumber('id')->middleware('throttle:zoho-write');
      Route::post('/integrations/zoho/quotes/{kind}/{id}/convert-to-invoice', [\App\Http\Controllers\ZohoQuoteController::class, 'convertToInvoice'])->whereIn('kind', ['standard', 'in'])->whereNumber('id')->middleware('throttle:zoho-write');
      Route::post('/integrations/zoho/quotes/{kind}/{id}/request-approval', [\App\Http\Controllers\ZohoQuoteController::class, 'requestApproval'])->middleware('throttle:20,1,post-integrations-zoho-quotes-kind-id-request');
    Route::get('/integrations/zoho/records/{record}/pdf', [\App\Http\Controllers\ZohoSyncController::class, 'pdf'])->middleware('throttle:zoho-read');
    Route::get('/integrations/zoho/analytics/monthly', [\App\Http\Controllers\ZohoBooksController::class, 'monthlyAnalytics']);

    // Client Portal
    Route::get('/portal/clients', [\App\Http\Controllers\PortalController::class, 'clients']);
    Route::post('/portal/clients/{id}/toggle', [\App\Http\Controllers\PortalController::class, 'toggle']);
    Route::post('/portal/invite-all', [\App\Http\Controllers\PortalController::class, 'inviteAll']);
    Route::post('/portal/create', [\App\Http\Controllers\PortalController::class, 'create']);
    Route::post('/portal/clients/{id}/reset-password', [\App\Http\Controllers\PortalController::class, 'resetPassword']);
    Route::post('/portal/bulk', [\App\Http\Controllers\PortalController::class, 'bulk']);
    Route::get('/portal/clients/{id}/users', [\App\Http\Controllers\PortalController::class, 'clientUsers']);
    Route::post('/portal/clients/{id}/users', [\App\Http\Controllers\PortalController::class, 'addClientUser']);
    Route::delete('/portal/clients/{id}/users/{userId}', [\App\Http\Controllers\PortalController::class, 'removeClientUser']);
    Route::put('/portal/clients/{id}/users/{userId}', [\App\Http\Controllers\ClientDesignationController::class, 'staffAssign'])->whereNumber(['id', 'userId']);
    Route::get('/portal/clients/{id}/designations', [\App\Http\Controllers\ClientDesignationController::class, 'staffIndex'])->whereNumber('id');
    Route::post('/portal/clients/{id}/designations', [\App\Http\Controllers\ClientDesignationController::class, 'staffStore'])->whereNumber('id');
    Route::put('/portal/clients/{id}/designations/{designationId}', [\App\Http\Controllers\ClientDesignationController::class, 'staffUpdate'])->whereNumber(['id', 'designationId']);
    Route::delete('/portal/clients/{id}/designations/{designationId}', [\App\Http\Controllers\ClientDesignationController::class, 'staffDestroy'])->whereNumber(['id', 'designationId']);
    Route::get('/portal/recent-activity', [\App\Http\Controllers\PortalController::class, 'recentActivity']);
    Route::post('/portal/clients/{id}/users/{userId}/reset-password', [\App\Http\Controllers\PortalController::class, 'resetUserPassword']);
    Route::get('/portal/my-team', [\App\Http\Controllers\PortalController::class, 'myTeam']);
    // Invite-email switch (paused by default) at the top of the Client Portal page.
    Route::get('/portal/settings', [\App\Http\Controllers\PortalController::class, 'settings']);
    Route::put('/portal/settings', [\App\Http\Controllers\PortalController::class, 'updateSettings']);

    // Audit Log (super_admin / partner only — enforced in controller)
    Route::get('/audit-logs', [AuditLogController::class, 'index']);
    Route::get('/audit-logs/zoho-monitoring', [AuditLogController::class, 'zohoMonitoring']);
    Route::get('/audit-logs/zoho-control-panel', [AuditLogController::class, 'zohoControlPanel']);

    // Error Log (super admin only)
    Route::middleware('can:manage-site')->group(function () {
        Route::get('/ops-incidents', [\App\Http\Controllers\OpsIncidentController::class, 'index']);
        Route::post('/ops-incidents/{id}/resolve', [\App\Http\Controllers\OpsIncidentController::class, 'resolve'])->whereNumber('id');
    });

    // Client messages drafted from the docket (staff only; clients never see drafts)
    Route::middleware('can:view-client-intelligence')->group(function () {
        Route::get('/client-tips', [\App\Http\Controllers\ClientTipController::class, 'index']);
        Route::put('/client-tips/{id}', [\App\Http\Controllers\ClientTipController::class, 'update'])->whereNumber('id');
        Route::post('/client-tips/{id}/approve', [\App\Http\Controllers\ClientTipController::class, 'approve'])->whereNumber('id');
        Route::post('/client-tips/{id}/dismiss', [\App\Http\Controllers\ClientTipController::class, 'dismiss'])->whereNumber('id');
    });

    // Skills (own entry for all firm staff; team view, verification and import for managers and HR)
    Route::middleware('can:use-skills')->group(function () {
        Route::get('/skills', [\App\Http\Controllers\SkillController::class, 'catalog']);
        Route::get('/skills/mine', [\App\Http\Controllers\SkillController::class, 'mine']);
        Route::put('/skills/mine', [\App\Http\Controllers\SkillController::class, 'saveMine']);
    });
    Route::middleware('can:manage-skills')->group(function () {
        Route::get('/skills/people', [\App\Http\Controllers\SkillController::class, 'people']);
        Route::put('/skills/people/{type}/{id}', [\App\Http\Controllers\SkillController::class, 'setPerson'])->whereNumber('id');
        Route::post('/skills/import', [\App\Http\Controllers\SkillController::class, 'import'])->middleware('throttle:10,1');
    });

    // Analytics read models (staff only)
    Route::get('/analytics/collections-forecast', [\App\Http\Controllers\AnalyticsController::class, 'collectionsForecast']);
    Route::middleware('can:view-client-intelligence')->group(function () {
        Route::get('/analytics/capacity', [\App\Http\Controllers\AnalyticsController::class, 'capacity']);
        Route::put('/analytics/capacity/people/{userId}', [\App\Http\Controllers\AnalyticsController::class, 'setCapacityHours'])->whereNumber('userId');
        Route::get('/analytics/client-health', [\App\Http\Controllers\AnalyticsController::class, 'clientHealth']);
        Route::get('/analytics/turnaround', [\App\Http\Controllers\AnalyticsController::class, 'turnaround']);
    });

    // Recycle Bin
    Route::get('/recycle-bin', [\App\Http\Controllers\RecycleBinController::class, 'index']);
    Route::post('/recycle-bin/restore', [\App\Http\Controllers\RecycleBinController::class, 'restore']);
    Route::delete('/recycle-bin/hard-delete', [\App\Http\Controllers\RecycleBinController::class, 'hardDelete']);
    Route::post('/recycle-bin/bulk-restore', [\App\Http\Controllers\RecycleBinController::class, 'bulkRestore']);
    Route::delete('/recycle-bin/bulk-hard-delete', [\App\Http\Controllers\RecycleBinController::class, 'bulkHardDelete']);

    // Patent Invoices & Quotations — Indian clients (INR)
    Route::get('/patent-invoices/in',                [PatentInvoiceController::class, 'index']);
    Route::post('/patent-invoices/in',               [PatentInvoiceController::class, 'store']);
    Route::post('/patent-invoices/in/batch',         [PatentInvoiceController::class, 'batch']);
    Route::post('/patent-invoices/in/{id}/convert',  [PatentInvoiceController::class, 'convert']);
    Route::put('/patent-invoices/in/{id}',           [PatentInvoiceController::class, 'update']);
    Route::delete('/patent-invoices/in/{id}',        [PatentInvoiceController::class, 'destroy']);

    // Bulk operations
    Route::post('/bulk/execute', [\App\Http\Controllers\BulkController::class, 'execute']);

    // Payroll
    Route::get('/payroll/runs', [\App\Http\Controllers\PayrollController::class, 'index']);
    Route::post('/payroll/runs', [\App\Http\Controllers\PayrollController::class, 'store']);
    Route::get('/payroll/runs/{id}', [\App\Http\Controllers\PayrollController::class, 'show']);
    Route::delete('/payroll/runs/{id}', [\App\Http\Controllers\PayrollController::class, 'destroy']);
    Route::post('/payroll/runs/{id}/submit-for-approval', [\App\Http\Controllers\PayrollController::class, 'submitForApproval']);
    Route::post('/payroll/runs/{id}/approve', [\App\Http\Controllers\PayrollController::class, 'approve']);
    Route::post('/payroll/runs/{id}/reject', [\App\Http\Controllers\PayrollController::class, 'reject']);
    Route::post('/payroll/runs/{id}/recall', [\App\Http\Controllers\PayrollController::class, 'recall']);
    Route::post('/payroll/runs/{id}/pay', [\App\Http\Controllers\PayrollController::class, 'markPaid']);
    Route::post('/payroll/runs/{id}/pay-selected', [\App\Http\Controllers\PayrollController::class, 'payslipsBulkPay']);
    Route::get('/payroll/runs/{id}/bank-advice', [\App\Http\Controllers\PayrollController::class, 'downloadBankAdvice']);
    Route::get('/payroll/runs/{id}/bank-advice/preview', [\App\Http\Controllers\PayrollController::class, 'bankAdvicePreview']);
    Route::post('/payroll/runs/{id}/bank-advice/sign', [\App\Http\Controllers\PayrollController::class, 'signBankAdvice']);
    Route::get('/payroll/runs/{id}/tds-worksheets', [\App\Http\Controllers\PayrollController::class, 'downloadTdsWorksheets']);
    Route::put('/payroll/payslips/{id}', [\App\Http\Controllers\PayrollController::class, 'updatePayslip']);
    Route::post('/payroll/payslips/{id}/withhold', [\App\Http\Controllers\PayrollController::class, 'withholdPayslip']);
    Route::post('/payroll/payslips/{id}/revert-withhold', [\App\Http\Controllers\PayrollController::class, 'revertWithhold']);
    Route::post('/payroll/employees/{employeeId}/release-withheld', [\App\Http\Controllers\PayrollController::class, 'releaseWithheld']);
    Route::get('/payroll/lop-adjustments', [\App\Http\Controllers\PayrollController::class, 'lopAdjustments']);
    Route::post('/payroll/lop-adjustments', [\App\Http\Controllers\PayrollController::class, 'createLopAdjustment']);
    Route::get('/payroll/my-slips', [\App\Http\Controllers\PayrollController::class, 'mySlips']);
    Route::get('/payroll/payslips/{id}/pdf', [\App\Http\Controllers\PayslipPdfController::class, 'monthly']);
    Route::post('/payroll/payslips/{id}/internal-sign', [\App\Http\Controllers\PayslipPdfController::class, 'signMonthly']);
    Route::post('/payroll/runs/{id}/publish', [\App\Http\Controllers\PayrollController::class, 'publishRun'])->middleware('throttle:20,1,post-payroll-runs-id-publish');
    Route::post('/payroll/employees/{id}/manual-payslip/preview', [\App\Http\Controllers\PayrollController::class, 'manualPayslipPreview']);
    Route::post('/payroll/employees/{id}/manual-payslip', [\App\Http\Controllers\PayrollController::class, 'manualPayslip'])->middleware('throttle:20,1,post-payroll-employees-id-manual-payslip');
    Route::get('/payroll/employees/{employeeId}/yearly-pdf', [\App\Http\Controllers\PayslipPdfController::class, 'yearly']);
    Route::get('/payroll/employees/{employeeId}/salary-certificate', [\App\Http\Controllers\PayslipPdfController::class, 'salaryCertificate']);
    Route::get('/payroll/employees/{employeeId}/payslip-summary', [\App\Http\Controllers\PayslipPdfController::class, 'summary']);
    Route::get('/payroll/employees/{employeeId}/payslips', [\App\Http\Controllers\PayrollController::class, 'employeeSlips']);

    // PAN/Aadhaar/EntityLocker verification (API Setu — see Settings -> Integrations)
    Route::post('/employees/{employeeId}/verify-pan', [\App\Http\Controllers\PanVerificationController::class, 'verify']);
    Route::post('/employees/{employeeId}/digilocker/consent', [\App\Http\Controllers\DigiLockerConsentController::class, 'start']);
    Route::post('/me/digilocker/consent', [\App\Http\Controllers\DigiLockerConsentController::class, 'startMine']);
    Route::get('/me/digilocker/status', [\App\Http\Controllers\DigiLockerConsentController::class, 'statusMine']);
    Route::post('/clients/{clientId}/verify-entity', [\App\Http\Controllers\EntityLockerController::class, 'verify']);

    // Payroll Portal (Zoho-style shell — aggregation views over the data above)
    Route::get('/payroll-portal/dashboard', [\App\Http\Controllers\PayrollPortalController::class, 'dashboard']);
    Route::get('/payroll-portal/approvals/reimbursements', [\App\Http\Controllers\PayrollPortalController::class, 'pendingReimbursements']);

    // Employee loans (repaid via payroll — see GeneratePayrollJob)
    Route::get('/loans', [\App\Http\Controllers\LoanController::class, 'index']);
    Route::post('/loans', [\App\Http\Controllers\LoanController::class, 'store']);
    Route::post('/loans/{id}/close', [\App\Http\Controllers\LoanController::class, 'close']);
    Route::get('/loans/mine', [\App\Http\Controllers\LoanController::class, 'mine']);
    Route::post('/loans/request', [\App\Http\Controllers\LoanController::class, 'request']);
    Route::post('/loans/{id}/approve-request', [\App\Http\Controllers\LoanController::class, 'approveRequest']);
    Route::post('/loans/{id}/reject-request', [\App\Http\Controllers\LoanController::class, 'rejectRequest']);

    // Contractors (invoice-driven, Section 194J/194C — separate from employee payroll)
    Route::get('/contractors', [\App\Http\Controllers\ContractorController::class, 'index']);
    Route::post('/contractors', [\App\Http\Controllers\ContractorController::class, 'store']);
    Route::put('/contractors/{id}', [\App\Http\Controllers\ContractorController::class, 'update']);
    Route::delete('/contractors/{id}', [\App\Http\Controllers\ContractorController::class, 'destroy']);
    Route::post('/contractors/{id}/payments', [\App\Http\Controllers\ContractorController::class, 'recordPayment']);

    // Investment declarations (employee self-service + HR review, resolved via /approvals/resolve type=Investment)
    Route::post('/investment-declarations', [\App\Http\Controllers\InvestmentDeclarationController::class, 'store']);
    Route::post('/investment-declarations/{id}/submit', [\App\Http\Controllers\InvestmentDeclarationController::class, 'submit']);
    Route::get('/investment-declarations/mine', [\App\Http\Controllers\InvestmentDeclarationController::class, 'mine']);
    Route::get('/investment-declarations/pending', [\App\Http\Controllers\InvestmentDeclarationController::class, 'pending']);
    Route::get('/investment-declarations/employee/{employeeId}', [\App\Http\Controllers\InvestmentDeclarationController::class, 'forEmployee']);
    Route::post('/investment-declarations/employee/{employeeId}', [\App\Http\Controllers\InvestmentDeclarationController::class, 'storeForEmployee']);
    Route::post('/investment-declarations/employee/{employeeId}/{id}/submit', [\App\Http\Controllers\InvestmentDeclarationController::class, 'submitForEmployee']);

    // Proof of Investments — separate, document-backed review phase that follows IT Declaration above
    Route::get('/poi-windows/{financialYear}', [\App\Http\Controllers\ProofOfInvestmentController::class, 'window']);
    Route::get('/poi-windows', [\App\Http\Controllers\ProofOfInvestmentController::class, 'windows']);
    Route::post('/poi-windows', [\App\Http\Controllers\ProofOfInvestmentController::class, 'storeWindow']);
    Route::get('/proof-of-investments/mine/{financialYear}', [\App\Http\Controllers\ProofOfInvestmentController::class, 'mine']);
    Route::post('/proof-of-investments/mine/{financialYear}/documents/{section}', [\App\Http\Controllers\ProofOfInvestmentController::class, 'uploadDocument']);
    Route::delete('/proof-of-investments/documents/{documentId}', [\App\Http\Controllers\ProofOfInvestmentController::class, 'deleteDocument']);
    Route::get('/proof-of-investments/documents/{documentId}/download', [\App\Http\Controllers\ProofOfInvestmentController::class, 'downloadDocument']);
    Route::get('/proof-of-investments/pending/{financialYear}', [\App\Http\Controllers\ProofOfInvestmentController::class, 'pending']);
    Route::get('/proof-of-investments/employee/{employeeId}', [\App\Http\Controllers\ProofOfInvestmentController::class, 'forEmployee']);
    Route::put('/proof-of-investments/{id}', [\App\Http\Controllers\ProofOfInvestmentController::class, 'setApprovedAmounts']);
    Route::post('/proof-of-investments/{id}/consider-for-it', [\App\Http\Controllers\ProofOfInvestmentController::class, 'considerForIt']);
    Route::post('/proof-of-investments/{financialYear}/approve-all-and-consider', [\App\Http\Controllers\ProofOfInvestmentController::class, 'approveAllAndConsider']);

    // Salary revisions (proposed by HR/manager, resolved via /approvals/resolve type=SalaryRevision)
    Route::get('/salary-revisions', [\App\Http\Controllers\SalaryRevisionController::class, 'index']);
    Route::post('/salary-revisions', [\App\Http\Controllers\SalaryRevisionController::class, 'store']);
    Route::get('/salary-revisions/pending', [\App\Http\Controllers\SalaryRevisionController::class, 'pending']);
    Route::post('/salary-revisions/bulk-resolve', [\App\Http\Controllers\SalaryRevisionController::class, 'bulkResolve'])->middleware('throttle:30,1,post-salary-revisions-bulk-resolve');

    // Salary Management sheet (Payroll Portal): one row per employee for a month; edits become Pending revisions
    Route::get('/salary-management/sheet', [\App\Http\Controllers\SalaryManagementController::class, 'sheet']);
    Route::get('/salary-management/export', [\App\Http\Controllers\SalaryManagementController::class, 'export'])->middleware('throttle:20,1,get-salary-management-export');
    Route::post('/salary-management/bulk', [\App\Http\Controllers\SalaryManagementController::class, 'bulk'])->middleware('throttle:30,1,post-salary-management-bulk');
    Route::post('/salary-management/import', [\App\Http\Controllers\SalaryManagementController::class, 'import'])->middleware('throttle:10,1,post-salary-management-import');
    Route::get('/salary-management/employee/{id}', [\App\Http\Controllers\SalaryManagementController::class, 'employee'])->whereNumber('id');

    // Form 16 — Part B computation + TRACES Part A merge (see Form16Controller docblock)
    Route::get('/form16/{financialYear}', [\App\Http\Controllers\Form16Controller::class, 'index']);
    Route::post('/form16/{financialYear}/upload-part-a', [\App\Http\Controllers\Form16Controller::class, 'uploadPartAZip']);
    Route::post('/form16/{employeeId}/{financialYear}/generate', [\App\Http\Controllers\Form16Controller::class, 'generate']);
    Route::get('/form16/{employeeId}/{financialYear}/download', [\App\Http\Controllers\Form16Controller::class, 'download']);
    Route::get('/form16/{financialYear}/export-24q', [\App\Http\Controllers\Form16Controller::class, 'export24QData']);
    Route::post('/form16/{financialYear}/request', [\App\Http\Controllers\Form16Controller::class, 'request']);
    Route::post('/form16/{employeeId}/{financialYear}/publish', [\App\Http\Controllers\Form16Controller::class, 'publish']);
    Route::post('/form16/{financialYear}/publish-all', [\App\Http\Controllers\Form16Controller::class, 'publishAll']);

    // Taxes & Forms — TDS Liabilities (auto-generated on run approval), Challans, Form 24Q
    Route::get('/tds-liabilities', [\App\Http\Controllers\TdsLiabilityController::class, 'index']);
    Route::get('/tds-liabilities/{id}', [\App\Http\Controllers\TdsLiabilityController::class, 'show']);
    Route::get('/challans', [\App\Http\Controllers\ChallanController::class, 'index']);
    Route::post('/challans', [\App\Http\Controllers\ChallanController::class, 'store']);
    Route::post('/challans/{id}/associate', [\App\Http\Controllers\ChallanController::class, 'associate']);
    Route::delete('/challan-allocations/{id}', [\App\Http\Controllers\ChallanController::class, 'dissociate']);
    Route::get('/form-24q/{financialYear}/{quarter}/exceptions', [\App\Http\Controllers\Form24QController::class, 'exceptions']);
    Route::get('/form-24q/{financialYear}/{quarter}/export', [\App\Http\Controllers\Form24QController::class, 'export']);

    // Tax slab configs (Settings → Payroll → Taxes — admin-editable, see TaxSlabConfig)
    Route::get('/tax-slab-configs', [\App\Http\Controllers\TaxSlabConfigController::class, 'index']);
    Route::post('/tax-slab-configs', [\App\Http\Controllers\TaxSlabConfigController::class, 'store']);
    Route::put('/tax-slab-configs/{id}', [\App\Http\Controllers\TaxSlabConfigController::class, 'update']);

    // Salary component template (flat/percentage/remainder rows PayrollService applies to every employee)
    Route::get('/salary-components', [\App\Http\Controllers\SalaryComponentController::class, 'index']);
    Route::post('/salary-components', [\App\Http\Controllers\SalaryComponentController::class, 'store']);
    Route::put('/salary-components/{id}', [\App\Http\Controllers\SalaryComponentController::class, 'update']);
    Route::delete('/salary-components/{id}', [\App\Http\Controllers\SalaryComponentController::class, 'destroy']);
    Route::post('/salary-components/reorder', [\App\Http\Controllers\SalaryComponentController::class, 'reorder']);

    // Reimbursement types (admin-configured catalog) + employee claim submission
    Route::get('/reimbursement-types', [\App\Http\Controllers\ReimbursementTypeController::class, 'index']);
    Route::post('/reimbursement-types', [\App\Http\Controllers\ReimbursementTypeController::class, 'store']);
    Route::put('/reimbursement-types/{id}', [\App\Http\Controllers\ReimbursementTypeController::class, 'update']);
    Route::delete('/reimbursement-types/{id}', [\App\Http\Controllers\ReimbursementTypeController::class, 'destroy']);
    Route::post('/reimbursements', [\App\Http\Controllers\ReimbursementController::class, 'store']);
    Route::get('/reimbursements/mine', [\App\Http\Controllers\ReimbursementController::class, 'mine']);
    Route::get('/reimbursements/{id}/receipt', [\App\Http\Controllers\ReimbursementController::class, 'downloadReceipt']);
});
