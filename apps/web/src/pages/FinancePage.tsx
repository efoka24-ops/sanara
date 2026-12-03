import { useCallback, useEffect, useState } from 'react';
import { useT } from '@sanara/i18n';
import { Badge, Button, Field, Table, useToast } from '@sanara/ui';
import { accessHeader, api } from '../api/client';
import { useSession } from '../app/session';
import { money, useErrorText } from '../lib/common';

interface Expense {
  id: string;
  spent_on: string;
  category: string;
  label: string;
  amount: number;
  vat_amount: number;
  method: string;
  reference: string | null;
  cancelled_at: string | null;
}
interface Entry {
  journal: string;
  date: string;
  account: string;
  label: string;
  debit: number;
  credit: number;
  piece: string;
}
interface Summary {
  vat: { collected: number; deductible: number; due: number };
  journals: Record<string, { account: string; debit: number; credit: number; balance: number }>;
  locks: { period: string; locked_at: string }[];
  plan: Record<string, string>;
}

const CATEGORIES = [
  'rent',
  'utilities',
  'salaries',
  'transport',
  'maintenance',
  'supplies',
  'bank',
  'taxes',
  'marketing',
  'other',
];
const TABS = ['expenses', 'summary', 'entries', 'locks', 'plan'] as const;
const iso = (d: Date) =>
  new Date(d.getTime() - d.getTimezoneOffset() * 60_000).toISOString().slice(0, 10);

