<?php

namespace App\Domains\Wfh\Repositories;

use App\Domains\Dashboard\Services\WorkdayWindow;
use App\Domains\Wfh\Models\WfhAttendance;
use App\Domains\Wfh\Models\WfhReminderDispatch;
use App\Domains\Wfh\Models\WfhReminderSend;
use App\Domains\Wfh\Models\WfhReport;
use App\Domains\Wfh\Models\WfhReportActivity;
use App\Exceptions\ApiException;
use App\Models\Team;
use App\Models\User;
use App\Repositories\EloquentRepository;
use App\Support\Constants\WfhReportStatus;
use App\Support\Http\Concerns\SortsLists;
use App\Support\Media\PrivateMediaPath;
use App\Support\Wfh\WfhSessions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class EloquentWfhRepository extends EloquentRepository implements WfhRepositoryInterface
{
    /** Columns a report update may set; everything else is silently dropped. */
    private const METADATA_FIELDS = ['report_date'];

    public function __construct(WfhReport $model)
    {
        parent::__construct($model);
    }

    // === Attendance ===

    /**
     * Resolve the session evidence for a (user, date) against the user's
     * ACTIVE report for that day. Rows on rejected reports are archived
     * evidence and must not block a fresh correction draft; the day-level
     * rule (one evidence per session per day) is derived from the one
     * non-rejected report per date plus one row per (report, session).
     */
    public function findAttendanceByUserAndDate(int $userId, string $date, ?string $session = null): ?WfhAttendance
    {
        $query = WfhAttendance::query()
            ->where('user_id', $userId)
            ->where('date', $date)
            ->whereHas('report', fn ($q) => $q->whereIn('status', WfhReportStatus::ACTIVE));

        if ($session) {
            $query->where('session', $session);
        }

        return $query->first();
    }

    // === Reports ===

    public function paginateReportsForUser(int $userId, int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        $query = WfhReport::withCount('activities')
            ->with(['attendances'])
            ->where('user_id', $userId);

        $this->applyDateRangeFilter($query, $filters);

        return $this->applySort($query, $filters)->paginate($perPage);
    }

    public function paginateAllReports(int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        $query = WfhReport::withCount('activities')->with(['attendances', 'user.team', 'supervisor']);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $this->applyDateRangeFilter($query, $filters);

        if (! empty($filters['team_id'])) {
            $query->whereHas('user.team', function ($q) use ($filters) {
                $q->where('id', $filters['team_id']);
            });
        }

        if (! empty($filters['field_id'])) {
            $query->whereHas('user.team', function ($q) use ($filters) {
                $q->where('field_id', $filters['field_id']);
            });
        }

        return $this->applySort($query, $filters)->paginate($perPage);
    }

    private function applyDateRangeFilter($query, array $filters): void
    {
        if (! empty($filters['date_from'])) {
            $query->where('report_date', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->where('report_date', '<=', $filters['date_to']);
        }
    }

    /**
     * Ordering plus an `id` tie-breaker so reports sharing a `report_date`
     * stay stable across pages. `safeOrder` re-checks the pair against the
     * endpoint whitelist at the SQL boundary: the repository cannot tell a
     * controller-resolved pair from raw request input, so a caller that skips
     * `resolveSort()` fails safe to the default instead of injecting a column.
     */
    private function applySort($query, array $filters)
    {
        ['sort' => $sort, 'direction' => $direction] = SortsLists::safeOrder(
            $filters,
            ['report_date', 'status'],
            'report_date',
            'desc',
        );

        return $query->orderBy($sort, $direction)->orderBy('id');
    }

    /**
     * Relations a report read needs; the same list `findReportWithRelations()`
     * used before route-model binding took over resolution. `user.team.field`
     * is included because the personal PDF export reads `$team?->field`
     * (WfhReportPdfData), which would otherwise be one lazy query per export.
     */
    private const REPORT_RELATIONS = ['activities.links', 'attendances', 'user.team.field', 'supervisor'];

    public function loadReportWithRelations(WfhReport $report): WfhReport
    {
        return $report->load(self::REPORT_RELATIONS);
    }

    public function getTeamReportData(int $teamId, string $date): array
    {
        return collect($this->teamMembersWithSelectedReport($teamId, $date))
            ->map(fn (array $pair) => [
                'name' => strtoupper($pair['member']->name),
                'nip' => $pair['member']->nip ?? '-',
                'links' => $pair['report']
                    ? $pair['report']->activities->flatMap->links->pluck('url')->filter()->values()->toArray()
                    : [],
                // Foto diambil dari laporan yang SAMA dengan tautan di atas:
                // query presensi terpisah akan membawa foto milik draf
                // anggota lain.
                'photos' => $pair['report']
                    ? $pair['report']->attendances
                        ->map(fn ($att) => ['session' => $att->session, 'photo_path' => $att->photo_path])
                        ->values()->all()
                    : [],
            ])
            ->toArray();
    }

    public function getTeamReportDetailData(int $teamId, string $date): array
    {
        return collect($this->teamMembersWithSelectedReport($teamId, $date))
            ->map(fn (array $pair) => [
                'user_id' => $pair['member']->id,
                'name' => $pair['member']->name,
                'nip' => $pair['member']->nip,
                'report_id' => $pair['report']?->id,
                'report_status' => $pair['report']?->status,
                'activities' => $pair['report']
                    ? $pair['report']->activities->map(fn ($activity) => [
                        'id' => $activity->id,
                        'start_time' => $activity->start_time?->format('H:i'),
                        'end_time' => $activity->end_time?->format('H:i'),
                        'activity' => $activity->activity,
                        'links' => $activity->links->pluck('url')->filter()->values()->all(),
                    ])->values()->all()
                    : [],
                'attendances' => $pair['report']
                    ? $pair['report']->attendances->map(fn ($attendance) => [
                        'id' => $attendance->id,
                        'session' => $attendance->session,
                        'photo_url' => PrivateMediaPath::attendanceUrl(
                            $pair['report']->id,
                            $attendance->id,
                            $attendance->photo_path,
                        ),
                    ])->values()->all()
                    : [],
            ])
            ->values()->all();
    }

    /**
     * Members of a team with the ONE personal report the PDF and the detail
     * page agree on (ship review #22: both surfaces must answer the same
     * question the same way — now enforced by construction, not copy-paste).
     *
     * Members come back name-ordered (deterministic between query plans);
     * drafts are author-private and never selected; a member with only a
     * rejected report keeps that row (surfaced as `rejected`); live reports
     * win over rejected ones, newest first (D3).
     *
     * @return array<int, array{member: User, report: WfhReport|null}>
     */
    private function teamMembersWithSelectedReport(
        int $teamId,
        string $date,
        array $reportRelations = ['activities.links', 'attendances'],
    ): array {
        $members = User::where('team_id', $teamId)->where('is_active', true)->orderBy('name')->get();

        $reports = WfhReport::with($reportRelations)
            ->where('report_date', $date)
            ->whereHas('user', fn ($q) => $q->where('team_id', $teamId))
            ->get()
            ->groupBy('user_id')
            ->map(fn ($group) => $group
                ->sortByDesc(fn ($r) => [in_array($r->status, WfhReportStatus::LIVE, true) ? 1 : 0, $r->updated_at?->timestamp ?? 0])
                ->first(fn ($r) => $r->status !== WfhReportStatus::DRAFT));

        return $members
            ->map(fn (User $member) => [
                'member' => $member,
                'report' => $reports->get($member->id),
            ])
            ->all();
    }

    /**
     * Glance-level roster for the per-team monitoring detail page: every
     * active member of the team, name-ordered, with the ONE report the
     * team-report PDF would also pick (same `teamMembersWithSelectedReport`
     * rule — live wins over rejected, drafts never selected), reduced to
     * a session list and an activity count. No photos, no URLs.
     *
     * `$team` is the row `monitoringTeamAccess` already resolved for the
     * same id: re-querying it here was a second identical SELECT, and the
     * lazy `activities.links` eager load only fed `count()` (ship review
     * #51 B4 / #52 recommended).
     */
    public function getTeamMonitoringDetail(Team $team, string $date): array
    {
        $sessionOrder = WfhSessions::configured();

        $members = collect($this->teamMembersWithSelectedReport($team->id, $date, ['activities', 'attendances']))
            ->map(fn (array $pair) => [
                'id' => $pair['member']->id,
                'name' => $pair['member']->name,
                'nip' => $pair['member']->nip,
                'report_status' => $pair['report']?->status,
                // Ordered by the configured session list, not insert order:
                // the chip order must match the attendance form. Two drift
                // cases are filtered to the configured universe, never
                // rendered on their own (the settings guard allows an EMPTY
                // list = no active sessions):
                // - a session the setting no longer lists (narrowed after
                //   old rows were written) would tie with index 0 —
                //   `array_search` false must not masquerade as "first"
                //   (ship review #53);
                // - with an empty configured list NO chip may surface, not
                //   even a legacy row written before the setting was
                //   emptied.
                // `unique()` only drops stray duplicates defensively:
                // `wfh_attendance_unique (user_id, date, session)` already
                // forbids them per report.
                'sessions' => $pair['report']
                    ? $pair['report']->attendances->pluck('session')
                        ->unique()
                        ->filter(fn (string $session): bool => in_array($session, $sessionOrder, true))
                        ->sortBy(fn (string $session): int => (int) array_search($session, $sessionOrder, true))
                        ->values()->all()
                    : [],
                'activity_count' => $pair['report']?->activities->count() ?? 0,
            ])
            ->values()
            ->all();

        return [
            'team' => [
                'id' => $team->id,
                'name' => $team->name,
                // Members ARE the team's active roster (same query), so the
                // header count can never disagree with the listed rows.
                'member_count' => count($members),
            ],
            'date' => $date,
            'members' => $members,
        ];
    }

    public function createReportWithRelations(array $reportData, array $activities, array $attendances = []): WfhReport
    {
        return DB::transaction(function () use ($reportData, $activities, $attendances) {
            $report = WfhReport::create($reportData);

            foreach ($attendances as $session => $data) {
                $this->addAttendanceToReport($report, [
                    'session' => $session,
                    'photo_path' => $data['photo_path'] ?? null,
                ]);
            }

            foreach ($activities as $index => $activity) {
                $activity['sort_order'] = $activity['sort_order'] ?? $index;
                $this->addActivityToReport($report, $activity);
            }

            return $report->fresh(['attendances', 'activities.links']);
        });
    }

    public function updateReportMetadata(WfhReport $report, array $reportData): bool
    {
        $safe = array_intersect_key($reportData, array_flip(self::METADATA_FIELDS));

        $updated = $report->update($safe);

        // Attendance ownership is the report, so a row's `date` must follow
        // its report's date — otherwise (user_id, date) lookups miss the
        // evidence and monitoring/PDF render it on the wrong day. The copy
        // path re-dates copied rows for the same reason.
        if ($updated && array_key_exists('report_date', $safe) && $report->wasChanged('report_date')) {
            $report->attendances()->update(['date' => $report->report_date->format('Y-m-d')]);
        }

        return $updated;
    }

    // === Per-row helpers ===

    public function addActivityToReport(WfhReport $report, array $data): WfhReportActivity
    {
        return DB::transaction(function () use ($report, $data) {
            $activity = $report->activities()->create([
                'start_time' => $data['start_time'] ?? null,
                'end_time' => $data['end_time'] ?? null,
                'activity' => $data['activity'],
                'sort_order' => $data['sort_order'] ?? (($report->activities()->max('sort_order') ?? -1) + 1),
            ]);

            if (! empty($data['links'])) {
                foreach ($data['links'] as $linkIndex => $link) {
                    $url = is_array($link) ? $link['url'] : $link;
                    $activity->links()->create([
                        'url' => $url,
                        'sort_order' => $linkIndex,
                    ]);
                }
            }

            return $activity->fresh('links');
        });
    }

    public function updateActivity(WfhReportActivity $activity, array $data): WfhReportActivity
    {
        return DB::transaction(function () use ($activity, $data) {
            $activity->update([
                'start_time' => $data['start_time'] ?? $activity->start_time,
                'end_time' => $data['end_time'] ?? $activity->end_time,
                'activity' => $data['activity'] ?? $activity->activity,
            ]);

            // Links id-diff
            if (array_key_exists('links', $data)) {
                $existingLinkIds = $activity->links()->pluck('id')->toArray();
                $incomingLinks = $data['links'] ?? [];

                $keepIds = [];
                foreach ($incomingLinks as $index => $link) {
                    $linkId = is_array($link) ? ($link['id'] ?? null) : null;
                    $url = is_array($link) ? $link['url'] : $link;

                    if ($linkId && in_array($linkId, $existingLinkIds)) {
                        $activity->links()->where('id', $linkId)->update([
                            'url' => $url,
                            'sort_order' => $index,
                        ]);
                        $keepIds[] = $linkId;
                    } else {
                        $newLink = $activity->links()->create([
                            'url' => $url,
                            'sort_order' => $index,
                        ]);
                        $keepIds[] = $newLink->id;
                    }
                }

                $deleteIds = array_diff($existingLinkIds, $keepIds);
                if ($deleteIds) {
                    $activity->links()->whereIn('id', $deleteIds)->delete();
                }
            }

            return $activity->fresh('links');
        });
    }

    public function deleteActivity(int $activityId): bool
    {
        $activity = WfhReportActivity::find($activityId);
        if (! $activity) {
            return false;
        }

        // ponytail: links cascade-deleted via FK on wfh_report_links.wfh_report_activity_id
        return (bool) $activity->delete();
    }

    public function reorderActivities(WfhReport $report, array $ids): void
    {
        // No-op tanpa query: validasi+pluck untuk daftar kosong mubazir
        // (ship review #4 — gerakkan early-return ke atas).
        if (empty($ids)) {
            return;
        }

        $reportActivityIds = $report->activities()->pluck('id')->toArray();

        // Reject duplicates up front: a repeated id produces duplicate WHEN
        // clauses (first wins) and silently drops the intended ordering.
        if (count($ids) !== count(array_unique($ids))) {
            throw new ApiException('Activity ids must be unique.', 422);
        }

        // Validate all ids belong to this report
        $invalid = array_diff($ids, $reportActivityIds);
        if (! empty($invalid)) {
            throw new ApiException('Some activity ids do not belong to this report.', 422);
        }

        // One statement instead of one UPDATE per id. Values come from the
        // validated $ids, so they are integers; the ids are inlined because a
        // CASE expression cannot be parameterised per-row portably.
        // Wrapped in a transaction so a concurrent reorder of the same report
        // cannot interleave (ship review #3).
        DB::transaction(function () use ($ids): void {
            $cases = [];
            foreach ($ids as $index => $id) {
                $cases[] = 'WHEN '.(int) $id.' THEN '.(int) $index;
            }

            WfhReportActivity::whereIn('id', $ids)
                ->update([
                    'sort_order' => DB::raw('CASE id '.implode(' ', $cases).' END'),
                ]);
        });
    }

    public function addAttendanceToReport(WfhReport $report, array $data): WfhAttendance
    {
        return WfhAttendance::create([
            'user_id' => $report->user_id,
            'date' => $report->report_date->format('Y-m-d'),
            'session' => $data['session'],
            'photo_path' => $data['photo_path'] ?? null,
            'check_in_at' => $data['check_in_at'] ?? now(),
            'report_id' => $report->id,
        ]);
    }

    public function deleteAttendance(int $attendanceId): bool
    {
        $attendance = WfhAttendance::find($attendanceId);
        if (! $attendance) {
            return false;
        }

        return (bool) $attendance->delete();
    }

    public function findDraftForUserDate(int $userId, string $date): ?WfhReport
    {
        return WfhReport::where('user_id', $userId)
            ->where('report_date', $date)
            ->where('status', 'draft')
            ->first();
    }

    /**
     * Copy, never move: a rejected report is archive and keeps every row it
     * owns. The correction draft receives NEW activities (with links) and NEW
     * attendance rows whose photo bytes are copied onto the private disk
     * under the draft's own path — sharing a path would let deleting one
     * report's evidence blank the other's. Business timestamps (start/end,
     * check_in_at) survive; created_at/updated_at are fresh.
     */
    public function copyRejectedDataToReport(int $userId, string $date, WfhReport $target): void
    {
        $source = WfhReport::query()
            ->where('user_id', $userId)
            ->where('report_date', $date)
            ->where('status', WfhReportStatus::REJECTED)
            ->with(['activities.links', 'attendances'])
            ->latest('id')
            ->first();

        if (! $source) {
            return;
        }

        // Prefill only when the create request omitted activities (B2): at
        // this point the draft owns activities iff the request supplied them,
        // so copying here never overwrites user edits.
        if ($target->activities()->doesntExist()) {
            foreach ($source->activities as $activity) {
                $copy = $target->activities()->create([
                    'start_time' => $activity->start_time,
                    'end_time' => $activity->end_time,
                    'activity' => $activity->activity,
                    'sort_order' => $activity->sort_order,
                ]);

                // The copy is a write path too: the boundary rule is
                // https-only (the detail page renders links into `href`), so
                // a legacy non-https link on the archive must not inherit
                // into the fresh draft.
                foreach ($activity->links as $link) {
                    if (! str_starts_with($link->url, 'https://')) {
                        continue;
                    }

                    $copy->links()->create([
                        'url' => $link->url,
                        'sort_order' => $link->sort_order,
                    ]);
                }
            }
        }

        // Sessions already owned by the draft (e.g. a retried store) are not
        // copied again; the (report_id, session) key would reject them.
        $taken = $target->attendances()->pluck('session')->all();

        foreach ($source->attendances as $attendance) {
            if (in_array($attendance->session, $taken, true)) {
                continue;
            }

            $target->attendances()->create([
                'user_id' => $userId,
                // Attendance ownership is the report now, so the row's date
                // follows the target's report_date. Legacy rows copied verbatim
                // would keep an upload-day date that no longer matches their
                // report, and (user_id, date) lookups would miss them.
                'date' => $target->report_date->format('Y-m-d'),
                'session' => $attendance->session,
                'photo_path' => $this->copyAttendancePhoto($attendance, $target),
                'check_in_at' => $attendance->check_in_at,
            ]);
        }
    }

    /**
     * Copy the source photo bytes onto the private disk under a path that
     * belongs to the target report. Legacy rows may still live on the public
     * disk (resolveAny); when no bytes exist anywhere the row keeps its
     * original path and the UI renders its placeholder.
     */
    private function copyAttendancePhoto(WfhAttendance $attendance, WfhReport $target): ?string
    {
        $sourceBytes = PrivateMediaPath::resolveAny($attendance->photo_path);

        if ($sourceBytes === '') {
            return $attendance->photo_path;
        }

        $path = sprintf(
            'attendances/%d/%s/%d-%s%s',
            $target->user_id,
            $target->report_date->format('Y-m-d'),
            $target->id,
            $attendance->session,
            pathinfo($attendance->photo_path, PATHINFO_EXTENSION) !== ''
                ? '.'.pathinfo($attendance->photo_path, PATHINFO_EXTENSION)
                : '',
        );

        Storage::disk('local')->put($path, file_get_contents($sourceBytes));

        return $path;
    }

    // === Monitoring ===

    /**
     * "Belum lapor" = no report in a submitted state (pending/approved) for
     * the date. A draft-only or rejected-only user is still in this list;
     * attendance never counts. Active users only (the caller's scope).
     */
    public function getUsersWithoutReport(string $date, ?int $teamId = null, ?int $fieldId = null): array
    {
        return $this->monitoringUserQuery(function () use ($date) {
            return User::whereDoesntHave('wfhReports', $this->submittedReportOn($date));
        }, $teamId, $fieldId);
    }

    public function getRemindableUsersByIds(string $date, array $ids, ?int $teamId = null, ?int $fieldId = null): array
    {
        return $this->monitoringUserQuery(function () use ($date, $ids) {
            return User::whereIn('id', $ids)
                ->whereDoesntHave('wfhReports', $this->submittedReportOn($date));
        }, $teamId, $fieldId);
    }

    /**
     * {@inheritdoc}
     *
     * Raw INSERT ... ON CONFLICT DO NOTHING RETURNING user_id: the returned
     * ids are the rows THIS call inserted, so a concurrent winner's row can
     * never leak into the caller's sent set (ship review #35 High).
     */
    public function insertOrIgnoreReminderSends(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $query = WfhReminderSend::query()->getQuery();
        $sql = DB::getQueryGrammar()->compileInsert($query, $rows)
            .' on conflict do nothing returning user_id';

        $bindings = array_merge(
            ...array_map(fn (array $row) => array_values($row), $rows),
        );

        return array_map(
            fn (object $row): int => (int) $row->user_id,
            DB::select($sql, $bindings),
        );
    }

    /**
     * {@inheritdoc}
     *
     * Insert-only claim (ON CONFLICT DO NOTHING RETURNING). When the day is
     * already taken, one narrow case is retried: a claim whose `completed_at`
     * is still NULL and whose `dispatched_at` is older than the staleness
     * bound was left behind by a process that died between the claim and the
     * send. It is re-owned with a compare-and-swap on the OLD `dispatched_at`
     * — the CAS is the race guard, so two late runs cannot both win, a live
     * run inside the window is never stolen, and a completed day is never
     * reopened (ship review #37 High: the post-send guard row self-healed on
     * a crash, the pre-send claim did not).
     */
    public function claimDispatchDate(string $date, \DateTimeInterface $at, \DateInterval $staleAfter): ?string
    {
        $query = WfhReminderDispatch::query()->getQuery();
        $token = $at->format('Y-m-d H:i:s');
        $sql = DB::getQueryGrammar()->compileInsert($query, [[
            'dispatch_date' => $date,
            'dispatched_at' => $token,
            'created_at' => $token,
            'updated_at' => $token,
        ]]).' on conflict (dispatch_date) do nothing returning dispatched_at';

        $row = DB::selectOne($sql, [$date, $token, $token, $token]);
        if ($row !== null) {
            return (string) $row->dispatched_at;
        }

        // Loser path: take over a stale claim from a dead run (compare-and-
        // swap on the previous token), otherwise leave the slot alone.
        $staleBefore = Carbon::parse($token)->sub($staleAfter)->format('Y-m-d H:i:s');

        $reclaimed = DB::table('wfh_reminder_dispatches')
            ->where('dispatch_date', $date)
            ->whereNull('completed_at')
            ->where('dispatched_at', '<', $staleBefore)
            ->update([
                'dispatched_at' => $token,
                'updated_at' => $token,
            ]);

        return $reclaimed === 0 ? null : $token;
    }

    /**
     * {@inheritdoc}
     */
    public function releaseDispatchClaim(string $date, string $token): void
    {
        DB::table('wfh_reminder_dispatches')
            ->where('dispatch_date', $date)
            ->where('dispatched_at', $token)
            ->delete();
    }

    /**
     * {@inheritdoc}
     */
    public function completeDispatch(string $date, string $token): void
    {
        DB::table('wfh_reminder_dispatches')
            ->where('dispatch_date', $date)
            ->where('dispatched_at', $token)
            ->update([
                'completed_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * Shared "has a submitted report on this date" predicate so the roster
     * list and the remind selection can never drift apart (ship closeout R6).
     */
    private function submittedReportOn(string $date): \Closure
    {
        return fn ($q) => $q
            ->where('report_date', $date)
            ->whereIn('status', WfhReportStatus::LIVE);
    }

    public function getMonitoringOverview(string $date, ?int $teamId = null, ?int $fieldId = null): array
    {
        // One roster aggregate: active users in scope grouped by team. Teams
        // with no active member simply do not appear here (no zero cards).
        $rosterByTeam = $this->applyMonitoringScope(
            User::query()->where('is_active', true),
            $teamId,
            $fieldId,
        )->selectRaw('team_id, count(*) as total')->groupBy('team_id')->pluck('total', 'team_id');

        $submittedByTeam = $this->submittedUsersBy([$date], $teamId, $fieldId)
            ->selectRaw('users.team_id, count(distinct wfh_reports.user_id) as submitted')
            ->groupBy('users.team_id')
            ->pluck('submitted', 'team_id');

        $teams = Team::query()
            ->when($teamId, fn ($q) => $q->where('id', $teamId))
            ->when($fieldId && ! $teamId, fn ($q) => $q->where('field_id', $fieldId))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(function (Team $team) use ($rosterByTeam, $submittedByTeam) {
                $members = (int) ($rosterByTeam[$team->id] ?? 0);
                $submitted = (int) ($submittedByTeam[$team->id] ?? 0);

                return [
                    'id' => $team->id,
                    'name' => $team->name,
                    'member_count' => $members,
                    'submitted' => $submitted,
                    'not_submitted' => max(0, $members - $submitted),
                ];
            })
            ->filter(fn (array $team) => $team['member_count'] > 0)
            ->values()
            ->all();

        $totalMembers = (int) $rosterByTeam->sum();

        // Reuse the aggregate already computed above: a second near-identical
        // query could momentarily disagree with $teams (ship review minor).
        $compliant = (int) $submittedByTeam->sum();

        $notCheckedIn = (int) $this->applyMonitoringScope(
            User::query()->where('is_active', true),
            $teamId,
            $fieldId,
        )->whereDoesntHave('wfhAttendances', fn ($q) => $q->where('date', $date))->count();

        [$trend, $delta] = $this->trendWindow($date, $teamId, $fieldId);

        return [
            'teams' => $teams,
            'stats' => [
                'total_members' => $totalMembers,
                'compliant' => $compliant,
                'non_compliant' => max(0, $totalMembers - $compliant),
                'not_checked_in' => $notCheckedIn,
            ],
            'trend' => $trend,
            'trend_delta' => $delta,
        ];
    }

    /**
     * The 7-workday trend ending on $date plus its percent delta against the
     * previous 7 workdays. Both windows use the `wfh_allowed_days` setting;
     * delta is null when the previous window has no submitted report.
     *
     * @return array{0: list<array{date: string, count: int}>, 1: float|null}
     */
    private function trendWindow(string $date, ?int $teamId, ?int $fieldId): array
    {
        $dates = WorkdayWindow::endingAt($date, 7);

        if ($dates === []) {
            return [[], null];
        }
        $counts = $this->submittedUsersBy($dates, $teamId, $fieldId)
            ->selectRaw('wfh_reports.report_date::date as day, count(distinct wfh_reports.user_id) as total')
            ->groupByRaw('wfh_reports.report_date::date')
            ->pluck('total', 'day');

        $trend = array_map(fn (string $day) => [
            'date' => $day,
            'count' => (int) ($counts[$day] ?? 0),
        ], $dates);

        $previousDates = WorkdayWindow::endingAt(
            Carbon::parse($dates[0])->subDay()->toDateString(),
            7,
        );

        // Both delta sides use the same per-day submission measure as the
        // trend bars (ship review #34): summing the daily distinct-user
        // counts on both sides keeps the comparison apples-to-apples and
        // matches what the chart renders. The previous window used a
        // whole-window distinct count, which is a different measure and
        // produced percentages that could not be reconciled with the chart.
        // One query over the whole previous window (ship review #35 N+1):
        // sum of per-day distinct counts, not per-day round trips.
        $previous = $previousDates === [] ? 0 : (int) DB::table('wfh_reports')
            ->selectRaw('coalesce(sum(per_day.total), 0) as total')
            ->fromSub(
                $this->submittedUsersBy($previousDates, $teamId, $fieldId)
                    ->selectRaw('wfh_reports.report_date::date as day, count(distinct wfh_reports.user_id) as total')
                    ->groupByRaw('wfh_reports.report_date::date'),
                'per_day',
            )
            ->value('total');

        // Current side is the sum of the same daily counts the bars show.
        $current = array_sum(array_column($trend, 'count'));

        // Rounded to one decimal: the raw float (e.g. 16.666666666666668)
        // reached the UI unrounded (ship review minor).
        return [$trend, $previous > 0 ? round(($current - $previous) / $previous * 100, 1) : null];
    }

    /**
     * Submitted reports (pending/approved) for the given date(s), constrained
     * to the requester's monitoring scope and to active, non-deleted users.
     *
     * @param  list<string>  $dates
     * @return Builder<WfhReport>
     */
    private function submittedUsersBy(array $dates, ?int $teamId, ?int $fieldId)
    {
        return WfhReport::query()
            ->join('users', 'users.id', '=', 'wfh_reports.user_id')
            ->whereNull('wfh_reports.deleted_at')
            ->whereNull('users.deleted_at')
            ->where('users.is_active', true)
            ->whereIn('wfh_reports.status', WfhReportStatus::LIVE)
            ->whereIn('wfh_reports.report_date', $dates)
            ->when($teamId, fn ($q) => $q->where('users.team_id', $teamId))
            ->when(
                $fieldId && ! $teamId,
                fn ($q) => $q->whereIn('users.team_id', Team::query()->select('id')->where('field_id', $fieldId)),
            );
    }

    /**
     * Apply the (already resolved) monitoring scope to a users query. Admin
     * passes both nulls and gets every active user.
     *
     * @param  Builder<User>  $query
     */
    private function applyMonitoringScope(Builder $query, ?int $teamId, ?int $fieldId): Builder
    {
        if ($teamId) {
            return $query->where('team_id', $teamId);
        }

        if ($fieldId) {
            return $query->whereHas('team', fn ($q) => $q->where('field_id', $fieldId));
        }

        return $query;
    }

    /**
     * Shared builder for the monitoring lists. Selects only the columns the
     * board consumes (id, name, team) — contact details (email, phone, NIP)
     * and rank/position are deliberately NOT exposed: the lists identify
     * people as non-compliant, so anything beyond identity is residual PII
     * in every response body (ship review #35 Medium). Eager-loads
     * team:id,name so the response matches MonitoringUser. Active users
     * only: board numbers and the cron audience must agree, and an inactive
     * account can neither report nor be reminded.
     * ponytail: column allowlist is hand-maintained; add fields here when the
     * MonitoringUser spec gains them — do not broaden to User::all().
     */
    private function monitoringUserQuery(callable $scope, ?int $teamId, ?int $fieldId): array
    {
        $query = $this->applyMonitoringScope($scope()->where('is_active', true), $teamId, $fieldId);

        return $query
            ->select(['id', 'name', 'team_id'])
            ->with('team:id,name')
            ->get()
            ->toArray();
    }
}
