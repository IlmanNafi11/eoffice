<?php

namespace App\Domains\Wfh\Repositories;

use App\Domains\Shared\Contracts\RepositoryInterface;
use App\Domains\Wfh\Models\WfhAttendance;
use App\Domains\Wfh\Models\WfhReport;
use App\Domains\Wfh\Models\WfhReportActivity;
use App\Models\Team;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface WfhRepositoryInterface extends RepositoryInterface
{
    // Attendance

    /**
     * Session evidence for (user, date) scoped to the user's ACTIVE report
     * (draft/pending/approved). Rows on rejected reports are archived and do
     * not count; the daily one-evidence-per-session rule is derived from the
     * one-active-report-per-date constraint plus one row per (report, session).
     */
    public function findAttendanceByUserAndDate(int $userId, string $date, ?string $session = null): ?WfhAttendance;

    // Reports
    public function paginateReportsForUser(int $userId, int $perPage = 15, array $filters = []): LengthAwarePaginator;

    public function paginateAllReports(int $perPage = 15, array $filters = []): LengthAwarePaginator;

    public function loadReportWithRelations(WfhReport $report): WfhReport;

    public function createReportWithRelations(array $reportData, array $activities, array $attendances = []): WfhReport;

    public function updateReportMetadata(WfhReport $report, array $reportData): bool;

    public function getTeamReportData(int $teamId, string $date): array;

    /**
     * Per-member content for the team report detail page: the selected
     * personal report, its activities and its attendances.
     *
     * @return list<array<string, mixed>>
     */
    public function getTeamReportDetailData(int $teamId, string $date): array;

    /**
     * Users with no SUBMITTED report (pending/approved) for the date; active
     * users in scope only. Draft/rejected/no report = belum lapor.
     */
    public function getUsersWithoutReport(string $date, ?int $teamId = null, ?int $fieldId = null): array;

    /**
     * Same "belum lapor" semantics as getUsersWithoutReport, but restricted
     * to the given ids — the remind endpoint validates a bounded selection
     * instead of loading the whole scope's roster (ship closeout B5).
     *
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    public function getRemindableUsersByIds(string $date, array $ids, ?int $teamId = null, ?int $fieldId = null): array;

    /**
     * ON CONFLICT DO NOTHING insert of audit rows; returns the user_ids of
     * the rows THIS call actually inserted (conflicts skipped silently).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<int>
     */
    public function insertOrIgnoreReminderSends(array $rows): array;

    /**
     * Insert-only claim of the daily dispatch slot (ON CONFLICT
     * (dispatch_date) DO NOTHING RETURNING dispatched_at): the unique
     * index — not a cache lock — is the single-flight primitive, so the
     * winner wins at any scale and on any cache driver.
     *
     * A row whose `completed_at` is NULL but whose `dispatched_at` is older
     * than $staleAfter is a claim left behind by a hard crash (OOM, kill
     * -9, deploy restart): it is reclaimed via a compare-and-swap on
     * `dispatched_at` and returned as this run's own claim. A fresh
     * in-flight claim, or a day already stamped `completed_at`, is NOT
     * stealable — the method returns null and the caller skips.
     *
     * @return string|null The claimed row's `dispatched_at` token (also the
     *                     release/complete ownership token), or null when
     *                     another run owns the slot.
     */
    public function claimDispatchDate(string $date, \DateTimeInterface $at, \DateInterval $staleAfter): ?string;

    /**
     * Release a claim whose send threw: deletes ONLY the row matching the
     * $token this call received from claimDispatchDate, so a concurrent
     * winner's claim can never be deleted by a loser (at-least-once retry).
     */
    public function releaseDispatchClaim(string $date, string $token): void;

    /**
     * Stamp the day as finished: the audience was queued (or was empty) and
     * no further run may re-send. The stamp matches the $token so only the
     * owning run can complete its own claim. `completed_at` records the
     * completion time (not the claim time) so a diagnostic reader can tell
     * how long the day stayed claimed.
     */
    public function completeDispatch(string $date, string $token): void;

    /**
     * Per-team aggregates, compliance stats, 7-workday trend and its delta
     * for the selected date, over active users in the given scope.
     *
     * @return array{
     *     teams: list<array{id:int,name:string,member_count:int,submitted:int,not_submitted:int}>,
     *     stats: array{total_members:int,compliant:int,non_compliant:int,not_checked_in:int},
     *     trend: list<array{date:string,count:int}>,
     *     trend_delta: float|null
     * }
     */
    public function getMonitoringOverview(string $date, ?int $teamId = null, ?int $fieldId = null): array;

    /**
     * Glance-level per-team monitoring detail for the detail page: every
     * active member of the team, name-ordered, with the one non-draft
     * report the team-report PDF would also pick (live wins over
     * rejected, newest first), reduced to `report_status`, filled
     * `sessions` and an `activity_count`. No photos, no URLs. The team
     * access rule lives with the controller (`ResolvesMonitoringScope::
     * monitoringTeamAccess`); this runs only after that check passes, and
     * `$team` is the row that check resolved (no second lookup here).
     *
     * @param  Team  $team  The team row `monitoringTeamAccess` resolved.
     * @return array{
     *     team: array{id:int,name:string,member_count:int},
     *     date: string,
     *     members: list<array{id:int,name:string,nip:string|null,report_status:string|null,sessions:list<string>,activity_count:int}>
     * }
     */
    public function getTeamMonitoringDetail(Team $team, string $date): array;

    // Per-row helpers
    public function addActivityToReport(WfhReport $report, array $data): WfhReportActivity;

    public function updateActivity(WfhReportActivity $activity, array $data): WfhReportActivity;

    public function deleteActivity(int $activityId): bool;

    public function reorderActivities(WfhReport $report, array $ids): void;

    public function addAttendanceToReport(WfhReport $report, array $data): WfhAttendance;

    public function deleteAttendance(int $attendanceId): bool;

    public function findDraftForUserDate(int $userId, string $date): ?WfhReport;

    /**
     * Copy, never move: a rejected report is archive. Copy the latest
     * rejected report's activities (with links) and attendances (with their
     * photo bytes) onto the given correction draft. Nothing on the source
     * rows changes; a session already owned by the target is not copied.
     */
    public function copyRejectedDataToReport(int $userId, string $date, WfhReport $target): void;
}
