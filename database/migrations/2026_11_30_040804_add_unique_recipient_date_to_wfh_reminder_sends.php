<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-recipient frequency control (ship review #33 H1): one reminder per
     * user per report date, enforced at the database so two concurrent
     * requests cannot both pass the application-level check. The audit table
     * stops being a pure append-only log: duplicates are now impossible, and
     * a retry of an already-reminded selection simply sends nothing.
     */
    public function up(): void
    {
        Schema::table('wfh_reminder_sends', function (Blueprint $table) {
            $table->unique(['user_id', 'report_date']);
        });
    }

    public function down(): void
    {
        Schema::table('wfh_reminder_sends', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'report_date']);
        });
    }
};
