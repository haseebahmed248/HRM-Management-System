<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Gratuity: an agreed percentage of basic pay built up with every payroll
     * and paid out later, in full or in part.
     *
     * - employee_gratuities: one account per employee (the row a payment locks).
     * - employee_gratuity_rates: every setting change (on or off, percentage,
     *   start date) is a new row, so old rates stay for past periods.
     * - gratuity_transactions: the ledger. The balance is never stored. A
     *   payroll accrual is tied to its payroll entry (cascade), so unlocking
     *   and reprocessing a run removes the old accrual and never counts twice.
     *   request_key makes a double-clicked Pay Now save only once.
     */
    public function up(): void
    {
        Schema::create('employee_gratuities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('created_by')->constrained('users')->onDelete('cascade');
            $table->timestamps();

            $table->unique('employee_id');
            $table->index('created_by');
        });

        Schema::create('employee_gratuity_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_gratuity_id')->constrained('employee_gratuities')->onDelete('cascade');
            $table->boolean('is_enabled')->default(true);
            $table->decimal('rate', 5, 2);
            $table->date('effective_from');
            $table->string('notes')->nullable();
            $table->foreignId('set_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_gratuity_id', 'effective_from'], 'gratuity_rates_account_from_idx');
        });

        Schema::create('gratuity_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_gratuity_id')->constrained('employee_gratuities')->onDelete('cascade');
            $table->foreignId('employee_id')->constrained('users')->onDelete('cascade');
            $table->string('type', 20); // accrual | opening | payment | reversal
            $table->decimal('amount', 15, 2);
            $table->decimal('rate', 5, 2)->nullable();
            $table->decimal('base_amount', 15, 2)->nullable();
            $table->date('transaction_date');
            $table->foreignId('payroll_run_id')->nullable()->constrained('payroll_runs')->onDelete('cascade');
            $table->foreignId('payroll_entry_id')->nullable()->constrained('payroll_entries')->onDelete('cascade');
            $table->foreignId('reverses_id')->nullable()->constrained('gratuity_transactions')->nullOnDelete();
            $table->string('reference', 100)->nullable();
            $table->string('notes')->nullable();
            $table->string('request_key', 64)->nullable();
            $table->foreignId('processed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->constrained('users')->onDelete('cascade');
            $table->timestamps();

            $table->index(['employee_gratuity_id', 'transaction_date'], 'gratuity_tx_account_date_idx');
            $table->index(['created_by', 'type', 'transaction_date'], 'gratuity_tx_company_type_date_idx');
            $table->unique('payroll_entry_id', 'gratuity_tx_entry_unique');
            $table->unique('request_key', 'gratuity_tx_request_key_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gratuity_transactions');
        Schema::dropIfExists('employee_gratuity_rates');
        Schema::dropIfExists('employee_gratuities');
    }
};
