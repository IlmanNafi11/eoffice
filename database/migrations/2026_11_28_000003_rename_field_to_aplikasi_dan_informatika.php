<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Data migration for the Organization Management module: the single demo
 * field keeps its row on already-deployed installs but takes the new name
 * (`Bidang Aplikasi Dan Informatika`). Fresh installs get the name straight
 * from the seeders via `DemoOrganization::FIELD`, which this migration
 * leaves untouched. No DDL — the schema is unchanged.
 */
return new class extends Migration
{
    private const OLD_NAME = 'Bidang Pengembangan Aplikasi';

    private const NEW_NAME = 'Bidang Aplikasi Dan Informatika';

    public function up(): void
    {
        DB::table('fields')
            ->where('name', self::OLD_NAME)
            ->update(['name' => self::NEW_NAME]);
    }

    public function down(): void
    {
        DB::table('fields')
            ->where('name', self::NEW_NAME)
            ->update(['name' => self::OLD_NAME]);
    }
};
