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
        $eligibleIds = collect($this->wfhRepository->getRemindableUsersByIds($date, $requestedIds, $teamId, $fieldId))
            ->pluck('id')
            ->all();

        // All-or-nothing: one bad id sends nothing, so a stale board row can
        // never produce a partial reminder batch.
        $outside = array_values(array_diff($requestedIds, $eligibleIds));
        if ($outside !== []) {
            return $this->rejectionFor($outside, $requestedIds, $teamId, $fieldId);
        }

        $users = User::whereIn('id', $requestedIds)->get();
        $now = now();

        try {
            // Audit before queueing: a failed insert must never leave sent
            // mail without its compliance row. The inverse (queue dispatch
            // failure after the insert) leaves an over-recorded row; the
            // transaction below removes the rows when dispatch itself throws
            // — a job that later fails on the worker is accepted over-
            // recording for this compliance table.
            DB::transaction(function () use ($requestedIds, $date, $request, $now, $users): void {
                WfhReminderSend::insert(collect($requestedIds)->map(fn (int $id) => [
                    'user_id' => $id,
                    'report_date' => $date,
                    'sent_by' => $request->user()->id,
                    'sent_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());

                // Queued: WfhReminderNotification is ShouldQueue.
                Notification::send($users, new WfhReminderNotification(
                    currentTime: $now->format('H:i'),
                    currentDate: $now->format('d-m-Y'),
                    reportDate: Carbon::parse($date)->format('d-m-Y'),
                ));
            });
        } catch (Throwable $e) {
            report($e);

            return ApiResponse::fail('Pengingat gagal dikirim. Coba lagi nanti.', 500);
        }

        return ApiResponse::ok(['sent' => count($requestedIds)]);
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
