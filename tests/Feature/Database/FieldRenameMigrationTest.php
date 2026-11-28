<?php

namespace Tests\Feature\Database;

use App\Models\Field;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The deployed production database was seeded when the only field was named
 * `Bidang Pengembangan Aplikasi`. The Organization Management module renames
 * it to `Bidang Aplikasi Dan Informatika`; this data migration must rename
 * the existing row on deployed installs, while fresh installs get the new
 * name straight from the seeders.
 */
class FieldRenameMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_renames_existing_field_row(): void
    {
        $field = Field::create(['name' => 'Bidang Pengembangan Aplikasi']);

        // `RefreshDatabase` already applied this migration on an empty table,
        // so run its `up()` again directly against the seeded rows (same
        // convention as ScrubLegacyWfhReportLinksTest).
        (require database_path('migrations/2026_11_28_000003_rename_field_to_aplikasi_dan_informatika.php'))->up();

        $this->assertSame('Bidang Aplikasi Dan Informatika', $field->fresh()->name);
        $this->assertSame(1, Field::count());
    }

    public function test_migration_down_restores_the_old_name(): void
    {
        $field = Field::create(['name' => 'Bidang Aplikasi Dan Informatika']);

        (require database_path('migrations/2026_11_28_000003_rename_field_to_aplikasi_dan_informatika.php'))->down();

        $this->assertSame('Bidang Pengembangan Aplikasi', $field->fresh()->name);
    }

    public function test_migration_leaves_other_field_names_untouched(): void
    {
        Field::create(['name' => 'Bidang Lain']);

        (require database_path('migrations/2026_11_28_000003_rename_field_to_aplikasi_dan_informatika.php'))->up();

        $this->assertSame('Bidang Lain', Field::where('name', 'Bidang Lain')->firstOrFail()->name);
    }

    /** Degenerate case: nothing to rename — up() and down() must both no-op. */
    public function test_migration_is_a_noop_on_an_empty_table(): void
    {
        $this->assertSame(0, Field::count());

        $migration = require database_path('migrations/2026_11_28_000003_rename_field_to_aplikasi_dan_informatika.php');
        $migration->up();
        $migration->down();

        $this->assertSame(0, Field::count());
    }
}
