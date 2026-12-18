<?php

namespace App\Services;

/**
 * Pay for hourly and daily employees from the hours or days actually worked.
 *
 * An hourly or daily salary holds the agreed basic salary for a month and the
 * expected hours (hourly) or days (daily) in that month. The rate is worked
 * out from them: basic salary / expected units. Nobody types a rate.
 *
 * Each payroll run has an hours sheet (payroll_run_time_entries). A line is
 * either the employee's base pay ('base') or one of their hourly or daily
 * salary components ('component:<id>'). Base pay is
 * basic salary x units worked / expected units, so working the expected units
 * pays exactly the basic salary. When the sheet has no line for an employee,
 * the expected units are paid: the salary's own expected_units, or else the
 * company's working days (and hours) per month.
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

    /** The salary's expected units, or the schedule's when none are set (or zero). */
    public static function expectedUnits(?string $rateType, $expected, int $daysPerMonth, float $hoursPerDay): ?float
    {
        if (static::unitFor($rateType) === null) {
            return null;
        }

        if ($expected !== null && $expected !== '' && (float) $expected > 0) {
            return (float) $expected;
        }

        return static::scheduleUnits($rateType, $daysPerMonth, $hoursPerDay);
    }

    /** Rate per hour or day: the basic salary spread over the expected units. */
    public static function rate(float $basic, float $expectedUnits): float
    {
        return $expectedUnits > 0 ? $basic / $expectedUnits : 0.0;
    }

    /**
     * Basic salary x units worked / expected units. Worked out from the basic
     * salary, not from a rounded rate, so the expected units pay the basic
     * salary to the ngwee. Without expected units there is nothing to divide
     * by, so the full basic salary is paid.
     */
    public static function amount(float $basic, float $units, float $expectedUnits): float
    {
        if ($expectedUnits <= 0) {
            return round($basic, 2);
        }

        return round($basic * $units / $expectedUnits, 2);
    }

    /**
     * Base pay of an hourly or daily salary for one run, or null when the
     * salary is paid by another rate type (monthly, weekly, fortnightly).
     *
     * @param  float  $basic  the salary's basic salary for a month
     * @param  array<string, float|int|string>  $sheet  line_key => units saved on the run
     * @return array{units: float, unit: string, expected_units: float, rate: float, amount: float, from_sheet: bool}|null
     */
    public static function resolveBase(
        ?string $rateType,
        float $basic,
        $expected,
        array $sheet,
        int $daysPerMonth,
        float $hoursPerDay
    ): ?array {
        $unit = static::unitFor($rateType);
        if ($unit === null) {
            return null;
        }

        $expectedUnits = static::expectedUnits($rateType, $expected, $daysPerMonth, $hoursPerDay);
        $fromSheet = array_key_exists(static::BASE, $sheet) && $sheet[static::BASE] !== null;
        $units = $fromSheet ? (float) $sheet[static::BASE] : $expectedUnits;

        return [
            'units'          => $units,
            'unit'           => $unit,
            'expected_units' => $expectedUnits,
            'rate'           => static::rate($basic, $expectedUnits),
            'amount'         => static::amount($basic, $units, $expectedUnits),
            'from_sheet'     => $fromSheet,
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
