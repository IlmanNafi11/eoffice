<?php

namespace App\Console\Commands;

use App\Domains\Wfh\Repositories\WfhRepositoryInterface;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\WfhReminderNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class SendWfhReminders extends Command
{
    /**
     * How old an unfinished claim must be before another run may take it
     * over. A claim is written before the send, so a process that dies hard
     * (OOM, kill -9, deploy restart) leaves it behind with no mail out;
     * without a takeover the day would stay closed and the audience would
     * never be reminded (ship review #37 High — the pre-#36 post-send guard
     * row self-healed on a crash, the pre-send claim does not).
     *
     * The bound is the trade-off: a send that runs LONGER than this may be
     * started again by the next tick, so the window must comfortably exceed
     * a real dispatch (queue enqueue, not per-mail SMTP — QUEUE_CONNECTION
     * is `database`, so the command only enqueues). Taking a live claim
     * over costs a duplicate reminder, never a silent day.
     */
    private const CLAIM_STALE_AFTER_MINUTES = 15;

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
        // #36 Medium). The unique `dispatch_date` index — not a cache lock —
        // is the single-flight primitive: exactly one worker wins at any
        // scale and on any cache driver. The claim is written BEFORE the
        // send so a concurrent worker cannot both pass a check and mail the
        // audience twice; a stale claim from a crashed run is taken over
        // (see CLAIM_STALE_AFTER_MINUTES), a fresh one and a completed day
        // are not.
        $sentAt = $this->wfhRepository->claimDispatchDate(
            $today,
            now(),
            new \DateInterval('PT'.self::CLAIM_STALE_AFTER_MINUTES.'M'),
        );
        if ($sentAt === null) {
            $this->info('Notifikasi sudah dikirim hari ini. Lewati.');

            return Command::SUCCESS;
        }

        // The token ties release/complete to THIS run's claim: a failed
        // send deletes only our own row (the next tick retries the whole
        // audience, at-least-once); a successful one stamps `completed_at`
        // so the day never reopens.
        try {
            $this->sendFor($today);
            $this->wfhRepository->completeDispatch($today, $sentAt);
        } catch (\Throwable $e) {
            $this->wfhRepository->releaseDispatchClaim($today, $sentAt);

            throw $e;
        }

        return Command::SUCCESS;
    }

    private function sendFor(string $today): void
    {
        // 4. Audience = "belum lapor" (no submitted report). Attendance is
        // informational only — a user who checked in but never submitted is
        // still reminded, matching the monitoring board's semantics.
        $noReportIds = collect($this->wfhRepository->getUsersWithoutReport($today))->pluck('id');

        // An empty audience still completes the day (the caller stamps
        // `completed_at`), so rerunning must never resend. A send failure
        // releases the claim above, leaving the day open for a retry. A
        // partial worker failure after queueing is accepted over-recording
        // for this table, same trade-off as the remind endpoint.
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
