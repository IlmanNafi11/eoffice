<?php

namespace Tests\Feature\Wfh;

use App\Domains\Wfh\Models\WfhReport;
use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use App\Notifications\WfhReminderNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WfhRemindEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);

        // Freeze to Monday 10:00 WIB — a weekday, before the cron start time,
        // so every test proves the endpoint is independent of the cron window.
        Carbon::setTestNow(Carbon::parse('2026-11-30 10:00:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function actingAsAdmin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        return $admin;
    }

    public function test_remind_sends_mail_and_writes_audit_rows(): void
    {
        $admin = $this->actingAsAdmin();
        $first = User::factory()->create();
        $second = User::factory()->create();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$first->id, $second->id]])
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.sent', 2);

        Notification::assertSentTo($first, WfhReminderNotification::class);
        Notification::assertSentTo($second, WfhReminderNotification::class);

        $this->assertDatabaseCount('wfh_reminder_sends', 2);
        $this->assertDatabaseHas('wfh_reminder_sends', [
            'user_id' => $first->id,
            'report_date' => '2026-11-30',
            'sent_by' => $admin->id,
        ]);
        $this->assertDatabaseHas('wfh_reminder_sends', [
            'user_id' => $second->id,
            'report_date' => '2026-11-30',
            'sent_by' => $admin->id,
        ]);
    }

    public function test_remind_rejects_user_who_already_submitted(): void
    {
        $this->actingAsAdmin();
        $belumLapor = User::factory()->create();
        $submitted = User::factory()->create();
        WfhReport::factory()->pending()->create([
            'user_id' => $submitted->id,
            'report_date' => '2026-11-30',
        ]);
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$belumLapor->id, $submitted->id]])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        // All-or-nothing: nobody gets mail, nothing is audited.
        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_sends', 0);
    }

    public function test_remind_rejects_user_outside_actor_scope(): void
    {
        $fieldA = Field::factory()->create();
        $teamA = Team::factory()->create(['field_id' => $fieldA->id]);
        $kb = User::factory()->create(['team_id' => $teamA->id]);
        $kb->assignRole('kepala_bidang');
        $fieldA->update(['head_id' => $kb->id]);

        $fieldB = Field::factory()->create();
        $teamB = Team::factory()->create(['field_id' => $fieldB->id]);
        $target = User::factory()->create(['team_id' => $teamB->id]);

        Sanctum::actingAs($kb);
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$target->id]])
            ->assertStatus(403)
            ->assertJsonPath('success', false);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_sends', 0);
    }

    public function test_remind_rejects_inactive_user(): void
    {
        $this->actingAsAdmin();
        $inactive = User::factory()->create(['is_active' => false]);
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$inactive->id]])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_sends', 0);
    }

    public function test_remind_validates_payload(): void
    {
        $this->actingAsAdmin();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => []])
            ->assertStatus(422);
        $this->postJson('/api/admin/wfh/remind', ['user_ids' => range(1, 101)])
            ->assertStatus(422);
        $this->postJson('/api/admin/wfh/remind', ['user_ids' => ['abc']])
            ->assertStatus(422);

        Notification::assertNothingSent();
    }

    public function test_remind_defaults_date_to_today(): void
    {
        $admin = $this->actingAsAdmin();
        $user = User::factory()->create();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$user->id]])
            ->assertStatus(200)
            ->assertJsonPath('data.sent', 1);

        $this->assertDatabaseHas('wfh_reminder_sends', [
            'user_id' => $user->id,
            'report_date' => '2026-11-30',
            'sent_by' => $admin->id,
        ]);

        // Mail is reason-free: it names the report date, never attendance.
        Notification::assertSentTo($user, WfhReminderNotification::class,
            function (WfhReminderNotification $notification, array $channels) use ($user) {
                $body = $notification->toMail($user)->render();

                return str_contains($body, '30-11-2026')
                    && ! str_contains($body, 'absensi');
            });
    }

    public function test_remind_works_outside_cron_window(): void
    {
        // Sunday 08:00 — the cron would skip (non-allowed day, before start
        // time); the endpoint must not carry those guards.
        Carbon::setTestNow(Carbon::parse('2026-11-29 08:00:00', 'Asia/Jakarta'));

        $this->actingAsAdmin();
        $user = User::factory()->create();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', ['user_ids' => [$user->id]])
            ->assertStatus(200)
            ->assertJsonPath('data.sent', 1);

        Notification::assertSentTo($user, WfhReminderNotification::class);
        $this->assertDatabaseHas('wfh_reminder_sends', [
            'user_id' => $user->id,
            'report_date' => '2026-11-29',
        ]);
    }

    public function test_remind_rejects_non_ymd_date_with_validation_error(): void
    {
        // Regression (ship closeout B1): `date` used to pass the loose `date`
        // rule, then the raw string hit a PostgreSQL date column via insert()
        // (bypasses casts) and raised a 500 instead of a 422.
        $this->actingAsAdmin();
        $user = User::factory()->create();
        Notification::fake();

        $this->postJson('/api/admin/wfh/remind', [
            'user_ids' => [$user->id],
            'date' => '30-11-2026',
        ])->assertStatus(422);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('wfh_reminder_sends', 0);
    }
}
