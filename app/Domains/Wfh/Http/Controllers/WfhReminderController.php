<?php

namespace App\Domains\Wfh\Http\Controllers;

use App\Domains\Wfh\Http\Controllers\Concerns\ResolvesMonitoringScope;
use App\Domains\Wfh\Models\WfhReminderSend;
use App\Domains\Wfh\Repositories\WfhRepositoryInterface;
use App\Models\User;
use App\Notifications\WfhReminderNotification;
use App\Support\Http\ApiResponse;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

class WfhReminderController extends Controller
{
    use AuthorizesRequests;
    use ResolvesMonitoringScope;

    public function __construct(
        private WfhRepositoryInterface $wfhRepository,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $this->authorize('wfh.monitoring.view');

        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'min:1', 'max:100'],
            'user_ids.*' => ['integer'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        // Same scope resolution as the monitoring board; no team filter —
        // the dialog picks users from the board the actor already sees.
        $resolved = $this->resolveMonitoringScope($request, withTeamFilter: false);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }
        [$date, $teamId, $fieldId] = $resolved;

        $requestedIds = array_values(array_unique(array_map(intval(...), $validated['user_ids'])));

        // Bounded selection: validate the ≤100 requested ids directly instead
        // of loading the whole scope's non-submitted roster just to diff
        // against it (ship closeout B5).
        //
        // Eligibility runs INSIDE the audit transaction (ship review #33 H2):
        // checked outside, a user submitting their report between the check
        // and the commit still received a "you have not submitted" email.
        // The unique (user_id, report_date) index also acts as the per-
        // recipient frequency control (ship review #33 H1): the per-actor
        // rate limiter bounds the actor's requests, not a victim's inbox.
        $now = now();

        try {
            // Audit before queueing: a failed insert must never leave sent
            // mail without its compliance row. The inverse (queue dispatch
            // failure after the insert) leaves an over-recorded row; the
            // rows stay when dispatch itself throws — a job that later fails
            // on the worker is accepted over-recording for this compliance
            // table (pinned by test_dispatch_failure_leaves_audit_rows).
            $result = DB::transaction(function () use ($requestedIds, $date, $teamId, $fieldId, $request, $now): array {
                $eligibleIds = collect($this->wfhRepository->getRemindableUsersByIds($date, $requestedIds, $teamId, $fieldId))
                    ->pluck('id')
                    ->all();

                // All-or-nothing: one bad id sends nothing, so a stale board
                // row can never produce a partial reminder batch.
                $outside = array_values(array_diff($requestedIds, $eligibleIds));
                if ($outside !== []) {
                    return ['rejection' => $this->rejectionFor($outside, $requestedIds, $teamId, $fieldId)];
                }

                // Per-recipient cap: a user with an audit row for this date
                // was already reminded — filter them out so a superior cannot
                // stack reminder emails on the same inbox (ship review #33
                // H1). Empty remainder → nothing to send.
                $freshIds = array_values(array_diff($requestedIds, WfhReminderSend::query()
                    ->where('report_date', $date)
                    ->whereIn('user_id', $requestedIds)
                    ->pluck('user_id')
                    ->all()));
                if ($freshIds === []) {
                    return ['sent' => []];
                }

                // Race-safe insert (ship review #34 C-1): a concurrent actor
                // passing the cap check between this query and the insert
                // trips the unique (user_id, report_date) index. insertOrIgnore
                // turns that race into a silently smaller batch — the loser
                // of the race is skipped, not a 500 — and the returned row
                // count is the source of truth for what actually got audited.
                $inserted = $this->wfhRepository->insertOrIgnoreReminderSends(collect($freshIds)->map(fn (int $id) => [
                    'user_id' => $id,
                    'report_date' => $date,
                    'sent_by' => $request->user()->id,
                    'sent_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());

                if ($inserted === 0) {
                    return ['sent' => []];
                }

                return ['sent' => collect($freshIds)
                    ->filter(fn (int $id) => WfhReminderSend::query()
                        ->where('user_id', $id)
                        ->where('report_date', $date)
                        ->exists())
                    ->values()
                    ->all()];
            });

            if (isset($result['rejection'])) {
                return $result['rejection'];
            }

            if ($result['sent'] === []) {
                return ApiResponse::ok(['sent' => 0]);
            }

            // Dispatch AFTER commit (ship review #34, security Medium): on a
            // non-database queue driver (redis/sqs) a rollback after dispatch
            // would leave orphaned queued emails with no audit rows. Sending
            // post-commit keeps the audit guarantee driver-independent; a
            // dispatch failure after commit is accepted over-recording (rows
            // stay, mail may not go out) — the compliance table errs on the
            // side of recording.
            Notification::send(User::whereIn('id', $result['sent'])->get(), new WfhReminderNotification(
                currentTime: $now->format('H:i'),
                currentDate: $now->format('d-m-Y'),
                reportDate: Carbon::parse($date)->format('d-m-Y'),
            ));
        } catch (Throwable $e) {
            report($e);

            return ApiResponse::fail('Pengingat gagal dikirim. Coba lagi nanti.', 500);
        }

        return ApiResponse::ok(['sent' => count($result['sent'])]);
    }

    /**
     * All-or-nothing guard response: classify why the requested ids are not
     * remindable, so the actor sees the actual reason instead of a generic
     * refusal. Precedence: out-of-scope → inactive → submitted. Out-of-scope
     * must be reported before account state so probing an id outside the
     * actor's scope is never distinguishable from an inactive account
     * (security review #29).
     */
    private function rejectionFor(array $outsideIds, array $requestedIds, ?int $teamId, ?int $fieldId): JsonResponse
    {
        $rejected = User::query()
            ->whereIn('id', $outsideIds)
            ->with('team:id,field_id')
            ->get(['id', 'is_active', 'team_id']);

        // Soft-deleted or nonexistent ids are excluded by the global scope:
        // detect them explicitly instead of letting them fall through to the
        // "already submitted" branch with a factually wrong message.
        if ($rejected->count() !== count($outsideIds)) {
            return ApiResponse::fail('Ada user yang tidak ditemukan.', 422);
        }

        // Same scope classification as EloquentWfhRepository::applyMonitoringScope
        // (team match, else field match, admin sees all) — evaluated through
        // the same shared primitive the eligibility query used.
        $outOfScope = $rejected->first(function (User $user) use ($teamId, $fieldId): bool {
            if ($teamId !== null) {
                return $user->team_id !== $teamId;
            }

            return $fieldId !== null && $user->team?->field_id !== $fieldId;
        });

        if ($outOfScope !== null) {
            return ApiResponse::fail('User berada di luar cakupan monitoring Anda.', 403);
        }

        if ($rejected->contains(fn (User $user) => ! $user->is_active)) {
            return ApiResponse::fail('Ada user yang tidak aktif dan tidak dapat diingatkan.', 422);
        }

        return ApiResponse::fail('Ada user yang sudah mengirimkan laporan untuk tanggal tersebut.', 422);
    }
}
