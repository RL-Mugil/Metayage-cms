<?php

namespace Tests\Feature;

use App\Mail\NotificationCopyMail;
use App\Models\User;
use App\Services\NotificationDelivery;
use App\Support\Notifier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class NotificationPreferencesTest extends TestCase
{
    use RefreshDatabase;

    private function person(array $prefs = [], string $tz = 'Asia/Kolkata'): User
    {
        static $n = 0;
        $n++;

        return User::create(['name' => "Person {$n}", 'email' => "person{$n}@example.com", 'password' => bcrypt('password'),
            'role' => 'partner', 'status' => 'Active', 'timezone' => $tz, 'notification_prefs' => $prefs]);
    }

    public function test_default_choice_is_plain_in_app_delivery(): void
    {
        $plan = NotificationDelivery::plan(['email' => 'a@example.com', 'status' => 'Active', 'timezone' => 'Asia/Kolkata', 'notification_prefs' => null], 'payments');

        $this->assertSame(['read' => false, 'alert' => true, 'email' => false, 'defer_until' => null], $plan);
    }

    public function test_each_channel_maps_to_the_right_delivery(): void
    {
        $user = fn (string $c) => ['email' => 'a@example.com', 'status' => 'Active', 'notification_prefs' => ['channels' => ['payments' => $c]]];

        $this->assertTrue(NotificationDelivery::plan($user('off'), 'payments')['read']);
        $this->assertFalse(NotificationDelivery::plan($user('off'), 'payments')['alert']);
        $this->assertTrue(NotificationDelivery::plan($user('email'), 'payments')['email']);
        $this->assertTrue(NotificationDelivery::plan($user('email'), 'payments')['read']);
        $both = NotificationDelivery::plan($user('both'), 'payments');
        $this->assertTrue($both['alert'] && $both['email'] && ! $both['read']);
        $digest = NotificationDelivery::plan($user('digest'), 'payments');
        $this->assertFalse($digest['alert'] || $digest['email'] || $digest['read']);
    }

    public function test_system_notifications_use_the_everything_else_setting(): void
    {
        $plan = NotificationDelivery::plan(['email' => 'a@example.com', 'status' => 'Active', 'notification_prefs' => ['channels' => ['other' => 'off']]], 'system');

        $this->assertTrue($plan['read']);
        $this->assertFalse($plan['alert']);
    }

    public function test_overnight_quiet_hours_are_evaluated_in_the_persons_timezone(): void
    {
        $prefs = ['quiet_hours' => ['enabled' => true, 'start' => '21:00', 'end' => '07:00']];
        // 18:00 UTC is 23:30 in Kolkata: inside the window, which ends at 07:00 Kolkata = 01:30 UTC the next day.
        $now = CarbonImmutable::parse('2027-01-10 18:00:00', 'UTC');
        $until = NotificationDelivery::quietUntil($prefs, 'Asia/Kolkata', $now);

        $this->assertNotNull($until);
        $this->assertSame('2027-01-11 01:30:00', $until->utc()->format('Y-m-d H:i:s'));

        // 06:00 UTC is 11:30 in Kolkata: outside the window.
        $this->assertNull(NotificationDelivery::quietUntil($prefs, 'Asia/Kolkata', CarbonImmutable::parse('2027-01-10 06:00:00', 'UTC')));
        // Early-morning side of the window: 00:30 UTC = 06:00 Kolkata, still quiet until 07:00 Kolkata = 01:30 UTC.
        $early = NotificationDelivery::quietUntil($prefs, 'Asia/Kolkata', CarbonImmutable::parse('2027-01-10 00:30:00', 'UTC'));
        $this->assertSame('2027-01-10 01:30:00', $early->utc()->format('Y-m-d H:i:s'));
    }

    public function test_quiet_hours_off_or_urgent_never_defer(): void
    {
        $now = CarbonImmutable::parse('2027-01-10 18:00:00', 'UTC');
        $on = ['email' => 'a@example.com', 'status' => 'Active', 'timezone' => 'Asia/Kolkata',
            'notification_prefs' => ['quiet_hours' => ['enabled' => true, 'start' => '21:00', 'end' => '07:00']]];

        $this->assertNotNull(NotificationDelivery::plan($on, 'tasks', false, $now)['defer_until']);
        $this->assertNull(NotificationDelivery::plan($on, 'tasks', true, $now)['defer_until']);
        $on['notification_prefs']['quiet_hours']['enabled'] = false;
        $this->assertNull(NotificationDelivery::plan($on, 'tasks', false, $now)['defer_until']);
    }

    public function test_push_writes_a_read_row_and_no_alert_for_off(): void
    {
        Event::fake();
        Queue::fake();
        $user = $this->person(['channels' => ['payments' => 'off']]);

        Notifier::push($user->id, 'payment', 'Payment received', 'INR 100', '/financial');

        $row = DB::table('ip_notifications')->where('user_id', $user->id)->first();
        $this->assertNotNull($row);
        $this->assertNotNull($row->read_at);
        Event::assertNotDispatched(\App\Events\NotificationBroadcast::class);
    }

    public function test_push_sends_an_email_copy_for_email_channel(): void
    {
        Event::fake();
        Queue::fake();
        Mail::fake();
        $user = $this->person(['channels' => ['payments' => 'both']]);

        Notifier::push($user->id, 'payment', 'Payment received', 'INR 100', '/financial');

        Mail::assertSent(NotificationCopyMail::class, fn ($m) => $m->hasTo($user->email));
        Event::assertDispatched(\App\Events\NotificationBroadcast::class);
    }

    public function test_quiet_hours_hold_the_alert_but_not_the_row_and_urgent_bypasses(): void
    {
        Event::fake();
        Queue::fake();
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2027-01-10 18:00:00', 'UTC'));   // 23:30 in Kolkata
        $user = $this->person(['channels' => ['tasks' => 'both'], 'quiet_hours' => ['enabled' => true, 'start' => '21:00', 'end' => '07:00']]);

        Notifier::push($user->id, 'task_assigned', 'New task', 'Draft the spec', '/tasks');

        $held = DB::table('ip_notifications')->where('user_id', $user->id)->first();
        $this->assertNotNull($held->deliver_after);
        $this->assertSame('both', $held->pending_delivery);
        Event::assertNotDispatched(\App\Events\NotificationBroadcast::class);
        Mail::assertNothingSent();

        Notifier::push($user->id, 'docket_deadline', 'Statutory deadline due today', 'Respond to FER', '/projects/1', ['urgent' => true]);
        Event::assertDispatched(\App\Events\NotificationBroadcast::class);
        $this->assertSame(1, DB::table('ip_notifications')->where('user_id', $user->id)->whereNull('deliver_after')->count());
    }

    public function test_release_command_delivers_held_notifications_once_the_window_ends(): void
    {
        Event::fake();
        Queue::fake();
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2027-01-10 18:00:00', 'UTC'));
        $user = $this->person(['channels' => ['tasks' => 'both'], 'quiet_hours' => ['enabled' => true, 'start' => '21:00', 'end' => '07:00']]);
        Notifier::push($user->id, 'task_assigned', 'New task', 'Draft the spec', '/tasks');

        $this->artisan('notifications:release-deferred')->assertSuccessful();
        Event::assertNotDispatched(\App\Events\NotificationBroadcast::class);   // still quiet

        $this->travelTo(CarbonImmutable::parse('2027-01-11 02:00:00', 'UTC'));    // 07:30 in Kolkata
        $this->artisan('notifications:release-deferred')->assertSuccessful();

        Event::assertDispatched(\App\Events\NotificationBroadcast::class);
        Mail::assertSent(NotificationCopyMail::class);
        $this->assertNull(DB::table('ip_notifications')->where('user_id', $user->id)->value('deliver_after'));

        // A second run does not send it again.
        $this->artisan('notifications:release-deferred')->assertSuccessful();
        Mail::assertSent(NotificationCopyMail::class, 1);
    }

    public function test_settings_endpoint_saves_quiet_hours_and_digest_choice(): void
    {
        $user = $this->person();

        $this->actingAs($user)->putJson('/api/settings/notification-channels', [
            'channels' => ['payments' => 'digest'],
            'quiet_hours' => ['enabled' => true, 'start' => '22:00', 'end' => '06:30'],
        ])->assertOk()
            ->assertJsonPath('channels.payments', 'digest')
            ->assertJsonPath('quiet_hours.start', '22:00');

        $this->assertSame('06:30', $user->fresh()->notification_prefs['quiet_hours']['end']);
        $this->actingAs($user)->putJson('/api/settings/notification-channels', ['quiet_hours' => ['start' => '25:99']])->assertStatus(422);
    }
}
