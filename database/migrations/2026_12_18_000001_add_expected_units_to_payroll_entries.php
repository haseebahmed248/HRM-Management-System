<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hourly and daily base pay is basic salary x units worked / expected
     * units. Keep the expected units on the entry so the run page can show
     * "170 of 176 hours" the way it was paid.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('payroll_entries', 'expected_units')) {
            Schema::table('payroll_entries', function (Blueprint $table) {
                $table->decimal('expected_units', 8, 2)->nullable()->after('paid_unit');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payroll_entries', 'expected_units')) {
            Schema::table('payroll_entries', function (Blueprint $table) {
                $table->dropColumn('expected_units');
            });
        }
    }
};
