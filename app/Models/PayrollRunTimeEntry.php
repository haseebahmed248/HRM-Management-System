<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One line of a payroll run's hours sheet: the hours or days an hourly or
 * daily employee actually worked, for their base pay ('base') or for one of
 * their hourly or daily salary components ('component:<id>').
 */
class PayrollRunTimeEntry extends Model
{
    protected $fillable = [
        'payroll_run_id',
        'employee_id',
        'line_key',
        'units',
        'unit',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'units' => 'decimal:2',
    ];

    public function payrollRun()
    {
        return $this->belongsTo(PayrollRun::class);
    }
}
