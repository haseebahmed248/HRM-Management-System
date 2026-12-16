<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One gratuity ledger row: an accrual from payroll, an opening balance, a
 * Pay Now payment or the reversal of a payment. Amounts are always positive;
 * the type says which way they go.
 */
class GratuityTransaction extends Model
{
    public const TYPES = [
        'accrual'  => 'Built up by payroll',
        'opening'  => 'Opening balance',
        'payment'  => 'Paid out',
        'reversal' => 'Payment reversed',
    ];

    protected $fillable = [
        'employee_gratuity_id', 'employee_id', 'type', 'amount', 'rate', 'base_amount',
        'transaction_date', 'payroll_run_id', 'payroll_entry_id', 'reverses_id',
        'reference', 'notes', 'request_key', 'processed_by', 'created_by',
    ];

    protected $casts = [
        'amount'           => 'decimal:2',
        'rate'             => 'decimal:2',
        'base_amount'      => 'decimal:2',
        'transaction_date' => 'date',
    ];

    public function account()
    {
        return $this->belongsTo(EmployeeGratuity::class, 'employee_gratuity_id');
    }

    public function payrollRun()
    {
        return $this->belongsTo(PayrollRun::class);
    }

    public function processedBy()
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function reversal()
    {
        return $this->hasOne(self::class, 'reverses_id');
    }
}
