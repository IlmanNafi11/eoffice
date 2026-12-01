<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wfh_reminder_dispatches', function (Blueprint $table) {
            // NULL = the day is still claimed but not yet finished (or the
            // claim was released by a failed send). A finished day is stamped
            // so a stale claim left by a hard crash can be told apart from a
            // live run and from a completed day.
            $table->timestamp('completed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('wfh_reminder_dispatches', function (Blueprint $table) {
            $table->dropColumn('completed_at');
        });
    }
};
