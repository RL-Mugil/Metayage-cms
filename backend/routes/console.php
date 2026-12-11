<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Send deadline reminder notifications every day at 9:00 AM
Schedule::command('reminders:send-deadlines')->dailyAt('09:00');

// Statutory docket deadline escalation (60/30/7/1/0 days + overdue) — daily at 8:30 AM
Schedule::command('docket:notify-deadlines')->dailyAt('08:30');

// User-configurable DocketTrak-style email reports; the command applies each
// profile's timezone, frequency and idempotency period itself.
Schedule::command('reminders:send-docket-digests')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

// Portal-login rollup must run before the 04:45 audit-log prune, which keeps only 7 days.
Schedule::command('analytics:client-health --rollup-only')->dailyAt('04:15')->timezone('Asia/Kolkata')->withoutOverlapping(30)->onOneServer();
Schedule::command('analytics:collections-forecast')->dailyAt('05:00')->timezone('Asia/Kolkata')->withoutOverlapping(30)->onOneServer();
Schedule::command('analytics:client-health')->dailyAt('05:10')->timezone('Asia/Kolkata')->withoutOverlapping(30)->onOneServer();

// Nightly analytics window (after the 04:45 prune): benchmarks from the firm's own stage history.
Schedule::command('analytics:turnaround')->dailyAt('04:50')->timezone('Asia/Kolkata')->withoutOverlapping(30)->onOneServer();

// Learn who has handled what from past matters (suggested levels only; set levels are never overwritten).
Schedule::command('skills:sync --derive')->dailyAt('05:20')->timezone('Asia/Kolkata')->withoutOverlapping(30)->onOneServer();

// Forecast workload against available hours (after the skills job at 05:20).
Schedule::command('analytics:capacity-forecast')->dailyAt('05:30')->timezone('Asia/Kolkata')->withoutOverlapping(30)->onOneServer();

// Draft proactive client messages from the docket; staff review them before anything is sent.
Schedule::command('tips:generate')->dailyAt('07:30')->timezone('Asia/Kolkata')->withoutOverlapping()->onOneServer();

// Alerts and email copies held back by someone's quiet hours go out when the window ends.
Schedule::command('notifications:release-deferred')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

// Keep the compliance read model aligned with projects, statutory docket rules,
// patent lifecycle deadlines, trademark matters, and renewal schedules.
Schedule::command('renewals:sync-calendars')->dailyAt('04:40')->timezone('Asia/Kolkata')->withoutOverlapping(30)->onOneServer();
// USD to INR rate for export quotes and invoices: after the Indian reference rate is out, and again after the ECB one.
Schedule::command('fx:fetch')->weekdays()->dailyAt('13:45')->timezone('Asia/Kolkata')->withoutOverlapping(10)->onOneServer();
Schedule::command('fx:fetch')->weekdays()->dailyAt('21:00')->timezone('Asia/Kolkata')->withoutOverlapping(10)->onOneServer();
Schedule::command('epo:sync')->dailyAt('08:00')->timezone('Asia/Kolkata')->withoutOverlapping(60)->onOneServer();
Schedule::command('epo:sync')->dailyAt('16:00')->timezone('Asia/Kolkata')->withoutOverlapping(60)->onOneServer();
Schedule::command('compliance:sync')->hourly()->withoutOverlapping()->onOneServer();

// Pull Google Task completions back into IPFlow every 15 minutes. Guarded against
// overlap since it makes a Google API call per connected user — a slow/rate-limited
// run could otherwise still be going when the next tick starts, double-processing
// completions.
Schedule::command('google:sync-completions')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();

// Morning allowance: 1,800 reads; reserve 100 manual reads and 100 quote writes until 23:00.
Schedule::command('zoho:sync --scheduled')->dailyAt('03:00')->timezone('Asia/Kolkata')->withoutOverlapping(120)->onOneServer();
// Offset by 2 minutes so the poll never starts in the same second as the 03:00 nightly sync.
// The minute % 10 estimates/invoices alternation in PollZohoBooks is preserved (2 -> estimates, 7 -> invoices).
Schedule::command('zoho:poll')->cron('2-59/5 * * * *')->timezone('Asia/Kolkata')->withoutOverlapping(4)->onOneServer();
// Deleted-in-Zoho invoices never show up in the modified-records poll; compare the full lists hourly (about 7 calls from the nightly allowance).
Schedule::command('zoho:reconcile-deleted')->hourlyAt(17)->timezone('Asia/Kolkata')->withoutOverlapping(30)->onOneServer();
// Customer payments and credit notes against Zoho's lists (a few list calls plus capped detail reads).
// Payment reminders drafted each morning for the Client Managers / Accounts to review and send.
Schedule::command('collections:prepare')->dailyAt('08:00')->timezone('Asia/Kolkata')->withoutOverlapping(30)->onOneServer();
// Nightly: every client ledger against Zoho Books; Accounts is told when any differ.
Schedule::command('finance:ledger-vs-zoho --alert')->dailyAt('04:00')->timezone('Asia/Kolkata')->withoutOverlapping(30)->onOneServer();
Schedule::command('zoho:reconcile-payments')->dailyAt('02:30')->timezone('Asia/Kolkata')->withoutOverlapping(30)->onOneServer();
Schedule::command('zoho:sync --evening')->cron('*/5 23 * * *')->timezone('Asia/Kolkata')->withoutOverlapping(65)->onOneServer();

// Operational monitoring: a heartbeat so the morning report can tell the scheduler is alive, a sweep that marks quiet problems
// as recovered (and emails a recovery notice only for problems that were already reported), and the ONE daily health report.
Schedule::call(fn () => \Illuminate\Support\Facades\Cache::put('ops:scheduler:beat', now()->timestamp, 900))->everyMinute()->name('ops-heartbeat');
Schedule::command('ops:collect-metrics')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('ops:incidents-sweep')->everyTenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('ops:daily-report')->dailyAt('06:00')->timezone('Asia/Kolkata')->withoutOverlapping()->onOneServer();

// Monday digest for partners and managers; does nothing until a super admin turns it on.
Schedule::command('digest:weekly')->weeklyOn(1, '09:00')->timezone('Asia/Kolkata')->withoutOverlapping()->onOneServer();

// Remove article images that no article references any more (stray uploads older than an hour).

Schedule::command('cpi:prune-images')->dailyAt('04:30')->timezone('Asia/Kolkata')->onOneServer();

// Retention: operational data older than 7 days (logs, read notifications, job records, expired tokens, temp files).
// Audit logs and business records are never touched.
Schedule::command('ops:prune-operational --days=7')->dailyAt('04:45')->timezone('Asia/Kolkata')->withoutOverlapping()->onOneServer();
