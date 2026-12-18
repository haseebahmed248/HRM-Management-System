<?php

namespace App\Models;

use App\Services\ActualTimePay;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EmployeeSalary extends BaseModel
{
    use HasFactory;

    protected $fillable = [
        'employee_id',
        'basic_salary',
        'rate_type',
        'expected_units',
        'effective_from',
        'components',
        'is_active',
        'calculation_status',
        'notes',
        'created_by'
    ];

    protected $casts = [
        'basic_salary' => 'decimal:2',
        'expected_units' => 'decimal:2',
        'components' => 'array',
        'is_active' => 'boolean',
        'effective_from' => 'date',
    ];

    /**
     * Item 9 - Employee rate details. Derives every equivalent rate (hourly,
     * daily, weekly, monthly) from the stored rate + rate type, plus the monthly
     * notional pay and the leave pay rate (paid at the daily rate). Uses the
     * company's hours/day, working days/week and working days/month config.
     */
    public function rateBreakdown(float $hoursPerDay = 8.0, int $daysPerWeek = 5, int $daysPerMonth = 22): array
    {
        $rate       = (float) $this->basic_salary;
        $type       = $this->rate_type ?? 'monthly';
        $perWeek    = max(1, $daysPerWeek);
        $perMonth   = max(1, $daysPerMonth);

        // Convert the stored rate to a monthly-equivalent (notional) figure first.
        // Hourly and daily salaries store the basic salary for a month, so it
        // is already monthly (see ActualTimePay).
        $monthly = match ($type) {
            'weekly'      => $rate * ($perMonth / $perWeek),
            'fortnightly' => $rate * ($perMonth / $perWeek / 2),
            default       => $rate, // monthly, hourly, daily
        };

        $daily  = $monthly / $perMonth;
        $hourly = $hoursPerDay > 0 ? $daily / $hoursPerDay : 0;

        // Hourly and daily: the rate is the basic salary over the expected
        // hours or days, the same rate payroll pays the hours sheet at.
        $expected = ActualTimePay::expectedUnits($type, $this->expected_units, $perMonth, $hoursPerDay);
        if ($type === 'hourly' && $expected > 0) {
            $hourly = $monthly / $expected;
            $daily  = $hourly * $hoursPerDay;
        } elseif ($type === 'daily' && $expected > 0) {
            $daily  = $monthly / $expected;
            $hourly = $hoursPerDay > 0 ? $daily / $hoursPerDay : 0;
        }

        $weekly = $daily * $perWeek;

        $configured = match ($type) {
            'hourly' => $hourly,
            'daily'  => $daily,
            default  => $rate,
        };

        return [
            'rate_type'        => $type,
            'configured_rate'  => round($configured, 4),
            'expected_units'   => $expected !== null ? round($expected, 2) : null,
            'hourly_rate'      => round($hourly, 4),
            'daily_rate'       => round($daily, 4),
            'weekly_rate'      => round($weekly, 4),
            'monthly_rate'     => round($monthly, 2),
            'notional_pay'     => round($monthly, 2),      // monthly-equivalent wage
            'leave_pay_rate'   => round($daily, 2),        // leave paid at the daily rate
        ];
    }

    /**
     * Item 7 - convert the stored rate into the base pay for a given pay period.
     * 'monthly', 'hourly' and 'daily' return basic_salary unchanged (for hourly
     * and daily the hours sheet decides the pay, see ActualTimePay). Weekly and
     * fortnightly multiply the rate by the weeks in the period.
     *
     * @param  int    $workingDays        scheduled working days in the period
     * @param  int    $workingDaysPerWeek working days in a normal week (e.g. 5)
     * @param  float  $hoursPerDay        contracted hours per day (default 8)
     */
    public function basePayForPeriod(int $workingDays, int $workingDaysPerWeek, float $hoursPerDay = 8.0): float
    {
        $rate = (float) $this->basic_salary;
        $type = $this->rate_type ?? 'monthly';
        $perWeek = $workingDaysPerWeek > 0 ? $workingDaysPerWeek : 5;

        return match ($type) {
            // Hourly and daily hold the basic salary for a month; what is
            // actually paid comes from the hours sheet (ActualTimePay).
            'weekly'      => round($rate * ($workingDays / $perWeek), 2),
            'fortnightly' => round($rate * ($workingDays / $perWeek / 2), 2),
            default       => round($rate, 2), // monthly - unchanged
        };
    }

    /**
     * Get the employee.
     */
    public function employee()
    {
        return $this->belongsTo(User::class, 'employee_id','id');
    }



    /**
     * Get the user who created the salary.
     */
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get active salary for employee.
     */
    public static function getActiveSalary($employeeId)
    {
        return static::where('employee_id', $employeeId)
            ->where('is_active', true)
            ->first();
    }

    /**
     * Get basic salary for employee.
     */
    public static function getBasicSalary($employeeId)
    {
        $salary = static::getActiveSalary($employeeId);
        return $salary ? $salary->basic_salary : 0;
    }

    /**
     * Normalise the stored components value into a consistent structure:
     *   [ ['id' => 1, 'amount' => 300.00], ... ]
     *
     * Supports two legacy formats transparently:
     *   - Old plain-ID array : [1, 2, 3]
     *   - New object array   : [{'id':1,'amount':300}, ...]
     */
    public function getNormalisedComponents(): array
    {
        $raw = $this->components ?? [];

        if (empty($raw)) {
            return [];
        }

        // Already in new format?
        if (is_array($raw[0] ?? null) && isset($raw[0]['id'])) {
            return $raw;
        }

        // Old plain-ID format — convert, amount = null means use component default
        return array_map(fn($id) => ['id' => (int) $id, 'amount' => null], $raw);
    }

    /**
     * Calculate salary components based on selected components.
     *
     * Supports per-employee amount overrides: if an 'amount' key is present
     * and non-null in the stored component record, that value is used instead
     * of the component's default_amount / percentage_of_basic.
     */
    public function calculateAllComponents(array $processingContext = [])
    {
        $normalisedComponents = $this->getNormalisedComponents();
        $componentIds         = array_column($normalisedComponents, 'id');

        $components = SalaryComponent::whereIn('id', $componentIds)
            ->where('status', 'active')
            ->whereIn('created_by', getCompanyAndUsersId())
            ->get()
            ->keyBy('id');

        // Build a quick lookup of custom amounts
        $customAmounts = [];
        foreach ($normalisedComponents as $entry) {
            if (isset($entry['amount']) && $entry['amount'] !== null && $entry['amount'] !== '') {
                $customAmounts[(int) $entry['id']] = (float) $entry['amount'];
            }
        }

        // Rate-based components (hourly / daily / percentage_of_hourly) are valued
        // from the employee's derived hourly and daily rates. Resolve the work
        // schedule from company settings so the rates match payroll processing.
        $companyId    = getCompanyId($this->created_by) ?? $this->created_by;
        $hoursPerDay  = max(0.01, (float) getSetting('hours_per_day', 8, $companyId));
        $daysPerMonth = max(1, (int) getSetting('working_days_per_month', 22, $companyId));
        $rateInfo     = $this->rateBreakdown($hoursPerDay, 5, $daysPerMonth);
        $hourlyRate   = (float) ($rateInfo['hourly_rate'] ?? 0);
        $dailyRate    = (float) ($rateInfo['daily_rate'] ?? 0);

        // Payroll processing replaces basic_salary in memory with the period's
        // pay before calling this, so for an hourly or daily salary the rates
        // above would be worked out from that period figure instead of the
        // stored rate. Processing therefore passes the real rates in.
        if (isset($processingContext['hourly_rate'])) {
            $hourlyRate = (float) $processingContext['hourly_rate'];
        }
        if (isset($processingContext['daily_rate'])) {
            $dailyRate = (float) $processingContext['daily_rate'];
        }

        // Hours or days entered on the run's hours sheet, by component id.
        $componentQuantities = $processingContext['component_quantities'] ?? [];

        $earnings        = ['Basic Salary' => $this->basic_salary];
        $deductions      = [];
        $employerContributions = [];
        $componentLines  = [];
        $totalEarnings   = $this->basic_salary;
        $totalDeductions = 0;
        $totalEmployerContributions = 0;
        $totalNotionalPay = 0;

        foreach ($normalisedComponents as $entry) {
            $id        = (int) $entry['id'];
            $component = $components->get($id);

            if (!$component) {
                continue;
            }

            if (! $this->componentAppliesForPeriod($component, $processingContext)) {
                continue;
            }

            // Use the custom per-employee amount when provided, otherwise fall
            // back to the component's own calculation (percentage or fixed).
            $isTimeBased = in_array($component->calculation_type, ['hourly', 'daily'], true)
                && ! array_key_exists($id, $customAmounts);
            $quantity = $isTimeBased
                ? (array_key_exists($id, $componentQuantities)
                    ? (float) $componentQuantities[$id]
                    : (float) ($component->default_amount ?? 0))
                : null;

            $amount = array_key_exists($id, $customAmounts)
                ? $customAmounts[$id]
                : $component->calculateAmount($this->basic_salary, $hourlyRate, $dailyRate, $quantity);

            $prorationFactor = $component->pro_rata_start_end
                ? max(0.0, min(1.0, (float) ($processingContext['proration_factor'] ?? 1.0)))
                : 1.0;
            $amount = round((float) $amount * $prorationFactor, 2);

            $componentType = $component->componentType();
            $line = [
                'component_id' => $component->id,
                'name' => $component->name,
                'amount' => round((float) $amount, 2),
                'type' => $componentType->value,
                'calculation_type' => $component->calculation_type,
                'is_taxable' => (bool) $component->is_taxable,
                'is_earning' => $component->isEarning(),
                'is_deduction' => $component->isDeduction(),
                'is_employer_contribution' => $component->isEmployerContribution(),
                'reduces_taxable_base' => $component->reducesTaxableBase(),
                'increases_taxable_base' => $component->increasesTaxableBase(),
                'is_cash' => $component->isCash(),
                'is_notional' => (bool) $component->affect_notional_pay,
                'affect_payslip' => (bool) $component->affect_payslip,
                'print_on_payslip' => (bool) $component->print_on_payslip,
                'pro_rata_start_end' => (bool) $component->pro_rata_start_end,
                'proration_factor' => $prorationFactor,
                'compulsory_deduction' => (bool) $component->compulsory_deduction,
                'clear_totals' => $component->clear_totals,
            ];
            if ($isTimeBased) {
                $line['quantity'] = $quantity;
                $line['unit'] = $component->calculation_type === 'hourly' ? 'hours' : 'days';
                $line['unit_rate'] = $component->calculation_type === 'hourly' ? $hourlyRate : $dailyRate;
            }
            $componentLines[] = $line;

            if ($component->isEarning()) {
                if ($component->isCash()) {
                    $earnings[$component->name] = $amount;
                    $totalEarnings += $amount;
                } else {
                    $totalNotionalPay += $amount;
                }
            } elseif ($component->isDeduction()) {
                $deductions[$component->name] = $amount;
                $totalDeductions += $amount;
            } elseif ($component->isEmployerContribution()) {
                $employerContributions[$component->name] = $amount;
                $totalEmployerContributions += $amount;
            }
        }

        return [
            'basic_salary'    => $this->basic_salary,
            'earnings'        => $earnings,
            'deductions'      => $deductions,
            'employer_contributions' => $employerContributions,
            'component_lines' => $componentLines,
            'total_earnings'  => $totalEarnings,
            'total_deductions'=> $totalDeductions,
            'total_employer_contributions' => $totalEmployerContributions,
            'total_notional_pay' => $totalNotionalPay,
            'gross_salary'    => $totalEarnings,
            'net_salary'      => $totalEarnings - $totalDeductions,
        ];
    }

    private function componentAppliesForPeriod(SalaryComponent $component, array $context): bool
    {
        if (empty($context['period_start']) || empty($context['period_end'])) {
            return true;
        }

        $periodStart = Carbon::parse($context['period_start'])->startOfDay();

        // The salary's start date never excludes a component from a period.
        //
        // Payroll always uses the employee's ACTIVE salary, whatever period is
        // being run, and the basic is added unconditionally in
        // calculateAllComponents(). Components must follow the same rule.
        // Excluding them by date paid the basic with no allowances: the gross
        // looked plausible, so nothing flagged it.
        //
        // An earlier fix only stopped the created_at fallback, on the belief
        // that effective_from was null on almost every salary. It is not:
        // EmployeeSalaryController stamps effective_from with the save date on
        // every create and every rate change. So any salary saved after the end
        // of the period being run (new company set up on 1 Dec, November
        // payroll run) still lost every allowance.
        //
        // The start date is kept only as the anchor for the delay rules below.
        $effectiveFrom = ! empty($this->effective_from)
            ? Carbon::parse($this->effective_from)->startOfDay()
            : Carbon::parse($this->created_at ?? $periodStart)->startOfDay();

        $monthIndex = (int) $effectiveFrom->copy()->startOfMonth()
            ->diffInMonths($periodStart->copy()->startOfMonth(), false);
        $monthIndex = max(0, $monthIndex);
        $months = max(0, (int) ($component->delay_months ?? 0));

        return match ($component->delay_type ?? 'none') {
            'delay_for' => $monthIndex >= $months,
            'use_for_next' => $monthIndex < $months,
            default => true,
        };
    }
}
