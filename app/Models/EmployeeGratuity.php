<?php

namespace App\Models;

use App\Support\GratuityLedger;
use Illuminate\Database\Eloquent\Model;

/**
 * An employee's gratuity account: its settings history and its ledger.
 * The balance is always worked out from the ledger (see GratuityLedger).
 */
class EmployeeGratuity extends Model
{
    protected $fillable = ['employee_id', 'created_by'];

    public function employee()
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    public function rates()
    {
        return $this->hasMany(EmployeeGratuityRate::class);
    }

    public function transactions()
    {
        return $this->hasMany(GratuityTransaction::class);
    }

    /** The setting in force on a date, or null before the first one. */
    public function rateOn(string $date): ?array
    {
        $rates = $this->relationLoaded('rates') ? $this->rates : $this->rates()->get();

        return GratuityLedger::rateOn(
            $rates->map(fn (EmployeeGratuityRate $r) => [
                'id'             => $r->id,
                'rate'           => (float) $r->rate,
                'is_enabled'     => (bool) $r->is_enabled,
                'effective_from' => $r->effective_from?->toDateString(),
            ])->all(),
            $date
        );
    }

    /** @return array{accrued: float, paid: float, balance: float} */
    public function totals(): array
    {
        $rows = $this->relationLoaded('transactions') ? $this->transactions : $this->transactions()->get(['type', 'amount']);

        return GratuityLedger::totals($rows->map(fn ($t) => ['type' => $t->type, 'amount' => $t->amount])->all());
    }
}
