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

        // `date` is bounded to today (ship review #39 security Medium): the
        // per-recipient cap is (user_id, report_date)-scoped, so without an
        // upper bound a superior could drip one reminder per distinct future
        // date into the same inbox forever. `user_ids.*` carries the same
        // int4 bound as every other id input in the monitoring surface, so
        // an out-of-range id cannot reach PostgreSQL as a 22003.
        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'min:1', 'max:100'],
            'user_ids.*' => ['integer', 'min:1', 'max:2147483647', 'distinct'],
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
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
        // Eligibility runs INSIDE the audit transaction (ship review #33
        // H2): checked outside, a user submitting their report between the
        // check and the commit still received a "you have not submitted"
        // email. READ COMMITTED keeps two statements on separate snapshots,
        // so this NARROWS that race window to the transaction duration; it
        // does not close it (ship review #35) — the same residual window
        // the cron command accepts. The unique (user_id, report_date) index
        // also acts as the per-recipient frequency control (ship review
        // #33 H1): the per-actor rate limiter bounds the actor's requests,
        // not a victim's inbox.
        $now = now();

        try {
            // Audit before queueing: a failed insert must never leave sent
            // mail without its compliance row. The inverse (queue dispatch
            // failure after the insert) leaves an over-recorded row; the
            // rows stay when dispatch itself throws — a job that later fails
            // on the worker is accepted over-recording for this compliance
            // table (pinned by test_dispatch_failure_after_commit_keeps_audit_rows).
            $result = DB::transaction(function () use ($requestedIds, $date, $teamId, $fieldId, $request, $now): array {
                $eligibleIds = collect($this->wfhRepository->getRemindableUsersByIds($date, $requestedIds, $teamId, $fieldId))
                    ->pluck('id')
                    ->all();

                // All-or-nothing: one bad id sends nothing, so a stale board
                // row can never produce a partial reminder batch. Ship
                // review #37: every rejection — out of scope, inactive,
                // already submitted, nonexistent/soft-deleted — answers the
                // SAME 422 with ONE generic message, so no branch tells the
                // caller whether an id exists or what state it is in (the
                // old per-reason split was a user-id state oracle). The
                // board the actor loaded already shows who is remindable; a
                // stale selection just needs a reload.
                $outside = array_values(array_diff($requestedIds, $eligibleIds));
                if ($outside !== []) {
                    return ['rejection' => ApiResponse::fail(
                        'Beberapa pengguna tidak dapat diingatkan. Muat ulang papan monitoring.',
                        422,
                    )];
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
                // trips the unique (user_id, report_date) index. The insert
                // returns ON CONFLICT DO NOTHING RETURNING user_id, so the
                // loser of the race is skipped and only the rows THIS
                // request wrote become the sent set — a winner's committed
                // row must never be re-mailed by the loser (ship #35 High).
                // This also drops the previous per-id existence re-query,
                // which folded a concurrent winner back into `sent`.
                $sentIds = $this->wfhRepository->insertOrIgnoreReminderSends(
                    array_map(fn (int $id) => [
                        'user_id' => $id,
                        'report_date' => $date,
                        'sent_by' => $request->user()->id,
                        'sent_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ], $freshIds),
                );

                return ['sent' => $sentIds];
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
}
