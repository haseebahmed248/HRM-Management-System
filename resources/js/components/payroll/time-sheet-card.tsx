import { toast } from '@/components/custom-toast';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';

export interface TimeSheetRow {
    employee_id: number;
    employee_name: string;
    line_key: string;
    label: string;
    unit: 'hours' | 'days';
    rate: number;
    expected_units: number;
    units: number;
    saved: boolean;
    /** Base pay lines: the monthly basic salary the units are a share of. */
    basic?: number | null;
}

interface Props {
    payrollRunId: number;
    rows: TimeSheetRow[];
    editable: boolean;
}

const rowKey = (row: TimeSheetRow) => `${row.employee_id}|${row.line_key}`;

const money = (value: number) => window.appSettings?.formatCurrency(value) ?? value.toFixed(2);

// Same sum as payroll (ActualTimePay::amount), so the preview matches the payslip.
const lineAmount = (row: TimeSheetRow, units: number) =>
    row.basic != null && row.expected_units > 0
        ? Math.round(((row.basic * units) / row.expected_units) * 100) / 100
        : Math.round(units * row.rate * 100) / 100;

/**
 * Hours and days actually worked by hourly and daily employees in one payroll
 * run. Base pay is basic salary x units / expected units, so the expected units
 * pay the full basic salary; component lines are units x rate. Lines start with
 * the expected units; saving them makes them the paid units for this run.
 */
export function TimeSheetCard({ payrollRunId, rows, editable }: Props) {
    const { t } = useTranslation();
    const [values, setValues] = useState<Record<string, string>>(() =>
        Object.fromEntries(rows.map((row) => [rowKey(row), String(row.units)])),
    );
    const [saving, setSaving] = useState(false);

    const unitLabel = (unit: TimeSheetRow['unit']) => (unit === 'hours' ? t('hours') : t('days'));
    const unitsOf = (row: TimeSheetRow) => {
        const parsed = parseFloat(values[rowKey(row)] ?? '');
        return Number.isFinite(parsed) ? parsed : 0;
    };

    const dirty = useMemo(
        () => rows.some((row) => !row.saved || Math.abs(unitsOf(row) - row.units) > 0.004),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [rows, values],
    );

    const invalid = rows.some((row) => {
        const raw = values[rowKey(row)] ?? '';
        const parsed = parseFloat(raw);
        const max = row.unit === 'hours' ? 744 : 31;
        return raw.trim() === '' || !Number.isFinite(parsed) || parsed < 0 || parsed > max;
    });

    const handleSave = () => {
        setSaving(true);
        toast.loading(t('Saving hours and days...'));
        router.put(
            route('hr.payroll-runs.time-sheet', payrollRunId),
            {
                entries: rows.map((row) => ({
                    employee_id: row.employee_id,
                    line_key: row.line_key,
                    units: unitsOf(row),
                })),
            },
            {
                preserveScroll: true,
                onSuccess: (page) => {
                    toast.dismiss();
                    const flash = (page.props as any).flash ?? {};
                    if (flash.success) toast.success(t(flash.success));
                    else if (flash.error) toast.error(t(flash.error));
                },
                onError: (errors) => {
                    toast.dismiss();
                    toast.error(typeof errors === 'string' ? errors : Object.values(errors).join(', '));
                },
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <Card className="mb-6">
            <CardHeader>
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <CardTitle className="text-lg font-semibold text-gray-900 dark:text-gray-100">
                            {t('Hours and days worked')}
                        </CardTitle>
                        <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
                            {editable
                                ? t('Enter what each hourly or daily employee actually worked in this pay period, then save and press Process. Basic pay is the basic salary shared over the expected units, so working the expected units pays the full basic salary. Lines not yet saved show the expected units.')
                                : t('Units used for hourly and daily pay in this run. To change them, unlock the run first.')}
                        </p>
                    </div>
                    {editable && rows.length > 0 && (
                        <Button onClick={handleSave} disabled={saving || invalid || !dirty}>
                            {saving ? t('Saving...') : t('Save hours and days')}
                        </Button>
                    )}
                </div>
            </CardHeader>
            <CardContent className="p-0">
                {rows.length === 0 ? (
                    <p className="px-6 pb-6 text-sm text-gray-500 dark:text-gray-400">
                        {t('No hourly or daily employees in this payroll run.')}
                    </p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b bg-gray-50 text-left text-xs font-medium tracking-wide text-gray-500 dark:bg-gray-800/50 dark:text-gray-400">
                                    <th className="px-4 py-2">{t('Employee')}</th>
                                    <th className="px-4 py-2">{t('Pay line')}</th>
                                    <th className="px-4 py-2 text-right">{t('Rate')}</th>
                                    <th className="px-4 py-2 text-right">{t('Expected')}</th>
                                    <th className="px-4 py-2 text-right">{t('Worked')}</th>
                                    <th className="px-4 py-2 text-right">{t('Amount')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((row) => {
                                    const key = rowKey(row);
                                    const units = unitsOf(row);
                                    const max = row.unit === 'hours' ? 744 : 31;
                                    return (
                                        <tr key={key} className="border-b last:border-0">
                                            <td className="px-4 py-2 font-medium text-gray-900 dark:text-gray-100">{row.employee_name}</td>
                                            <td className="px-4 py-2 text-gray-700 dark:text-gray-300">
                                                {row.line_key === 'base' ? t('Basic pay') : row.label}
                                                {!row.saved && (
                                                    <span className="ml-2 rounded bg-amber-50 px-1.5 py-0.5 text-xs text-amber-700 dark:bg-amber-900/30 dark:text-amber-300">
                                                        {t('Not saved')}
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-4 py-2 text-right font-mono text-gray-700 dark:text-gray-300">
                                                {money(row.rate)} / {row.unit === 'hours' ? t('hour') : t('day')}
                                            </td>
                                            <td className="px-4 py-2 text-right font-mono text-gray-500">
                                                {row.expected_units} {unitLabel(row.unit)}
                                            </td>
                                            <td className="px-4 py-2 text-right">
                                                {editable ? (
                                                    <div className="flex items-center justify-end gap-2">
                                                        <Input
                                                            type="number"
                                                            min={0}
                                                            max={max}
                                                            step="0.25"
                                                            className="h-8 w-24 text-right font-mono"
                                                            aria-label={`${row.employee_name}, ${row.line_key === 'base' ? t('Basic pay') : row.label}`}
                                                            value={values[key] ?? ''}
                                                            onChange={(e) => setValues((prev) => ({ ...prev, [key]: e.target.value }))}
                                                        />
                                                        <span className="w-10 text-left text-xs text-gray-500">{unitLabel(row.unit)}</span>
                                                    </div>
                                                ) : (
                                                    <span className="font-mono">
                                                        {row.units} {unitLabel(row.unit)}
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-4 py-2 text-right font-mono text-gray-900 dark:text-gray-100">
                                                {money(lineAmount(row, units))}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </CardContent>
        </Card>
    );
}
