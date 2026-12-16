<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hourly and daily employees are paid on the hours or days actually worked.
     *
     * - employee_salaries.expected_units: the usual hours (hourly) or days
     *   (daily) per month. Null means the company's working days and hours.
     * - payroll_run_time_entries: the hours sheet of a payroll run. line_key is
     *   'base' or 'component:<salary_component_id>'. It is NOT NULL on purpose,
     *   because a MySQL unique index allows several rows with a NULL column.
     * - payroll_entries.paid_units / paid_unit / unit_rate: what the base pay
     *   was worked out from, so the run page and the payslip can show it.
     */
    public function up(): void
    {
        Schema::table('employee_salaries', function (Blueprint $table) {
            $table->decimal('expected_units', 8, 2)->nullable()->after('rate_type');
        });

        Schema::create('payroll_run_time_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_run_id')->constrained('payroll_runs')->onDelete('cascade');
            $table->foreignId('employee_id')->constrained('users')->onDelete('cascade');
            $table->string('line_key', 40);
            $table->decimal('units', 8, 2);
            $table->string('unit', 10); // hours | days
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['payroll_run_id', 'employee_id', 'line_key'], 'payroll_run_time_entries_line_unique');
        });

        Schema::table('payroll_entries', function (Blueprint $table) {
            $table->decimal('paid_units', 8, 2)->nullable()->after('per_day_salary');
            $table->string('paid_unit', 10)->nullable()->after('paid_units');
            $table->decimal('unit_rate', 15, 4)->nullable()->after('paid_unit');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_entries', function (Blueprint $table) {
            $table->dropColumn(['paid_units', 'paid_unit', 'unit_rate']);
        });

        Schema::dropIfExists('payroll_run_time_entries');

        Schema::table('employee_salaries', function (Blueprint $table) {
            $table->dropColumn('expected_units');
        });
    }
};
