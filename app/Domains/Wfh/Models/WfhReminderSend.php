<?php

namespace App\Domains\Wfh\Models;

use Illuminate\Database\Eloquent\Model;

class WfhReminderSend extends Model
{
    protected $fillable = [
        'user_id',
        'report_date',
        'sent_by',
        'sent_at',
    ];

    protected $casts = [
        'report_date' => 'date',
        'sent_at' => 'datetime',
    ];
}
