<?php

use App\Http\Controllers\EmployeeSalaryController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Changing an employee's rate keeps the old salary as a history row and
 * creates a new active one (item 7c). Payroll reads the first active row, so
 * an employee must never end up with more than one. On production an HR user
 * edited a history row six times and created six active rows; payroll then
 * kept paying from the first of them.
 *
 * The full migrations are MySQL-only, so these tests build the few tables the
 * controller touches in the in-memory sqlite database.
 */
uses(Tests\TestCase::class);

beforeEach(function () {
    Schema::create('users', function (Blueprint $t) {
        $t->id();
        $t->string('name');
        $t->string('email')->nullable();
        $t->string('password')->nullable();
        $t->string('type')->nullable();
        $t->unsignedBigInteger('created_by')->nullable();
        $t->string('status')->default('active');
        $t->timestamps();
    });
    Schema::create('employees', function (Blueprint $t) {
        $t->id();
        $t->unsignedBigInteger('user_id');
        $t->decimal('base_salary', 15, 2)->nullable();
        $t->unsignedBigInteger('created_by')->nullable();
        $t->timestamps();
    });
    Schema::create('salary_components', function (Blueprint $t) {
        $t->id();
        $t->string('name')->nullable();
        $t->unsignedBigInteger('created_by')->nullable();
        $t->timestamps();
    });
    Schema::create('employee_salaries', function (Blueprint $t) {
        $t->id();
        $t->unsignedBigInteger('employee_id');
        $t->decimal('basic_salary', 15, 2);
        $t->string('rate_type')->default('monthly');
        $t->decimal('expected_units', 8, 2)->nullable();
        $t->date('effective_from')->nullable();
        $t->text('components')->nullable();
        $t->boolean('is_active')->default(true);
        $t->string('calculation_status')->nullable();
        $t->text('notes')->nullable();
        $t->unsignedBigInteger('created_by')->nullable();
        $t->timestamps();
    });

    DB::table('users')->insert([
        ['id' => 1, 'name' => 'Company', 'type' => 'company', 'created_by' => null],
        ['id' => 2, 'name' => 'Employee', 'type' => 'employee', 'created_by' => 1],
    ]);
    DB::table('employees')->insert(['user_id' => 2, 'base_salary' => 4500, 'created_by' => 1]);

    $this->actingAs(User::find(1));
});

