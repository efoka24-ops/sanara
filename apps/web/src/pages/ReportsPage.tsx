import { useEffect, useState } from 'react';
import { useT } from '@sanara/i18n';
import { Button, Table } from '@sanara/ui';
import { accessHeader, api } from '../api/client';
import { DocModal, fmt, money } from '../lib/common';

interface Row {
  key: string;
  label: string;
  tickets: number;
  qty: number;
  revenue: number;
  revenue_ht: number;
  cost: number;
  margin: number;
  margin_bp: number;
}
interface SalesReport {
  rows: Row[];
  totals: {
    tickets: number;
    qty: number;
    revenue: number;
    revenue_ht: number;
    cost: number;
    margin: number;
  };
}
interface StockReport {
  value: number;
  dormant_value: number;
  dormant: {
    product_id: string;
    name: string;
    stock: number;
    value: number;
    last_sale: string | null;
  }[];
  rotation: {
    product_id: string;
    name: string;
    stock: number;
    sold_30d: number;
    cover_days: number | null;
    forecast_30d: number;
  }[];
}

const GROUPS = ['day', 'seller', 'family', 'product'] as const;
const iso = (d: Date) =>
  new Date(d.getTime() - d.getTimezoneOffset() * 60_000).toISOString().slice(0, 10);
const PRESETS: Record<string, () => [string, string]> = {
  today: () => [iso(new Date()), iso(new Date())],
  week: () => [iso(new Date(Date.now() - 6 * 86_400_000)), iso(new Date())],
  month: () => {
    const d = new Date();
    return [iso(new Date(d.getFullYear(), d.getMonth(), 1)), iso(d)];
  },
};

