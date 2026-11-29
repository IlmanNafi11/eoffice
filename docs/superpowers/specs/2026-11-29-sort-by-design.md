# Sort By Across List Modules — Design

Date: 2026-11-29
Status: Approved

## Intent and why

Every list module in E Office (WFH reports, team reports, change packages,
users, teams) currently hardcodes its ordering and only supports filtering.
Users most often need "this week's reports, newest first", but sometimes need
to find an old report — e.g. one approved late months ago. Sorting on the
frontend would only reorder the rows of the active page and break on
pagination, so sorting must be applied server-side, before `paginate()`.

## Goals

- Sortable lists in: personal WFH reports, admin WFH report monitoring
  (`GET /admin/wfh/reports`, the reports table on MonitoringPage — not the
  `/admin/wfh/monitoring` daily board, which has no sortable list shape),
  team reports, change packages, admin users, admin teams, team members.
- Consistent ordering across pages (sort resolved in the repository before
  pagination).
- No behavior change for users who never touch sort: every endpoint keeps its
  current ordering as the default.

## Non-goals

- Full-text search.
- Multi-column sort.
- Persisting per-user sort preferences.
- Sort UI on dropdown pickers (`listForField`, `listActiveForField`) — not
  tables users read.
- Roles, Permissions, profile, settings (excluded by product decision).

## Anti-goals

- Raw `$request->input()` reaching `orderBy` — unvalidated column names are an
  injection surface and can trigger full-table sorts on unindexed columns.

## Constraints

- Backend is Laravel 12 (Fiber-style controllers in `app/Domains/*/Http`),
  repositories in `app/Domains/*/Repositories`.
- Frontend is a React SPA with react-router-dom + Redux Toolkit (no Inertia);
  list pages hold their query state per existing convention (Redux slice
  `list.query` on MonitoringPage, local state elsewhere). Sort state follows
  each page's existing pattern — no new state paradigm.
- Existing convention: controllers `validate()` query params, pass a `$filters`
  array to repositories; `ClampsPerPage` lives in `App\Support\Http\Concerns`.

## Approaches considered

1. **Backend sort with per-endpoint column whitelist (chosen).** Each endpoint
   declares sortable columns and a default; a shared trait resolves
   `sort`/`direction` against the whitelist. Trade-off: whitelists must be
   maintained per module — but it is safe, fast, and ordering is consistent
   across pages.
2. **Generic sort (any column).** Less code, but opens injection and
   unindexed-full-table-sort risks; the guards needed end up as strict as a
   whitelist. Rejected.
3. **Frontend-only sort.** Rejected by product owner: only reorders the active
   page, breaks on pagination.
4. **Frontend sort for teams (B2).** `TeamController::adminIndex` returns all
   teams unpaginated, so client-side sorting would work — but rejected in
   favor of B1 for pattern consistency with the other modules.

## Decided behavior

- Two query params: `sort` (column) and `direction` (`asc`/`desc`).
- Missing or invalid values fall back to the endpoint's default ordering —
  never a 4xx error; the list still renders. Validation therefore stays
  `nullable`; the trait (not Laravel `Rule::in`) performs the whitelist
  fallback.
- Only columns shown as table headers are sortable; `created_at` is not in
  any whitelist (product decision: no new table columns).
- Every ordering gets a deterministic tie-breaker: the sort column followed
  by `id`, so rows with equal sort values keep stable positions across
  pages.
- Changing sort resets to page 1 (same pattern as filters).
- Where the endpoint already passes a `$filters` array to a repository
  (WFH reports, change packages), `sort`/`direction` travel through it — no
  new repository signatures. Endpoints without a repository filter path
  (users, teams, team members, team reports) apply the resolved ordering at
  the controller/repository boundary with an optional parameter, still via
  the shared whitelist trait.
- Teams (`adminIndex`) and team members (`membersIndex`) are unpaginated
  `get()` lists; they accept the same params through the same trait.

## Sortable columns per endpoint

| Endpoint | Sortable columns | Default |
|---|---|---|
| `GET /wfh/reports` (personal) | `report_date`, `status` | `report_date desc` |
| `GET /admin/wfh/reports` (monitoring) | `report_date`, `status` | `report_date desc` |
| `TeamReportController::index` (team reports) | `report_date` | `report_date desc` |
| `GET /changes` (change packages) | `status` | `created_at desc` |
| `GET /admin/users` | `name` | `name asc` |
| `GET /admin/organization/teams` | `name` | `name asc` |
| `GET /admin/organization/teams/{team}/members` | `name` | `name asc` |

Endpoints whose only sortable column equals their default keep that column
sort-direction-toggleable (`report_date asc` finds old reports; `name desc`
reverses alphabetical order). Change packages sort by `status` or return to
the default `created_at desc`.

## Implementation sketch

- New trait in `app/Support/Http/Concerns/` (beside `ClampsPerPage`):
  resolves `sort`/`direction` from the request against a per-endpoint
  whitelist + default, returning e.g. `['sort' => 'report_date', 'direction'
  => 'desc']` merged into the filters array. Invalid values fall back to the
  default inside the trait — no 422.
- Controllers call the trait and merge the resolved pair into `$filters`
  (or pass it to the repository/controller-level ordering for endpoints
  without a filter path).
- Repositories replace hardcoded `orderBy(...)` with the filter-driven
  ordering plus the `id` tie-breaker; `membersIndex` and `adminIndex`
  (teams) apply it before `->get()`.
- Frontend: sortable column headers with direction indicator; sort state
  follows each page's existing query-state pattern; changing sort resets
  `page` to 1.

## Left to the builder

- Exact trait API shape (method name, return type) following the
  `ClampsPerPage` precedent.
- Indicator/click styling for sortable headers consistent with the existing
  table look.
- Whether `status` sort uses the raw column value or a display-order mapping
  (raw column is the default call; display-order mapping only if tests show it
  matters).

## Tests

- Feature tests per endpoint: invalid `sort`/`direction` falls back to default
  (not an error), ascending and descending produce the expected order,
  unlisted columns are rejected/fall back.
- Vitest: sort state round-trips in the URL query, changing sort resets to
  page 1, header click toggles direction.
