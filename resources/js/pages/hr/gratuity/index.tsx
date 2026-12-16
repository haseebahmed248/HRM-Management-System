// pages/hr/gratuity/index.tsx
import { useState } from 'react';
import { PageTemplate } from '@/components/page-template';
import { usePage, router } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { hasPermission } from '@/utils/authorization';
import { CrudTable } from '@/components/CrudTable';
import { toast } from '@/components/custom-toast';
import { useTranslation } from 'react-i18next';
import { Pagination } from '@/components/ui/pagination';
import { SearchAndFilterBar } from '@/components/ui/search-and-filter-bar';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Switch } from '@/components/ui/switch';

interface GratuityRow {
  employee_id: number;
  name: string;
  employee_code: string;
  employee_status: string;
  has_account: boolean;
  enabled: boolean;
  rate: number | null;
  effective_from: string | null;
  has_opening: boolean;
  accrued: number;
  paid: number;
  balance: number;
  period_accrued: number;
  period_paid: number;
}

interface RateRow {
  id: number;
  is_enabled: boolean;
  rate: number;
  effective_from: string;
  notes: string | null;
  set_by: string | null;
  set_at: string | null;
}

interface LedgerRow {
  id: number;
  type: 'accrual' | 'opening' | 'payment' | 'reversal';
  type_label: string;
  amount: number;
  rate: number | null;
  base_amount: number | null;
  date: string;
  source: string | null;
  notes: string | null;
  processed_by: string | null;
  balance_after: number;
  reversed: boolean;
  can_reverse: boolean;
}

interface History {
  rates: RateRow[];
  transactions: LedgerRow[];
  totals: { accrued: number; paid: number; balance: number };
}

const today = () => new Date().toISOString().slice(0, 10);
const newRequestKey = () =>
  typeof crypto !== 'undefined' && 'randomUUID' in crypto
    ? crypto.randomUUID()
    : `${Date.now()}-${Math.random().toString(36).slice(2)}`;

