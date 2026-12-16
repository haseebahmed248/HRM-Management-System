<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One gratuity setting change: on or off, the percentage and when it starts. */
class EmployeeGratuityRate extends Model
{
    protected $fillable = ['employee_gratuity_id', 'is_enabled', 'rate', 'effective_from', 'notes', 'set_by'];

    protected $casts = [
        'is_enabled'     => 'boolean',
        'rate'           => 'decimal:2',
        'effective_from' => 'date',
    ];

    public function setBy()
    {
        return $this->belongsTo(User::class, 'set_by');
    }
}
