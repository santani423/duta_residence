<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billings', function ($table) {
            $table->dropUnique(['unit_id', 'year', 'month']);
        });

        $driver = DB::getDriverName();
        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE billings ADD non_special_period_marker TINYINT GENERATED ALWAYS AS (CASE WHEN billing_type = 'special' THEN NULL ELSE 1 END) STORED");
        } elseif ($driver === 'pgsql') {
            DB::statement("ALTER TABLE billings ADD COLUMN non_special_period_marker INTEGER GENERATED ALWAYS AS (CASE WHEN billing_type = 'special' THEN NULL ELSE 1 END) STORED");
        } else {
            DB::statement("ALTER TABLE billings ADD COLUMN non_special_period_marker INTEGER GENERATED ALWAYS AS (CASE WHEN billing_type = 'special' THEN NULL ELSE 1 END) VIRTUAL");
        }

        DB::statement('CREATE UNIQUE INDEX billings_non_special_period_unique ON billings (unit_id, year, month, non_special_period_marker)');
    }

    public function down(): void
    {
        Schema::table('billings', function ($table) {
            $table->dropUnique('billings_non_special_period_unique');
            $table->dropColumn('non_special_period_marker');
            $table->unique(['unit_id', 'year', 'month']);
        });
    }
};