/** US31 : dépenses, TVA, journaux, écritures au plan OHADA, clôtures. */
export function FinancePage() {
  const { t } = useT();
  const toast = useToast();
  const errText = useErrorText();
  const { can } = useSession();
  const write = can('finance.write');
  const now = new Date();
  const [[from, to], setRange] = useState<[string, string]>([
    iso(new Date(now.getFullYear(), now.getMonth(), 1)),
    iso(now),
  ]);
  const [tab, setTab] = useState<(typeof TABS)[number]>('expenses');
  const [expenses, setExpenses] = useState<Expense[]>([]);
  const [summary, setSummary] = useState<Summary | null>(null);
  const [entries, setEntries] = useState<Entry[] | null>(null);
  const [form, setForm] = useState({
    spent_on: iso(now),
    category: 'utilities',
    label: '',
    amount: '',
    vat_amount: '',
    method: 'cash',
    reference: '',
  });
  const [period, setPeriod] = useState(
    iso(new Date(now.getFullYear(), now.getMonth() - 1, 1)).slice(0, 7),
  );
  const [plan, setPlan] = useState<Record<string, string>>({});
  const [error, setError] = useState<string | null>(null);
  const q = `from=${from}&to=${to}`;

  const load = useCallback(() => {
    api<{ items: Expense[] }>('GET', `/app/finance/expenses?${q}`).then((r) =>
      setExpenses(r.items),
    );
    api<Summary>('GET', `/app/finance/summary?${q}`).then((s) => {
      setSummary(s);
      setPlan(s.plan);
    });
    api<{ items: Entry[] }>('GET', `/app/finance/entries?${q}`).then((r) => setEntries(r.items));
  }, [q]);
  useEffect(load, [load]);

  async function run(p: Promise<unknown>, ok: string) {
    setError(null);
    try {
      await p;
      toast(ok);
      load();
      return true;
    } catch (e) {
      setError(errText(e));
      return false;
    }
  }

  async function exportEntries() {
    const base = (import.meta.env.VITE_API_URL as string | undefined) ?? '/api';
    const res = await fetch(`${base}/app/finance/entries?${q}&format=csv`, {
      headers: accessHeader(),
    });
    const url = URL.createObjectURL(await res.blob());
    const a = document.createElement('a');
    a.href = url;
    a.download = `ecritures-${from}-${to}.csv`;
    a.click();
    URL.revokeObjectURL(url);
  }

  return (
    <div className="stack">
      <div className="row">
        <h1>{t('fin.title')}</h1>
        <div className="row">
          <label className="sa-field">
            <span className="sa-field__label">{t('rep.from')}</span>
            <input
              className="sa-field__input"
              type="date"
              value={from}
              onChange={(e) => e.target.value && setRange([e.target.value, to])}
            />
          </label>
          <label className="sa-field">
            <span className="sa-field__label">{t('rep.to')}</span>
            <input
              className="sa-field__input"
              type="date"
              value={to}
              onChange={(e) => e.target.value && setRange([from, e.target.value])}
            />
          </label>
        </div>
      </div>
      <div className="tabs" role="tablist">
        {TABS.map((k) => (
          <button
            key={k}
            role="tab"
            aria-selected={tab === k}
            className={`chip${tab === k ? ' chip--on' : ''}`}
            onClick={() => setTab(k)}
          >
            {t(`fin.tab.${k}`)}
          </button>
        ))}
      </div>
      {error && (
        <div role="alert" className="form-error">
          {error}
        </div>
      )}

      {tab === 'expenses' && (
        <>
          {write && (
            <section className="panel" aria-labelledby="exp-title">
              <h2 id="exp-title">{t('fin.newExpense')}</h2>
              <div className="grid3">
                <Field
                  label={t('fin.date')}
                  type="date"
                  value={form.spent_on}
                  onChange={(e) => setForm({ ...form, spent_on: e.target.value })}
                />
                <label className="sa-field">
                  <span className="sa-field__label">{t('fin.category')}</span>
                  <select
                    className="sa-field__input"
                    value={form.category}
                    onChange={(e) => setForm({ ...form, category: e.target.value })}
                  >
                    {CATEGORIES.map((c) => (
                      <option key={c} value={c}>
                        {t(`fin.cat.${c}`)}
                      </option>
                    ))}
                  </select>
                </label>
                <Field
                  label={t('fin.label')}
                  value={form.label}
                  onChange={(e) => setForm({ ...form, label: e.target.value })}
                />
                <Field
                  label={t('fin.amount')}
                  type="number"
                  min={1}
                  value={form.amount}
                  onChange={(e) => setForm({ ...form, amount: e.target.value })}
                />
                <Field
                  label={t('fin.vat')}
                  type="number"
                  min={0}
                  value={form.vat_amount}
                  onChange={(e) => setForm({ ...form, vat_amount: e.target.value })}
                />
                <label className="sa-field">
                  <span className="sa-field__label">{t('fin.method')}</span>
                  <select
                    className="sa-field__input"
                    value={form.method}
                    onChange={(e) => setForm({ ...form, method: e.target.value })}
                  >
                    {['cash', 'bank', 'momo'].map((m) => (
                      <option key={m} value={m}>
                        {t(`fin.m.${m}`)}
                      </option>
                    ))}
                  </select>
                </label>
                <Field
                  label={t('fin.reference')}
                  value={form.reference}
                  onChange={(e) => setForm({ ...form, reference: e.target.value })}
                />
              </div>
              <Button
                onClick={async () => {
                  const ok = await run(
                    api('POST', '/app/finance/expenses', {
                      ...form,
                      amount: Number(form.amount),
                      vat_amount: Number(form.vat_amount || 0),
                      reference: form.reference || null,
                    }),
                    t('fin.saved'),
                  );
                  if (ok)
                    setForm({ ...form, label: '', amount: '', vat_amount: '', reference: '' });
                }}
              >
                {t('fin.add')}
              </Button>
            </section>
          )}
          <Table
            rowKey={(e: Expense) => e.id}
            rows={expenses}
            columns={[
              { key: 'd', header: t('fin.date'), render: (e) => e.spent_on },
              { key: 'c', header: t('fin.category'), render: (e) => t(`fin.cat.${e.category}`) },
              {
                key: 'l',
                header: t('fin.label'),
                render: (e) => (e.cancelled_at ? <s>{e.label}</s> : e.label),
              },
              { key: 'a', header: t('fin.amount'), render: (e) => money(e.amount) },
              { key: 'm', header: t('fin.method'), render: (e) => t(`fin.m.${e.method}`) },
              {
                key: 'x',
                header: '',
                render: (e) =>
                  e.cancelled_at ? (
                    <Badge tone="neutral">{t('fin.cancelled')}</Badge>
                  ) : write ? (
                    <Button
                      size="sm"
                      variant="secondary"
                      onClick={() =>
                        void run(
                          api('POST', `/app/finance/expenses/${e.id}/cancel`),
                          t('fin.cancelledToast'),
                        )
                      }
                    >
                      {t('common.cancel')}
                    </Button>
                  ) : null,
              },
            ]}
          />
        </>
      )}

      {tab === 'summary' && summary && (
        <>
          <section className="kpis" aria-label={t('fin.vatTitle')}>
            <div className="kpi">
              <span>{t('fin.vatCollected')}</span>
              <b>{money(summary.vat.collected)}</b>
            </div>
            <div className="kpi">
              <span>{t('fin.vatDeductible')}</span>
              <b>{money(summary.vat.deductible)}</b>
            </div>
            <div className="kpi">
              <span>{t(summary.vat.due >= 0 ? 'fin.vatDue' : 'fin.vatCredit')}</span>
              <b>{money(Math.abs(summary.vat.due))}</b>
            </div>
          </section>
          <section className="kpis" aria-label={t('fin.journals')}>
            {Object.entries(summary.journals).map(([k, j]) => (
              <div className="kpi" key={k}>
                <span>
                  {t(`fin.m.${k}`)} · {j.account}
                </span>
                <b>{money(j.balance)}</b>
                <small className="muted">
                  {t('fin.in')} {money(j.debit)} · {t('fin.out')} {money(j.credit)}
                </small>
              </div>
            ))}
          </section>
        </>
      )}

      {tab === 'entries' && (
        <>
          <Button variant="secondary" onClick={() => void exportEntries()}>
            {t('fin.export')}
          </Button>
          {entries && (
            <Table
              rowKey={(e: Entry) => `${e.piece}${e.account}${e.debit}${e.credit}${e.label}`}
              rows={entries}
              columns={[
                { key: 'j', header: t('fin.journal'), render: (e) => e.journal },
                { key: 'd', header: t('fin.date'), render: (e) => e.date },
                { key: 'a', header: t('fin.account'), render: (e) => <b>{e.account}</b> },
                { key: 'l', header: t('fin.label'), render: (e) => e.label },
                {
                  key: 'db',
                  header: t('fin.debit'),
                  render: (e) => (e.debit ? money(e.debit) : ''),
                },
                {
                  key: 'cr',
                  header: t('fin.credit'),
                  render: (e) => (e.credit ? money(e.credit) : ''),
                },
              ]}
            />
          )}
        </>
      )}

      {tab === 'locks' && summary && (
        <section className="panel stack">
          <p className="muted">{t('fin.locksHint')}</p>
          {write && (
            <div className="row">
              <Field
                label={t('fin.period')}
                value={period}
                onChange={(e) => setPeriod(e.target.value)}
              />
              <Button
                onClick={() =>
                  void run(api('POST', '/app/finance/locks', { period }), t('fin.locked'))
                }
              >
                {t('fin.lock')}
              </Button>
            </div>
          )}
          <ul className="plain-list">
            {summary.locks.map((l) => (
              <li key={l.period}>
                <Badge tone="ok">{l.period}</Badge>{' '}
                {t('fin.lockedOn', { date: l.locked_at.slice(0, 10) })}
              </li>
            ))}
          </ul>
        </section>
      )}

      {tab === 'plan' && (
        <section className="panel stack">
          <p className="muted">{t('fin.planHint')}</p>
          <div className="grid3">
            {Object.entries(plan).map(([k, v]) => (
              <Field
                key={k}
                label={t(`fin.acc.${k}`)}
                value={v}
                disabled={!write}
                onChange={(e) => setPlan({ ...plan, [k]: e.target.value })}
              />
            ))}
          </div>
          {write && (
            <Button
              onClick={() =>
                void run(api('PUT', '/app/finance/plan', { accounts: plan }), t('fin.planSaved'))
              }
            >
              {t('common.save')}
            </Button>
          )}
        </section>
      )}
    </div>
  );
}
