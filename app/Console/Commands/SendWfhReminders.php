<?php

namespace App\Console\Commands;

use App\Domains\Wfh\Models\WfhReminderDispatch;
use App\Domains\Wfh\Repositories\WfhRepositoryInterface;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\WfhReminderNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class SendWfhReminders extends Command
{
    protected $signature = 'wfh:send-reminders';

    protected $description = 'Send WFH reminder emails to users who have not checked in nor submitted a report today';

    public function __construct(
        private WfhRepositoryInterface $wfhRepository,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $today = now()->toDateString();

        // 1. Skip weekend / non-allowed days
        $allowedDays = Setting::get('wfh_allowed_days', [1, 2, 3, 4, 5]);
        if (! in_array(now()->dayOfWeekIso, $allowedDays)) {
            $this->info('Hari ini bukan hari WFH. Lewati.');

            return Command::SUCCESS;
        }

        // 2. Skip if before configured start time
        $startTime = Setting::get('wfh_notify_start_time', '15:00');
        if (now()->format('H:i') < $startTime) {
            $this->info("Belum waktunya notify ($startTime). Lewati.");

            return Command::SUCCESS;
        }

        // 3. Claim today's dispatch slot ATOMICALLY (ship review #35 Low,
        // #36 Medium). The claim IS the idempotency guard: the unique
        // `dispatch_date` index makes exactly one worker win, at any scale
        // and on any cache driver (the previous Cache::lock was host-local
        // and expired mid-run on a slow send). A loser inserts nothing and
        // skips without mailing the audience a second time.
        //
        // At-least-once on failure: if the send throws, the claim is
        // released so the next tick retries the whole audience (pinned by
        // test_retry_after_failed_send_reminds_the_audience, now on the
        // claim). `dispatched_at` doubles as the claim token: the release
        // matches on it, so it can only delete the row this run created.
        $sentAt = $this->claimDispatch($today, now());
        if ($sentAt === null) {
            $this->info('Notifikasi sudah dikirim hari ini. Lewati.');

            return Command::SUCCESS;
        }

        try {
            $this->sendFor($today);
        } catch (\Throwable $e) {
            WfhReminderDispatch::where('dispatch_date', $today)
                ->where('dispatched_at', $sentAt)
                ->delete();

            throw $e;
        }

        return Command::SUCCESS;
    }

    /**
     * Insert-only claim of today's dispatch slot (ON CONFLICT DO NOTHING
     * RETURNING). Returns the row's `dispatched_at`, or null when another
     * run already owns the slot. The row is written BEFORE the send so the
     * unique index — not a cache lock — is the single-flight primitive.
     */
    private function claimDispatch(string $today, \DateTimeInterface $startedAt): ?string
    {
        $query = WfhReminderDispatch::query()->getQuery();
        $sql = DB::getQueryGrammar()->compileInsert($query, [[
            'dispatch_date' => $today,
            'dispatched_at' => $startedAt,
            'created_at' => $startedAt,
            'updated_at' => $startedAt,
        ]]).' on conflict (dispatch_date) do nothing returning dispatched_at';

        $row = DB::selectOne($sql, [$today, $startedAt, $startedAt, $startedAt]);

        return $row === null ? null : (string) $row->dispatched_at;
    }

    private function sendFor(string $today): void
    {
        // 4. Audience = "belum lapor" (no submitted report). Attendance is
        // informational only — a user who checked in but never submitted is
        // still reminded, matching the monitoring board's semantics.
        $noReportIds = collect($this->wfhRepository->getUsersWithoutReport($today))->pluck('id');

        // The claim row already exists (written before the send), so an
        // empty audience simply closes the day — rerunning must never
        // resend. A send failure deletes the claim above, leaving no row so
        // the next run retries the whole audience. A partial worker failure
        // after queueing is accepted over-recording for this table, same
        // trade-off as the remind endpoint.
        if ($noReportIds->isEmpty()) {
            $this->info('Tidak ada user yang perlu diingatkan.');

            return;
        }

        $users = User::whereIn('id', $noReportIds)->get();
        $count = $users->count();

        $now = now();
        // No reportDate argument: the cron's date IS today, so the
        // notification's currentDate fallback is the exercised path (the
        // endpoint passes the board date explicitly).
        Notification::send($users, new WfhReminderNotification(
            currentTime: $now->format('H:i'),
            currentDate: $now->format('d-m-Y'),
        ));
        $this->info("Notifikasi dikirim ke {$count} user.");
    }
}
