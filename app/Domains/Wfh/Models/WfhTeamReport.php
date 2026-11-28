<?php

namespace App\Domains\Wfh\Models;

use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WfhTeamReport extends Model
{
    use HasFactory;

    protected $table = 'wfh_team_reports';

    /*
     * Only creation metadata is fillable. Workflow state is written through
     * forceFill() in TeamReportStateMachine / TeamReportController (SEC-07).
     */
    protected $fillable = [
        'team_id',
        'report_date',
        'created_by',
        'reject_reason',
    ];

    protected $casts = [
        'report_date' => 'date',
        'maker_signed_at' => 'datetime',
        'supervisor_signed_at' => 'datetime',
    ];

    /**
     * `withTrashed()` keeps an archived report readable after its team is
     * soft-deleted — the delete dialog promises the archive survives, and
     * `TeamReportScope` (and `TeamReportResource`) resolve the team through
     * this relation (ship review #27).
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }
}
