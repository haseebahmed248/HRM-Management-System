<?php

namespace App\Services;

/**
 * Pay for hourly and daily employees from the hours or days actually worked.
 *
 * Each payroll run has an hours sheet (payroll_run_time_entries). A line is
 * either the employee's base pay ('base') or one of their hourly or daily
 * salary components ('component:<id>'). When the sheet has no line for an
 * employee, pay falls back to the expected units: the salary's own
 * expected_units, or else the company's working days (and hours) per month,
 * which is exactly what payroll paid before the sheet existed.
 */
class ActualTimePay
{
    public const BASE = 'base';

    /** 'hours' for hourly, 'days' for daily, null for every other rate type. */
    public static function unitFor(?string $rateType): ?string
    {
        return match ($rateType) {
            'hourly' => 'hours',
            'daily'  => 'days',
            default  => null,
        };
    }

    public static function componentKey(int $componentId): string
    {
        return 'component:' . $componentId;
    }

    /** Units a full month on the company schedule represents. */
    public static function scheduleUnits(?string $rateType, int $daysPerMonth, float $hoursPerDay): ?float
    {
        return match ($rateType) {
            'hourly' => (float) $daysPerMonth * $hoursPerDay,
            'daily'  => (float) $daysPerMonth,
            default  => null,
        };
    }

    /** The salary's expected units, or the schedule's when none are set. */
    public static function expectedUnits(?string $rateType, $expected, int $daysPerMonth, float $hoursPerDay): ?float
    {
        if (static::unitFor($rateType) === null) {
            return null;
        }

        if ($expected !== null && $expected !== '') {
            return (float) $expected;
        }

        return static::scheduleUnits($rateType, $daysPerMonth, $hoursPerDay);
    }

    public static function amount(float $units, float $rate): float
    {
        return round($units * $rate, 2);
    }

    /**
     * Base pay of an hourly or daily salary for one run, or null when the
     * salary is paid by another rate type (monthly, weekly, fortnightly).
     *
     * @param  array<string, float|int|string>  $sheet  line_key => units saved on the run
     * @return array{units: float, unit: string, rate: float, amount: float, from_sheet: bool}|null
     */
    public static function resolveBase(
        ?string $rateType,
        float $rate,
        $expected,
        array $sheet,
        int $daysPerMonth,
        float $hoursPerDay
    ): ?array {
        $unit = static::unitFor($rateType);
        if ($unit === null) {
            return null;
        }

        $fromSheet = array_key_exists(static::BASE, $sheet) && $sheet[static::BASE] !== null;
        $units = $fromSheet
            ? (float) $sheet[static::BASE]
            : static::expectedUnits($rateType, $expected, $daysPerMonth, $hoursPerDay);

        return [
            'units'      => $units,
            'unit'       => $unit,
            'rate'       => $rate,
            'amount'     => static::amount($units, $rate),
            'from_sheet' => $fromSheet,
        ];
    }

    /**
     * Quantities entered for hourly or daily components, keyed by component id.
     *
     * @param  array<string, float|int|string>  $sheet
     * @return array<int, float>
     */
    public static function componentQuantities(array $sheet): array
    {
        $quantities = [];
        foreach ($sheet as $key => $units) {
            if (preg_match('/^component:(\d+)$/', (string) $key, $m) && $units !== null) {
                $quantities[(int) $m[1]] = (float) $units;
            }
        }

        return $quantities;
    }
}
