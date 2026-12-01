<?php

use App\Models\EmployeeSalary;
use App\Models\SalaryComponent;

/**
 * Salary components must follow the same rule as the basic salary: payroll
 * uses the employee's active salary for whatever period is being run, so an
 * allowance cannot be dropped just because the salary was saved after the
 * period. Saving a salary stamps effective_from with the save date, which
 * used to remove every allowance (but not the basic) from earlier periods.
 */
function componentApplies(array $salary, array $component, string $start, string $end): bool
{
    $employeeSalary = new EmployeeSalary();
    $employeeSalary->setRawAttributes($salary);

    $salaryComponent = new SalaryComponent();
    $salaryComponent->setRawAttributes($component);

    $method = new ReflectionMethod(EmployeeSalary::class, 'componentAppliesForPeriod');

    return $method->invoke($employeeSalary, $salaryComponent, [
        'period_start' => $start,
        'period_end' => $end,
    ]);
}

test('an allowance applies to a period that ended before the salary was saved', function () {
    expect(componentApplies(
        ['effective_from' => '2026-12-01', 'created_at' => '2026-12-01 10:00:00'],
        ['delay_type' => 'none', 'delay_months' => 0],
        '2026-11-01',
        '2026-11-30',
    ))->toBeTrue();
});

test('an allowance applies in the month the salary was saved', function () {
    expect(componentApplies(
        ['effective_from' => '2026-12-01'],
        ['delay_type' => 'none', 'delay_months' => 0],
        '2026-12-01',
        '2026-12-31',
    ))->toBeTrue();
});

test('delay_for still holds an allowance back for the configured months', function () {
    $salary = ['effective_from' => '2026-12-01'];
    $component = ['delay_type' => 'delay_for', 'delay_months' => 1];

    expect(componentApplies($salary, $component, '2026-12-01', '2026-12-31'))->toBeFalse()
        ->and(componentApplies($salary, $component, '2027-01-01', '2027-01-31'))->toBeTrue();
});

test('use_for_next still stops an allowance after the configured months', function () {
    $salary = ['effective_from' => '2026-12-01'];
    $component = ['delay_type' => 'use_for_next', 'delay_months' => 2];

    expect(componentApplies($salary, $component, '2026-12-01', '2026-12-31'))->toBeTrue()
        ->and(componentApplies($salary, $component, '2027-01-01', '2027-01-31'))->toBeTrue()
        ->and(componentApplies($salary, $component, '2027-02-01', '2027-02-28'))->toBeFalse();
});
