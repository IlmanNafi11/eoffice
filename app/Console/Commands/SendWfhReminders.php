<?php

namespace App\Console\Commands;

use App\Domains\Wfh\Models\WfhReminderDispatch;
use App\Domains\Wfh\Repositories\WfhRepositoryInterface;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\WfhReminderNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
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

        // 3. Skip if already dispatched today (idempotency). The Cache::lock
        // makes the check-and-send sequence single-flight: two workers
        // starting together can no longer both pass the exists() check and
        // mail the whole audience twice (ship review #35 Low). With CACHE_DRIVER=file
        // (current deployment) the lock is per-process; it becomes a real
        // cross-worker mutex once the cache moves to a shared store.
        if (WfhReminderDispatch::where('dispatch_date', $today)->exists()) {
            $this->info('Notifikasi sudah dikirim hari ini. Lewati.');

            return Command::SUCCESS;
        }

        $lock = Cache::lock('wfh-reminders:'.$today, 60);
        if (! $lock->get()) {
            $this->info('Pengiriman pengingat lain sedang berjalan. Lewati.');

            return Command::SUCCESS;
        }

        try {
            return $this->sendFor($today);
        } finally {
            $lock->release();
        }
    }

    private function sendFor(string $today): int
    {
        // 4. Audience = "belum lapor" (no submitted report). Attendance is
        // informational only — a user who checked in but never submitted is
        // still reminded, matching the monitoring board's semantics.
        $noReportIds = collect($this->wfhRepository->getUsersWithoutReport($today))->pluck('id');

        // The guard row is written AFTER a successful send (at-least-once
        // semantics, pinned by WfhReminderCommandTest): an empty audience
        // still closes the day — rerunning must never resend — while a send
        // failure leaves NO row so the next run retries the whole audience.
        // A partial worker failure after queueing is accepted over-recording
        // for this table, same trade-off as the remind endpoint.
        if ($noReportIds->isEmpty()) {
            $this->info('Tidak ada user yang perlu diingatkan.');
            WfhReminderDispatch::create([
                'dispatch_date' => $today,
                'dispatched_at' => now(),
            ]);

            return Command::SUCCESS;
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

        // 5. Record dispatch (idempotency guard)
        WfhReminderDispatch::create([
            'dispatch_date' => $today,
            'dispatched_at' => now(),
        ]);

        return Command::SUCCESS;
    }
}
