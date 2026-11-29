<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-send audit for the manual reminder endpoint, separate from the
     * cron's daily wfh_reminder_dispatches idempotency table.
     */
    public function up(): void
    {
        Schema::create('wfh_reminder_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('report_date');
            $table->foreignId('sent_by')->constrained('users');
            $table->timestamp('sent_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wfh_reminder_sends');
    }
};