export default function Gratuity() {
  const { t } = useTranslation();
  const { auth, employees, summary, filters: pageFilters = {} } = usePage().props as any;
  const permissions = auth?.permissions || [];
  const canEdit = hasPermission(permissions, 'edit-gratuity');
  const canPay = hasPermission(permissions, 'pay-gratuity');

  const money = (v: number) => window.appSettings?.formatCurrency(v) ?? Number(v).toFixed(2);

  // ── Filters ───────────────────────────────────────────────────────────────
  const [searchTerm, setSearchTerm] = useState(pageFilters.search || '');
  const [show, setShow] = useState(pageFilters.show || 'all');
  const [from, setFrom] = useState(pageFilters.from || '');
  const [to, setTo] = useState(pageFilters.to || '');
  const [showFilters, setShowFilters] = useState(false);

  const listParams = (overrides: Record<string, any> = {}) => ({
    page: 1,
    search: searchTerm || undefined,
    show: show !== 'all' ? show : undefined,
    from: from || undefined,
    to: to || undefined,
    per_page: pageFilters.per_page,
    ...overrides,
  });

  const applyFilters = () =>
    router.get(route('hr.gratuity.index'), listParams(), { preserveState: true, preserveScroll: true });

  const resetFilters = () => {
    setSearchTerm('');
    setShow('all');
    setShowFilters(false);
    router.get(route('hr.gratuity.index'), { page: 1, per_page: pageFilters.per_page }, { preserveState: true, preserveScroll: true });
  };

  const flashToast = (page: any) => {
    if (page.props.flash?.success) toast.success(t(page.props.flash.success));
    else if (page.props.flash?.error) toast.error(t(page.props.flash.error));
  };
  const errorToast = (errors: any) =>
    toast.error(typeof errors === 'string' ? t(errors) : Object.values(errors).join(', '));

  // ── Dialog state ──────────────────────────────────────────────────────────
  const [settingsFor, setSettingsFor] = useState<GratuityRow | null>(null);
  const [settingsForm, setSettingsForm] = useState({ is_enabled: true, rate: '', effective_from: today(), notes: '' });

  const [openingFor, setOpeningFor] = useState<GratuityRow | null>(null);
  const [openingForm, setOpeningForm] = useState({ amount: '', date: today(), notes: '' });

  const [payFor, setPayFor] = useState<GratuityRow | null>(null);
  const [payForm, setPayForm] = useState({ amount: '', paid_on: today(), reference: '', notes: '' });
  const [payConfirming, setPayConfirming] = useState(false);
  const [payKey, setPayKey] = useState('');

  const [historyFor, setHistoryFor] = useState<GratuityRow | null>(null);
  const [history, setHistory] = useState<History | null>(null);
  const [historyLoading, setHistoryLoading] = useState(false);
  const [reverseTarget, setReverseTarget] = useState<LedgerRow | null>(null);
  const [reverseReason, setReverseReason] = useState('');

  const [exportOpen, setExportOpen] = useState(false);
  const [busy, setBusy] = useState(false);

  const loadHistory = async (row: GratuityRow) => {
    setHistoryFor(row);
    setHistory(null);
    setHistoryLoading(true);
    try {
      const res = await fetch(route('hr.gratuity.history', row.employee_id), {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
      });
      if (!res.ok) throw new Error(String(res.status));
      setHistory(await res.json());
    } catch {
      toast.error(t('Could not load the gratuity history. Reload the page and try again.'));
      setHistoryFor(null);
    } finally {
      setHistoryLoading(false);
    }
  };

  const handleAction = (action: string, row: GratuityRow) => {
    if (action === 'history') loadHistory(row);
    if (action === 'settings') {
      setSettingsFor(row);
      setSettingsForm({
        is_enabled: row.has_account ? row.enabled : true,
        rate: row.rate !== null ? String(row.rate) : '',
        effective_from: today(),
        notes: '',
      });
    }
    if (action === 'opening') {
      setOpeningFor(row);
      setOpeningForm({ amount: '', date: today(), notes: '' });
    }
    if (action === 'pay') {
      setPayFor(row);
      setPayForm({ amount: '', paid_on: today(), reference: '', notes: '' });
      setPayConfirming(false);
      setPayKey(newRequestKey());
    }
  };

  const submit = (method: 'put' | 'post', url: string, data: any, onDone: () => void) => {
    setBusy(true);
    router[method](url, data, {
      preserveScroll: true,
      onSuccess: (page: any) => {
        flashToast(page);
        if (!page.props.flash?.error) onDone();
      },
      onError: errorToast,
      onFinish: () => setBusy(false),
    });
  };

  // ── Table ─────────────────────────────────────────────────────────────────
  const rows = (employees?.data || []).map((r: GratuityRow) => ({ ...r, id: r.employee_id }));

  const columns = [
    {
      key: 'name',
      label: t('Employee'),
      render: (_: any, row: GratuityRow) => (
        <div>
          <div className="font-medium">{row.name}</div>
          <div className="text-xs text-gray-500">
            {row.employee_code}
            {row.employee_status && row.employee_status !== 'active' ? ` · ${t(row.employee_status)}` : ''}
          </div>
        </div>
      ),
    },
    {
      key: 'rate',
      label: t('Gratuity'),
      render: (_: any, row: GratuityRow) =>
        !row.has_account ? (
          <span className="text-xs text-gray-400">{t('Not set')}</span>
        ) : row.enabled ? (
          <div>
            <span className="inline-flex rounded bg-green-50 px-2 py-0.5 text-xs font-medium text-green-700">
              {t('On')} · {row.rate}%
            </span>
            {row.effective_from && <div className="mt-0.5 text-xs text-gray-500">{t('from {{date}}', { date: row.effective_from })}</div>}
          </div>
        ) : (
          <span className="inline-flex rounded bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600">{t('Off')}</span>
        ),
    },
    {
      key: 'period_accrued',
      label: t('Built up in period'),
      render: (v: number) => <span className="font-mono">{money(v)}</span>,
    },
    {
      key: 'period_paid',
      label: t('Paid in period'),
      render: (v: number) => <span className="font-mono">{money(v)}</span>,
    },
    {
      key: 'balance',
      label: t('Balance owed'),
      render: (v: number) => <span className="font-mono font-semibold">{money(v)}</span>,
    },
  ];

  const actions = [
    { label: t('History'), icon: 'History', action: 'history', className: 'text-blue-500', requiredPermission: 'manage-gratuity' },
    { label: t('Gratuity settings'), icon: 'Settings2', action: 'settings', className: 'text-gray-600', requiredPermission: 'edit-gratuity' },
    {
      label: t('Opening balance'),
      icon: 'PiggyBank',
      action: 'opening',
      className: 'text-amber-600',
      requiredPermission: 'edit-gratuity',
      condition: (row: GratuityRow) => !row.has_opening,
    },
    {
      label: t('Pay now'),
      icon: 'Banknote',
      action: 'pay',
      className: 'text-green-600',
      requiredPermission: 'pay-gratuity',
      condition: (row: GratuityRow) => row.balance > 0,
    },
  ];

  const summaryCards = [
    { label: t('Gratuity owed'), value: money(summary?.owed ?? 0) },
    { label: t('Built up in period'), value: money(summary?.period_accrued ?? 0) },
    { label: t('Paid in period'), value: money(summary?.period_paid ?? 0) },
    { label: t('Employees with gratuity on'), value: String(summary?.enabled_count ?? 0) },
  ];

  const payAmount = parseFloat(payForm.amount) || 0;
  const payBalance = payFor?.balance ?? 0;
  const payInvalid = payAmount <= 0 || payAmount > payBalance + 0.004 || !payForm.paid_on;

  const breadcrumbs = [
    { title: t('Dashboard'), href: route('dashboard') },
    { title: t('Payroll Management') },
    { title: t('Gratuity') },
  ];

  return (
    <PageTemplate
      title={t('Gratuity')}
      description={t('Gratuity built up with every payroll at each employee\'s agreed percentage of basic pay, and paid out with Pay Now')}
      url="/hr/gratuity"
      actions={[{ label: t('Report'), icon: <Download className="mr-2 h-4 w-4" />, variant: 'outline', onClick: () => setExportOpen(true) }]}
      breadcrumbs={breadcrumbs}
      noPadding
    >
      <div className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-4">
        {summaryCards.map((card) => (
          <div key={card.label} className="rounded-lg bg-white p-4 shadow dark:bg-gray-900">
            <div className="text-xs font-medium text-gray-500">{card.label}</div>
            <div className="mt-1 font-mono text-xl font-semibold">{card.value}</div>
          </div>
        ))}
      </div>

      <div className="mb-4 space-y-3 rounded-lg bg-white p-4 shadow dark:bg-gray-900">
        <div className="flex flex-wrap items-end gap-3">
          <div className="space-y-1">
            <Label htmlFor="period-from" className="text-xs">{t('Period from')}</Label>
            <Input id="period-from" type="date" value={from} onChange={(e) => setFrom(e.target.value)} className="h-9 w-40" />
          </div>
          <div className="space-y-1">
            <Label htmlFor="period-to" className="text-xs">{t('to')}</Label>
            <Input id="period-to" type="date" value={to} onChange={(e) => setTo(e.target.value)} className="h-9 w-40" />
          </div>
          <Button variant="outline" size="sm" onClick={applyFilters}>
            {t('Show period')}
          </Button>
        </div>
        <SearchAndFilterBar
          searchTerm={searchTerm}
          onSearchChange={setSearchTerm}
          onSearch={(e: React.FormEvent) => {
            e.preventDefault();
            applyFilters();
          }}
          filters={[
            {
              name: 'show',
              label: t('Employees'),
              type: 'select',
              value: show,
              onChange: setShow,
              options: [
                { value: 'all', label: t('All employees') },
                { value: 'with', label: t('With gratuity') },
                { value: 'without', label: t('Without gratuity') },
              ],
            },
          ]}
          showFilters={showFilters}
          setShowFilters={setShowFilters}
          hasActiveFilters={() => searchTerm !== '' || show !== 'all'}
          activeFilterCount={() => (searchTerm ? 1 : 0) + (show !== 'all' ? 1 : 0)}
          onResetFilters={resetFilters}
          onApplyFilters={applyFilters}
          currentPerPage={pageFilters.per_page?.toString() || '25'}
          onPerPageChange={(value: string) =>
            router.get(route('hr.gratuity.index'), listParams({ per_page: parseInt(value) }), { preserveState: true, preserveScroll: true })
          }
        />
      </div>

      <div className="overflow-hidden rounded-lg bg-white shadow dark:bg-gray-900">
        <CrudTable
          columns={columns}
          actions={actions}
          data={rows}
          from={employees?.from || 1}
          onAction={handleAction}
          permissions={permissions}
          entityPermissions={{ view: 'manage-gratuity', edit: 'edit-gratuity', delete: 'edit-gratuity' }}
        />
        <Pagination
          from={employees?.from || 0}
          to={employees?.to || 0}
          total={employees?.total || 0}
          links={employees?.links}
          entityName={t('employees')}
          onPageChange={(url: string) => router.get(url)}
        />
      </div>

      {/* Settings */}
      <Dialog open={!!settingsFor} onOpenChange={(open) => !open && setSettingsFor(null)}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>{t('Gratuity for {{name}}', { name: settingsFor?.name ?? '' })}</DialogTitle>
          </DialogHeader>
          <div className="space-y-4">
            <div className="flex items-center justify-between rounded-md border p-3">
              <div>
                <div className="text-sm font-medium">{t('Build up gratuity')}</div>
                <div className="text-xs text-gray-500">{t('Each payroll adds the percentage of basic pay earned.')}</div>
              </div>
              <Switch
                checked={settingsForm.is_enabled}
                onCheckedChange={(v) => setSettingsForm((f) => ({ ...f, is_enabled: v }))}
                aria-label={t('Build up gratuity')}
              />
            </div>
            {settingsForm.is_enabled && (
              <div className="space-y-1.5">
                <Label htmlFor="gratuity-rate">{t('Agreed percentage')}</Label>
                <div className="flex items-center gap-2">
                  <Input
                    type="number"
                    min={0.01}
                    max={100}
                    step="0.01"
                    id="gratuity-rate"
                    value={settingsForm.rate}
                    onChange={(e) => setSettingsForm((f) => ({ ...f, rate: e.target.value }))}
                    className="w-32"
                  />
                  <span className="text-sm text-gray-500">% {t('of basic pay')}</span>
                </div>
              </div>
            )}
            <div className="space-y-1.5">
              <Label htmlFor="gratuity-from">{t('Starts from')}</Label>
              <Input
                type="date"
                id="gratuity-from"
                value={settingsForm.effective_from}
                onChange={(e) => setSettingsForm((f) => ({ ...f, effective_from: e.target.value }))}
                className="w-48"
              />
              <p className="text-xs text-gray-500">
                {t('Payroll runs processed after saving use this. Runs already processed keep their figures unless unlocked and processed again. Earlier percentages stay in the history.')}
              </p>
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="settings-notes">{t('Notes')}</Label>
              <Textarea id="settings-notes"
                rows={2}
                value={settingsForm.notes}
                onChange={(e) => setSettingsForm((f) => ({ ...f, notes: e.target.value }))}
                placeholder={t('For example: contract signed 1 March')}
              />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setSettingsFor(null)}>
              {t('Cancel')}
            </Button>
            <Button
              disabled={busy || !settingsForm.effective_from || (settingsForm.is_enabled && !(parseFloat(settingsForm.rate) > 0))}
              onClick={() =>
                settingsFor &&
                submit('put', route('hr.gratuity.settings', settingsFor.employee_id), settingsForm, () => setSettingsFor(null))
              }
            >
              {t('Save')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Opening balance */}
      <Dialog open={!!openingFor} onOpenChange={(open) => !open && setOpeningFor(null)}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>{t('Opening balance for {{name}}', { name: openingFor?.name ?? '' })}</DialogTitle>
          </DialogHeader>
          <div className="space-y-4">
            <p className="text-sm text-gray-600">
              {t('Gratuity already owed before AfriPay was used. It can be added once per employee.')}
            </p>
            <div className="space-y-1.5">
              <Label htmlFor="opening-amount">{t('Amount')}</Label>
              <Input
                id="opening-amount"
                type="number"
                min={0.01}
                step="0.01"
                value={openingForm.amount}
                onChange={(e) => setOpeningForm((f) => ({ ...f, amount: e.target.value }))}
              />
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="opening-date">{t('As at')}</Label>
              <Input id="opening-date" type="date" value={openingForm.date} onChange={(e) => setOpeningForm((f) => ({ ...f, date: e.target.value }))} className="w-48" />
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="opening-notes">{t('Notes')}</Label>
              <Textarea id="opening-notes" rows={2} value={openingForm.notes} onChange={(e) => setOpeningForm((f) => ({ ...f, notes: e.target.value }))} />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setOpeningFor(null)}>
              {t('Cancel')}
            </Button>
            <Button
              disabled={busy || !(parseFloat(openingForm.amount) > 0) || !openingForm.date}
              onClick={() =>
                openingFor && submit('post', route('hr.gratuity.opening', openingFor.employee_id), openingForm, () => setOpeningFor(null))
              }
            >
              {t('Save opening balance')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Pay now */}
      <Dialog open={!!payFor} onOpenChange={(open) => !open && setPayFor(null)}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>{t('Pay gratuity to {{name}}', { name: payFor?.name ?? '' })}</DialogTitle>
          </DialogHeader>
          {!payConfirming ? (
            <div className="space-y-4">
              <div className="rounded-md bg-gray-50 p-3 dark:bg-gray-800">
                <div className="text-xs text-gray-500">{t('Open balance')}</div>
                <div className="font-mono text-lg font-semibold">{money(payBalance)}</div>
              </div>
              <div className="space-y-1.5">
                <Label htmlFor="pay-amount">{t('Amount to pay')}</Label>
                <div className="flex gap-2">
                  <Input
                    type="number"
                    min={0.01}
                    max={payBalance}
                    step="0.01"
                    id="pay-amount"
                    value={payForm.amount}
                    onChange={(e) => setPayForm((f) => ({ ...f, amount: e.target.value }))}
                  />
                  <Button variant="outline" type="button" onClick={() => setPayForm((f) => ({ ...f, amount: String(payBalance) }))}>
                    {t('Full balance')}
                  </Button>
                </div>
                {payAmount > payBalance + 0.004 && (
                  <p className="text-xs text-red-600">{t('Amount cannot be more than the open balance.')}</p>
                )}
              </div>
              <div className="space-y-1.5">
                <Label htmlFor="pay-date">{t('Payment date')}</Label>
                <Input id="pay-date" type="date" value={payForm.paid_on} onChange={(e) => setPayForm((f) => ({ ...f, paid_on: e.target.value }))} className="w-48" />
              </div>
              <div className="space-y-1.5">
                <Label htmlFor="pay-reference">{t('Reference')}</Label>
                <Input
                  id="pay-reference"
                  value={payForm.reference}
                  onChange={(e) => setPayForm((f) => ({ ...f, reference: e.target.value }))}
                  placeholder={t('For example: bank transfer number')}
                />
              </div>
              <div className="space-y-1.5">
                <Label htmlFor="pay-notes">{t('Notes')}</Label>
                <Textarea id="pay-notes" rows={2} value={payForm.notes} onChange={(e) => setPayForm((f) => ({ ...f, notes: e.target.value }))} />
              </div>
            </div>
          ) : (
            <div className="space-y-2 text-sm">
              <p>{t('Pay {{amount}} gratuity to {{name}}?', { amount: money(payAmount), name: payFor?.name ?? '' })}</p>
              <p className="text-gray-600">
                {t('Balance after this payment: {{balance}}', { balance: money(Math.round((payBalance - payAmount) * 100) / 100) })}
              </p>
              <p className="text-xs text-gray-500">{t('The payment is recorded in the history and cannot be deleted. A mistake can be reversed.')}</p>
            </div>
          )}
          <DialogFooter>
            {!payConfirming ? (
              <>
                <Button variant="outline" onClick={() => setPayFor(null)}>
                  {t('Cancel')}
                </Button>
                <Button disabled={payInvalid} onClick={() => setPayConfirming(true)}>
                  {t('Continue')}
                </Button>
              </>
            ) : (
              <>
                <Button variant="outline" disabled={busy} onClick={() => setPayConfirming(false)}>
                  {t('Back')}
                </Button>
                <Button
                  disabled={busy || payInvalid}
                  onClick={() =>
                    payFor &&
                    submit('post', route('hr.gratuity.pay', payFor.employee_id), { ...payForm, request_key: payKey }, () => setPayFor(null))
                  }
                >
                  {busy ? t('Paying...') : t('Confirm payment')}
                </Button>
              </>
            )}
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* History */}
      <Dialog open={!!historyFor} onOpenChange={(open) => !open && setHistoryFor(null)}>
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-4xl">
          <DialogHeader>
            <DialogTitle>{t('Gratuity history: {{name}}', { name: historyFor?.name ?? '' })}</DialogTitle>
          </DialogHeader>
          {historyLoading || !history ? (
            <p className="text-sm text-gray-500">{t('Loading...')}</p>
          ) : (
            <div className="space-y-6">
              <div className="grid grid-cols-3 gap-3">
                {[
                  [t('Built up to date'), history.totals.accrued],
                  [t('Paid to date'), history.totals.paid],
                  [t('Balance owed'), history.totals.balance],
                ].map(([label, value]) => (
                  <div key={label as string} className="rounded-md bg-gray-50 p-3 dark:bg-gray-800">
                    <div className="text-xs text-gray-500">{label}</div>
                    <div className="font-mono font-semibold">{money(value as number)}</div>
                  </div>
                ))}
              </div>

              <div>
                <h3 className="mb-2 text-sm font-semibold">{t('Transactions')}</h3>
                {history.transactions.length === 0 ? (
                  <p className="text-sm text-gray-500">{t('Nothing built up or paid yet.')}</p>
                ) : (
                  <div className="overflow-x-auto rounded-md border">
                    <table className="w-full text-sm">
                      <thead>
                        <tr className="border-b bg-gray-50 text-left text-xs text-gray-500 dark:bg-gray-800">
                          <th className="px-3 py-2">{t('Date')}</th>
                          <th className="px-3 py-2">{t('What')}</th>
                          <th className="px-3 py-2">{t('Details')}</th>
                          <th className="px-3 py-2 text-right">{t('Amount')}</th>
                          <th className="px-3 py-2 text-right">{t('Balance after')}</th>
                          <th className="px-3 py-2">{t('By')}</th>
                          {canPay && <th className="px-3 py-2" />}
                        </tr>
                      </thead>
                      <tbody>
                        {history.transactions.map((tx) => {
                          const out = tx.type === 'payment';
                          return (
                            <tr key={tx.id} className="border-b last:border-0">
                              <td className="whitespace-nowrap px-3 py-2">{tx.date}</td>
                              <td className="px-3 py-2">
                                {tx.type_label}
                                {tx.reversed && (
                                  <span className="ml-2 rounded bg-gray-100 px-1.5 py-0.5 text-xs text-gray-600">{t('Reversed')}</span>
                                )}
                              </td>
                              <td className="px-3 py-2 text-xs text-gray-600">
                                {tx.type === 'accrual' && tx.rate !== null && tx.base_amount !== null
                                  ? `${tx.rate}% × ${money(tx.base_amount)}${tx.source ? ` · ${tx.source}` : ''}`
                                  : [tx.source, tx.notes].filter(Boolean).join(' · ')}
                              </td>
                              <td className={`px-3 py-2 text-right font-mono ${out ? 'text-red-600' : 'text-green-700'}`}>
                                {out ? '-' : '+'}
                                {money(tx.amount)}
                              </td>
                              <td className="px-3 py-2 text-right font-mono">{money(tx.balance_after)}</td>
                              <td className="px-3 py-2 text-xs text-gray-600">{tx.processed_by ?? (tx.type === 'accrual' ? t('Payroll') : '')}</td>
                              {canPay && (
                                <td className="px-3 py-2 text-right">
                                  {tx.can_reverse && (
                                    <Button
                                      variant="ghost"
                                      size="sm"
                                      className="h-7 text-red-600"
                                      onClick={() => {
                                        setReverseTarget(tx);
                                        setReverseReason('');
                                      }}
                                    >
                                      {t('Reverse')}
                                    </Button>
                                  )}
                                </td>
                              )}
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>
                )}
              </div>

              <div>
                <h3 className="mb-2 text-sm font-semibold">{t('Percentage history')}</h3>
                {history.rates.length === 0 ? (
                  <p className="text-sm text-gray-500">{t('Gratuity has not been set for this employee.')}</p>
                ) : (
                  <div className="overflow-x-auto rounded-md border">
                    <table className="w-full text-sm">
                      <thead>
                        <tr className="border-b bg-gray-50 text-left text-xs text-gray-500 dark:bg-gray-800">
                          <th className="px-3 py-2">{t('From')}</th>
                          <th className="px-3 py-2">{t('Setting')}</th>
                          <th className="px-3 py-2">{t('Notes')}</th>
                          <th className="px-3 py-2">{t('Changed by')}</th>
                        </tr>
                      </thead>
                      <tbody>
                        {history.rates.map((r) => (
                          <tr key={r.id} className="border-b last:border-0">
                            <td className="whitespace-nowrap px-3 py-2">{r.effective_from}</td>
                            <td className="px-3 py-2">{r.is_enabled ? `${r.rate}%` : t('Off')}</td>
                            <td className="px-3 py-2 text-xs text-gray-600">{r.notes}</td>
                            <td className="px-3 py-2 text-xs text-gray-600">
                              {r.set_by} {r.set_at ? `· ${r.set_at.slice(0, 16)}` : ''}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}
              </div>
            </div>
          )}
        </DialogContent>
      </Dialog>

      {/* Reverse a payment */}
      <Dialog open={!!reverseTarget} onOpenChange={(open) => !open && setReverseTarget(null)}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>{t('Reverse payment')}</DialogTitle>
          </DialogHeader>
          <div className="space-y-3 text-sm">
            <p>
              {t('Put {{amount}} from {{date}} back into the open balance? The payment stays in the history, marked as reversed.', {
                amount: money(reverseTarget?.amount ?? 0),
                date: reverseTarget?.date ?? '',
              })}
            </p>
            <div className="space-y-1.5">
              <Label htmlFor="reverse-reason">{t('Reason')}</Label>
              <Textarea id="reverse-reason" rows={2} value={reverseReason} onChange={(e) => setReverseReason(e.target.value)} />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setReverseTarget(null)}>
              {t('Cancel')}
            </Button>
            <Button
              variant="destructive"
              disabled={busy || reverseReason.trim() === ''}
              onClick={() =>
                historyFor &&
                reverseTarget &&
                submit('post', route('hr.gratuity.reverse', [historyFor.employee_id, reverseTarget.id]), { reason: reverseReason }, () => {
                  setReverseTarget(null);
                  loadHistory(historyFor);
                })
              }
            >
              {t('Reverse payment')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Report */}
      <Dialog open={exportOpen} onOpenChange={setExportOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>{t('Gratuity report')}</DialogTitle>
          </DialogHeader>
          <p className="text-sm text-gray-600">
            {t('Every employee with gratuity: amounts built up and paid from {{from}} to {{to}}, totals to date and the balance owed.', {
              from: pageFilters.from,
              to: pageFilters.to,
            })}
          </p>
          <DialogFooter className="gap-2">
            {(['csv', 'excel', 'pdf'] as const).map((format) => (
              <Button
                key={format}
                variant={format === 'excel' ? 'default' : 'outline'}
                onClick={() => {
                  window.location.href = route('hr.gratuity.export', { format, from: pageFilters.from, to: pageFilters.to });
                  setExportOpen(false);
                }}
              >
                {format === 'csv' ? 'CSV' : format === 'excel' ? 'Excel' : 'PDF'}
              </Button>
            ))}
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </PageTemplate>
  );
}
