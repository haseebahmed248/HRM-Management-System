<?php

use App\Models\EmployeeSalary;
use App\Models\SalaryComponent;
use App\Services\ActualTimePay;

/**
 * Hourly and daily employees are paid on the hours or days actually worked in
 * each payroll run (entered on the run's hours sheet). When nothing is entered
 * the pay stays exactly what it was before: the expected units, which default
 * to the company's working days and hours.
 */

test('hourly pay is hours worked times the hourly rate', function () {
    $base = ActualTimePay::resolveBase('hourly', 50, null, ['base' => 160], 22, 8);

    expect($base['amount'])->toBe(8000.0)
        ->and($base['units'])->toBe(160.0)
        ->and($base['unit'])->toBe('hours')
        ->and($base['from_sheet'])->toBeTrue();
});

test('daily pay is days worked times the daily rate', function () {
    $base = ActualTimePay::resolveBase('daily', 400, null, ['base' => 20], 22, 8);

    expect($base['amount'])->toBe(8000.0)
        ->and($base['unit'])->toBe('days')
        ->and($base['from_sheet'])->toBeTrue();
});

test('with nothing entered, hourly and daily pay equals the old schedule figure', function () {
    $hourly = new EmployeeSalary(['basic_salary' => 25, 'rate_type' => 'hourly']);
    $daily  = new EmployeeSalary(['basic_salary' => 500, 'rate_type' => 'daily']);

    $hourlyBase = ActualTimePay::resolveBase('hourly', 25, null, [], 22, 7.5);
    $dailyBase  = ActualTimePay::resolveBase('daily', 500, null, [], 26, 8);

    expect($hourlyBase['amount'])->toBe($hourly->basePayForPeriod(22, 5, 7.5))
        ->and($hourlyBase['from_sheet'])->toBeFalse()
        ->and($dailyBase['amount'])->toBe($daily->basePayForPeriod(26, 6, 8))
        ->and($dailyBase['from_sheet'])->toBeFalse();
});

test('expected units on the salary replace the schedule default', function () {
    $base = ActualTimePay::resolveBase('hourly', 50, 120, [], 22, 8);

    expect($base['units'])->toBe(120.0)
        ->and($base['amount'])->toBe(6000.0)
        ->and($base['from_sheet'])->toBeFalse();
});

test('an entered zero is paid as zero, not replaced by the default', function () {
    $base = ActualTimePay::resolveBase('daily', 400, 22, ['base' => 0], 22, 8);

    expect($base['amount'])->toBe(0.0)
        ->and($base['from_sheet'])->toBeTrue();
});

test('monthly, weekly and fortnightly salaries are not affected', function () {
    foreach (['monthly', 'weekly', 'fortnightly', null] as $type) {
        expect(ActualTimePay::resolveBase($type, 12000, null, ['base' => 160], 22, 8))->toBeNull();
    }
});

test('component quantities come only from component lines of the sheet', function () {
    $quantities = ActualTimePay::componentQuantities([
        'base' => 160,
        'component:7' => 12.5,
        'component:9' => 0,
        'component:x' => 3,
    ]);

    expect($quantities)->toBe([7 => 12.5, 9 => 0.0]);
});

test('an hourly component uses the entered quantity instead of its stored one', function () {
    $component = new SalaryComponent();
    $component->setRawAttributes(['calculation_type' => 'hourly', 'default_amount' => 10]);

    expect($component->calculateAmount(10000, 50.0, 400.0))->toBe(500.0)
        ->and($component->calculateAmount(10000, 50.0, 400.0, 30.0))->toBe(1500.0);
});

test('a daily component uses the entered quantity instead of its stored one', function () {
    $component = new SalaryComponent();
    $component->setRawAttributes(['calculation_type' => 'daily', 'default_amount' => 2]);

    expect($component->calculateAmount(10000, 50.0, 400.0, 5.0))->toBe(2000.0);
});

test('the unit for each rate type', function () {
    expect(ActualTimePay::unitFor('hourly'))->toBe('hours')
        ->and(ActualTimePay::unitFor('daily'))->toBe('days')
        ->and(ActualTimePay::unitFor('monthly'))->toBeNull()
        ->and(ActualTimePay::componentKey(12))->toBe('component:12');
});