function salaryRow(array $attributes): int
{
    return DB::table('employee_salaries')->insertGetId(array_merge([
        'employee_id' => 2,
        'rate_type' => 'monthly',
        'components' => '[]',
        'created_by' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

function editSalary(int $id, float $basic): void
{
    $request = Request::create('/', 'PUT', [
        'employee_id' => 2,
        'basic_salary' => $basic,
        'rate_type' => 'monthly',
        'components' => [],
    ]);
    app()->instance('request', $request);

    (new EmployeeSalaryController())->update($request, $id);
}

function activeRows(): array
{
    return DB::table('employee_salaries')->where('employee_id', 2)->where('is_active', true)->pluck('id')->all();
}

test('changing the rate keeps the old salary as history with one active row', function () {
    $current = salaryRow(['basic_salary' => 7500, 'is_active' => true]);

    editSalary($current, 4500);

    expect(DB::table('employee_salaries')->count())->toBe(2)
        ->and(DB::table('employee_salaries')->where('id', $current)->value('is_active'))->toBeFalsy()
        ->and(activeRows())->toHaveCount(1);
});

test('a past salary kept as history cannot be edited', function () {
    $history = salaryRow(['basic_salary' => 7500, 'is_active' => false]);
    $current = salaryRow(['basic_salary' => 4500, 'is_active' => true]);

    editSalary($history, 4500);

    expect(DB::table('employee_salaries')->count())->toBe(2)
        ->and(activeRows())->toBe([$current])
        ->and(session('error'))->not->toBeNull();
});

test('a rate change retires every active row, so old duplicates are cleared', function () {
    salaryRow(['basic_salary' => 4500, 'is_active' => true]);
    $duplicate = salaryRow(['basic_salary' => 4500, 'is_active' => true]);

    editSalary($duplicate, 5000);

    $active = activeRows();
    expect($active)->toHaveCount(1)
        ->and((float) DB::table('employee_salaries')->where('id', $active[0])->value('basic_salary'))->toBe(5000.0);
});

test('a past salary cannot be switched back on while a current salary exists', function () {
    $history = salaryRow(['basic_salary' => 7500, 'is_active' => false]);
    $current = salaryRow(['basic_salary' => 4500, 'is_active' => true]);

    (new EmployeeSalaryController())->toggleStatus($history);

    expect(activeRows())->toBe([$current])
        ->and(session('error'))->not->toBeNull();
});

test('a past salary can be switched back on when the employee has no current salary', function () {
    $history = salaryRow(['basic_salary' => 7500, 'is_active' => false]);

    (new EmployeeSalaryController())->toggleStatus($history);

    expect(activeRows())->toBe([$history]);
});

test('a new rate keeps the expected hours of an hourly salary', function () {
    $current = salaryRow(['basic_salary' => 50, 'rate_type' => 'hourly', 'expected_units' => 160, 'is_active' => true]);

    $request = Request::create('/', 'PUT', [
        'employee_id' => 2,
        'basic_salary' => 55,
        'rate_type' => 'hourly',
        'expected_units' => 150,
        'components' => [],
    ]);
    app()->instance('request', $request);
    (new EmployeeSalaryController())->update($request, $current);

    $active = DB::table('employee_salaries')->where('employee_id', 2)->where('is_active', true)->get();
    expect($active)->toHaveCount(1)
        ->and((float) $active->first()->basic_salary)->toBe(55.0)
        ->and((float) $active->first()->expected_units)->toBe(150.0);
});

test('expected hours are dropped when the salary is not hourly or daily', function () {
    $current = salaryRow(['basic_salary' => 50, 'rate_type' => 'hourly', 'expected_units' => 160, 'is_active' => true]);

    $request = Request::create('/', 'PUT', [
        'employee_id' => 2,
        'basic_salary' => 9000,
        'rate_type' => 'monthly',
        'expected_units' => 160,
        'components' => [],
    ]);
    app()->instance('request', $request);
    (new EmployeeSalaryController())->update($request, $current);

    $active = DB::table('employee_salaries')->where('employee_id', 2)->where('is_active', true)->first();
    expect($active->rate_type)->toBe('monthly')
        ->and($active->expected_units)->toBeNull();
});

test('changing only the expected hours keeps the old salary as history', function () {
    // The hourly rate is basic salary / expected hours, so new hours mean a new rate.
    $current = salaryRow(['basic_salary' => 8000, 'rate_type' => 'hourly', 'expected_units' => 160, 'is_active' => true]);

    $request = Request::create('/', 'PUT', [
        'employee_id' => 2,
        'basic_salary' => 8000,
        'rate_type' => 'hourly',
        'expected_units' => 176,
        'components' => [],
    ]);
    app()->instance('request', $request);
    (new EmployeeSalaryController())->update($request, $current);

    $rows = DB::table('employee_salaries')->where('employee_id', 2)->orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and((bool) $rows[0]->is_active)->toBeFalse()
        ->and((float) $rows[0]->expected_units)->toBe(160.0)
        ->and((bool) $rows[1]->is_active)->toBeTrue()
        ->and((float) $rows[1]->expected_units)->toBe(176.0);
});

test('saving an hourly salary with the same expected hours edits it in place', function () {
    $current = salaryRow(['basic_salary' => 8000, 'rate_type' => 'hourly', 'expected_units' => 160, 'is_active' => true]);

    $request = Request::create('/', 'PUT', [
        'employee_id' => 2,
        'basic_salary' => 8000,
        'rate_type' => 'hourly',
        'expected_units' => '160',
        'components' => [],
        'notes' => 'same rate',
    ]);
    app()->instance('request', $request);
    (new EmployeeSalaryController())->update($request, $current);

    $rows = DB::table('employee_salaries')->where('employee_id', 2)->get();
    expect($rows)->toHaveCount(1)
        ->and($rows->first()->notes)->toBe('same rate');
});