/** US30 (maquette C5) : rapports de ventes et de stock, exports Excel et impression. */
export function ReportsPage() {
  const { t } = useT();
  const [[from, to], setRange] = useState<[string, string]>(PRESETS.month!());
  const [group, setGroup] = useState<(typeof GROUPS)[number]>('day');
  const [sales, setSales] = useState<SalesReport | null>(null);
  const [stock, setStock] = useState<StockReport | null>(null);
  const [print, setPrint] = useState(false);
  const query = `from=${from}&to=${to}&group=${group}`;

  useEffect(() => {
    setSales(null);
    api<SalesReport>('GET', `/app/reports/sales?${query}`)
      .then(setSales)
      .catch(() =>
        setSales({
          rows: [],
          totals: { tickets: 0, qty: 0, revenue: 0, revenue_ht: 0, cost: 0, margin: 0 },
        }),
      );
  }, [query]);
  useEffect(() => {
    api<StockReport>('GET', '/app/reports/stock')
      .then(setStock)
      .catch(() => setStock(null));
  }, []);

  async function exportCsv() {
    const base = (import.meta.env.VITE_API_URL as string | undefined) ?? '/api';
    const res = await fetch(`${base}/app/reports/sales?${query}&format=csv`, {
      headers: accessHeader(),
    });
    const url = URL.createObjectURL(await res.blob());
    const a = document.createElement('a');
    a.href = url;
    a.download = `ventes-${from}-${to}.csv`;
    a.click();
    URL.revokeObjectURL(url);
  }
  const rate = (bp: number) =>
    `${(bp / 100).toLocaleString(undefined, { maximumFractionDigits: 1 })} %`;

  return (
    <div className="stack">
      <div className="row">
        <h1>{t('rep.title')}</h1>
        <div className="row">
          <Button variant="secondary" onClick={() => void exportCsv()}>
            {t('rep.excel')}
          </Button>
          <Button variant="secondary" onClick={() => setPrint(true)}>
            {t('rep.print')}
          </Button>
        </div>
      </div>

      <div className="row">
        <div className="tabs" role="group" aria-label={t('rep.period')} style={{ margin: 0 }}>
          {Object.keys(PRESETS).map((p) => (
            <button key={p} type="button" className="chip" onClick={() => setRange(PRESETS[p]!())}>
              {t(`rep.preset.${p}`)}
            </button>
          ))}
        </div>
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

      {sales && (
        <section className="kpis" aria-label={t('rep.totals')}>
          <div className="kpi">
            <span>{t('rep.revenue')}</span>
            <b>{money(sales.totals.revenue)}</b>
          </div>
          <div className="kpi">
            <span>{t('rep.tickets')}</span>
            <b>{fmt(sales.totals.tickets)}</b>
          </div>
          <div className="kpi">
            <span>{t('rep.margin')}</span>
            <b>{money(sales.totals.margin)}</b>
          </div>
          <div className="kpi">
            <span>{t('rep.marginRate')}</span>
            <b>
              {sales.totals.revenue_ht > 0
                ? rate(Math.floor((sales.totals.margin * 10000) / sales.totals.revenue_ht))
                : '—'}
            </b>
          </div>
        </section>
      )}

      <div className="tabs" role="tablist">
        {GROUPS.map((g) => (
          <button
            key={g}
            role="tab"
            aria-selected={group === g}
            className={`chip${group === g ? ' chip--on' : ''}`}
            onClick={() => setGroup(g)}
          >
            {t(`rep.group.${g}`)}
          </button>
        ))}
      </div>
      {sales === null ? (
        <p className="muted">{t('common.loading')}</p>
      ) : sales.rows.length === 0 ? (
        <p className="muted">{t('rep.empty')}</p>
      ) : (
        <Table
          rowKey={(r: Row) => r.key}
          rows={sales.rows}
          columns={[
            { key: 'l', header: t(`rep.group.${group}`), render: (r) => <b>{r.label}</b> },
            { key: 't', header: t('rep.tickets'), render: (r) => fmt(r.tickets) },
            { key: 'q', header: t('rep.qty'), render: (r) => fmt(r.qty) },
            { key: 'c', header: t('rep.revenue'), render: (r) => money(r.revenue) },
            { key: 'm', header: t('rep.margin'), render: (r) => money(r.margin) },
            { key: 'r', header: t('rep.marginRate'), render: (r) => rate(r.margin_bp) },
          ]}
        />
      )}
      <p className="muted">{t('rep.marginHint')}</p>

      {stock && (
        <>
          <h2>{t('rep.stockTitle')}</h2>
          <section className="kpis" aria-label={t('rep.stockTitle')}>
            <div className="kpi">
              <span>{t('st.kpi.value')}</span>
              <b>{money(stock.value)}</b>
            </div>
            <div className="kpi">
              <span>{t('rep.dormantValue')}</span>
              <b>{money(stock.dormant_value)}</b>
            </div>
          </section>
          <section className="panel" aria-labelledby="dormant-title">
            <h3 id="dormant-title">{t('rep.dormant')}</h3>
            {stock.dormant.length === 0 ? (
              <p className="muted">{t('rep.noDormant')}</p>
            ) : (
              <Table
                rowKey={(d) => d.product_id}
                rows={stock.dormant}
                columns={[
                  { key: 'n', header: t('pur.col.product'), render: (d) => d.name },
                  { key: 's', header: t('pur.col.stock'), render: (d) => fmt(d.stock) },
                  { key: 'v', header: t('rep.value'), render: (d) => money(d.value) },
                  {
                    key: 'l',
                    header: t('rep.lastSale'),
                    render: (d) => (d.last_sale ? d.last_sale.slice(0, 10) : t('rep.never')),
                  },
                ]}
              />
            )}
          </section>
          <section className="panel" aria-labelledby="rotation-title">
            <h3 id="rotation-title">{t('rep.rotation')}</h3>
            <Table
              rowKey={(r) => r.product_id}
              rows={stock.rotation.slice(0, 30)}
              columns={[
                { key: 'n', header: t('pur.col.product'), render: (r) => r.name },
                { key: 's', header: t('pur.col.stock'), render: (r) => fmt(r.stock) },
                { key: 'v', header: t('pur.col.sold30'), render: (r) => fmt(r.sold_30d) },
                {
                  key: 'c',
                  header: t('rep.cover'),
                  render: (r) => (r.cover_days === null ? '—' : t('rep.days', { n: r.cover_days })),
                },
                { key: 'f', header: t('rep.forecast'), render: (r) => fmt(r.forecast_30d) },
              ]}
            />
          </section>
        </>
      )}

      {print && (
        <DocModal
          title={t('rep.print')}
          path={`/app/reports/sales?${query}&format=html`}
          onClose={() => setPrint(false)}
        />
      )}
    </div>
  );
}
