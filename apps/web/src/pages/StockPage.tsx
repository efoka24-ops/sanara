import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { useT } from '@sanara/i18n';
import { Badge, Button, Field, Modal, Table, useToast } from '@sanara/ui';
import { api } from '../api/client';
import { useSession } from '../app/session';
import { DocModal, ProductSearch, fmt, money, useErrorText, type ProductLite } from '../lib/common';
import { accessHeader } from '../api/client';

interface Row {
  product_id: string;
  name: string;
  dci: string | null;
  min_stock: number;
  available: number;
  blocked: number;
  next_expiry: string | null;
  state: 'ok' | 'low' | 'out';
  value: number;
}
interface JournalRow {
  at: string;
  kind: string;
  product: string;
  lot: string | null;
  origin: string | null;
  qty: number;
  by: string | null;
}
/** H5 : filtres de la liste du stock. */
const VIEWS = ['all', 'expiring', 'low', 'blocked'] as const;
const in90 = () => new Date(Date.now() + 90 * 86_400_000).toISOString().slice(0, 10);
const localDay = () =>
  new Date(Date.now() - new Date().getTimezoneOffset() * 60_000).toISOString().slice(0, 10);
interface Lot {
  id: string;
  lot_number: string;
  expiry: string;
  status: string;
  unit_cost: number;
  available_qty: number;
}
interface Movement {
  id: string;
  qty: number;
  kind: string;
  reason: string | null;
  created_at: string;
  lot_id: string | null;
}
interface Alert {
  id: string;
  kind: string;
  message: string;
  created_at: string;
  read_at: string | null;
}
interface Destruction {
  id: string;
  number: string;
  date: string;
  product: string;
  lot: string;
  qty: number;
  value: number;
  reason: string;
}
type Tab = 'items' | 'alerts' | 'destructions' | 'journal' | 'transfers';
interface Transfer {
  id: string;
  code: string;
  product: string;
  lot: string;
  qty: number;
  status: string;
  direction: 'in' | 'out';
  sender: string;
  receiver: string | null;
  sent_at: string;
}
const MOTIVES = ['adjustment', 'breakage', 'loss', 'donation', 'sample'];
type Action =
  | { kind: 'receive'; product: ProductLite | null }
  | { kind: 'adjust' | 'quarantine' | 'destroy' | 'transfer'; lot: Lot }
  | null;

const TONE = { ok: 'ok', low: 'wait', out: 'danger' } as const;

export function StockPage() {
  const { t } = useT();
  const toast = useToast();
  const errText = useErrorText();
  const { can } = useSession();
  const [tab, setTab] = useState<Tab>('items');
  const [rows, setRows] = useState<Row[]>([]);
  const [filter, setFilter] = useState('');
  const [view, setView] = useState<(typeof VIEWS)[number]>('all');
  const [day, setDay] = useState(localDay);
  const [journal, setJournal] = useState<JournalRow[] | null>(null);
  const [transfers, setTransfers] = useState<Transfer[]>([]);
  const [code, setCode] = useState('');
  const loadTransfers = useCallback(() => {
    api<{ items: Transfer[] }>('GET', '/app/stock/transfers')
      .then((r) => setTransfers(r.items))
      .catch(() => setTransfers([]));
  }, []);
  useEffect(() => {
    if (tab === 'transfers') loadTransfers();
  }, [tab, loadTransfers]);
  const [alerts, setAlerts] = useState<Alert[]>([]);
  const [destructions, setDestructions] = useState<Destruction[]>([]);
  const [open, setOpen] = useState<Row | null>(null);
  const [lots, setLots] = useState<Lot[]>([]);
  const [moves, setMoves] = useState<Movement[]>([]);
  const [action, setAction] = useState<Action>(null);
  const [f, setF] = useState({
    lot: '',
    expiry: '',
    qty: '',
    cost: '',
    delta: '',
    reason: '',
    method: '',
    witness: '',
    motive: 'adjustment',
  });
  const [error, setError] = useState<string | null>(null);
  const [doc, setDoc] = useState<{ title: string; path: string } | null>(null);
  const write = can('stock.write');

  const loadItems = useCallback(() => {
    api<{ items: Row[] }>('GET', '/app/stock/overview').then((r) => setRows(r.items));
  }, []);
  const loadAlerts = useCallback(() => {
    api<{ items: Alert[] }>('GET', '/app/stock/alerts').then((r) => setAlerts(r.items));
  }, []);
  useEffect(() => {
    loadItems();
    loadAlerts();
    api<{ items: Destruction[] }>('GET', '/app/stock/destructions').then((r) =>
      setDestructions(r.items),
    );
  }, [loadItems, loadAlerts]);

  async function loadLots(r: Row) {
    const [l, m] = await Promise.all([
      api<{ items: Lot[] }>('GET', `/app/stock/products/${r.product_id}/lots`),
      api<{ items: Movement[] }>('GET', `/app/stock/products/${r.product_id}/movements`),
    ]);
    setLots(l.items);
    setMoves(m.items);
  }
  async function openProduct(r: Row) {
    setOpen(r);
    await loadLots(r);
  }
  const refresh = async () => {
    loadItems();
    loadAlerts();
    if (open) await loadLots(open);
  };
  const begin = (a: Action) => {
    setAction(a);
    setError(null);
    setF({
      lot: '',
      expiry: '',
      qty: '',
      cost: '',
      delta: '',
      reason: '',
      method: '',
      witness: '',
      motive: 'adjustment',
    });
  };
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) =>
    setF((x) => ({ ...x, [k]: e.target.value }));

  async function submit() {
    if (!action) return;
    setError(null);
    try {
      if (action.kind === 'receive') {
        const product = action.product ?? (open ? { id: open.product_id } : null);
        if (!product) return;
        const r = await api<{ short_dated: boolean }>('POST', '/app/stock/receipts', {
          product_id: product.id,
          lot_number: f.lot,
          expiry: f.expiry,
          quantity: Number(f.qty),
          unit_cost: Number(f.cost || 0),
        });
        toast(r.short_dated ? t('st.shortDated') : t('st.received'));
      } else if (action.kind === 'adjust' && open) {
        await api('POST', '/app/stock/adjustments', {
          product_id: open.product_id,
          lot_id: action.lot.id,
          delta: Number(f.delta),
          reason: f.reason,
          kind: f.motive,
        });
      } else if (action.kind === 'transfer') {
        const r = await api<{ code: string }>('POST', '/app/stock/transfers', {
          lot_id: action.lot.id,
          qty: Number(f.qty),
          note: f.reason || null,
        });
        toast(t('st.transferSent', { code: r.code }));
        loadTransfers();
      } else if (action.kind === 'quarantine') {
        await api('POST', `/app/stock/lots/${action.lot.id}/quarantine`, { reason: f.reason });
      } else if (action.kind === 'destroy') {
        const r = await api<{ id: string }>('POST', `/app/stock/lots/${action.lot.id}/destroy`, {
          quantity: Number(f.qty),
          reason: f.reason,
          method: f.method || null,
          witness: f.witness || null,
        });
        setDoc({ title: t('st.pv'), path: `/app/stock/destructions/${r.id}/document` });
        api<{ items: Destruction[] }>('GET', '/app/stock/destructions').then((x) =>
          setDestructions(x.items),
        );
      }
      setAction(null);
      await refresh();
    } catch (e) {
      setError(errText(e));
    }
  }
  async function release(l: Lot) {
    try {
      await api('POST', `/app/stock/lots/${l.id}/release`, {});
      await refresh();
    } catch (e) {
      toast(errText(e), 'error');
    }
  }

  const limit = in90();
  const match: Record<(typeof VIEWS)[number], (r: Row) => boolean> = {
    all: () => true,
    expiring: (r) => r.next_expiry !== null && r.next_expiry <= limit,
    low: (r) => r.state !== 'ok',
    blocked: (r) => r.blocked > 0,
  };
  const shown = rows.filter(
    (r) =>
      match[view](r) && `${r.name} ${r.dci ?? ''}`.toLowerCase().includes(filter.toLowerCase()),
  );
  const totalValue = rows.reduce((s, r) => s + r.value, 0);

  useEffect(() => {
    if (tab !== 'journal') return;
    setJournal(null);
    api<{ items: JournalRow[] }>('GET', `/app/stock/journal?from=${day}&to=${day}`)
      .then((r) => setJournal(r.items))
      .catch(() => setJournal([]));
  }, [tab, day]);

  async function importStart(file?: File) {
    if (!file) return;
    try {
      const r = await api<{ received: number; rejected: { line: number; reason: string }[] }>(
        'POST',
        '/app/stock/import',
        { csv: await file.text() },
      );
      toast(
        t('st.importReport', { n: r.received, r: r.rejected.length }) +
          r.rejected
            .slice(0, 3)
            .map(
              (x) =>
                ` · ${t('st.importLine', { line: x.line, reason: t(`st.importReason.${x.reason}`) })}`,
            )
            .join(''),
      );
      loadItems();
    } catch (e) {
      toast(errText(e), 'error');
    }
  }

  async function exportJournal() {
    const base = (import.meta.env.VITE_API_URL as string | undefined) ?? '/api';
    const res = await fetch(`${base}/app/stock/journal?from=${day}&to=${day}&format=csv`, {
      headers: accessHeader(),
    });
    const url = URL.createObjectURL(await res.blob());
    const a = document.createElement('a');
    a.href = url;
    a.download = `mouvements-${day}.csv`;
    a.click();
    URL.revokeObjectURL(url);
  }
  const unread = alerts.filter((a) => !a.read_at).length;

  return (
    <div>
      <div className="row">
        <h1>{t('st.title')}</h1>
        <div className="row">
          {can('stock.read') && (
            <Link className="sa-btn sa-btn--secondary" to="/app/stock/inventaire">
              {t('st.inventory')}
            </Link>
          )}
          {write && (
            <label className="sa-btn sa-btn--secondary">
              {t('st.import')}
              <input
                type="file"
                accept=".csv,text/csv"
                hidden
                onChange={(e) => void importStart(e.target.files?.[0])}
              />
            </label>
          )}
          {write && (
            <Button onClick={() => begin({ kind: 'receive', product: null })}>
              {t('st.receive')}
            </Button>
          )}
        </div>
      </div>

      <section className="kpis" aria-label={t('st.kpis')}>
        <div className="kpi">
          <span>{t('st.kpi.refs')}</span>
          <b>{fmt(rows.length)}</b>
        </div>
        <div className="kpi">
          <span>{t('st.kpi.value')}</span>
          <b>{money(totalValue)}</b>
        </div>
        <div className="kpi">
          <span>{t('st.kpi.expiring')}</span>
          <b>{fmt(rows.filter(match.expiring).length)}</b>
        </div>
        <div className="kpi">
          <span>{t('st.kpi.out')}</span>
          <b>{fmt(rows.filter((r) => r.state === 'out').length)}</b>
        </div>
      </section>

      <div className="tabs" role="tablist">
        {(
          ['items', 'alerts', 'destructions', ...(write ? ['journal', 'transfers'] : [])] as Tab[]
        ).map((k) => (
          <button
            key={k}
            role="tab"
            aria-selected={tab === k}
            className={`chip${tab === k ? ' chip--on' : ''}`}
            onClick={() => setTab(k)}
          >
            {t(`st.tab.${k}`)}
            {k === 'alerts' && unread > 0 ? ` (${unread})` : ''}
          </button>
        ))}
      </div>

      {tab === 'items' && (
        <>
          <div className="row" style={{ margin: '14px 0' }}>
            <div className="tabs" role="group" aria-label={t('st.views')} style={{ margin: 0 }}>
              {VIEWS.map((v) => (
                <button
                  key={v}
                  type="button"
                  className={`chip${view === v ? ' chip--on' : ''}`}
                  aria-pressed={view === v}
                  onClick={() => setView(v)}
                >
                  {t(`st.view.${v}`)}
                </button>
              ))}
            </div>
            <input
              className="search"
              aria-label={t('st.search')}
              placeholder={t('st.search')}
              value={filter}
              onChange={(e) => setFilter(e.target.value)}
            />
          </div>
          <Table
            rowKey={(r) => r.product_id}
            rows={shown}
            columns={[
              {
                key: 'n',
                header: t('st.col.product'),
                render: (r) => (
                  <button className="link-strong" onClick={() => openProduct(r)}>
                    {r.name}
                  </button>
                ),
              },
              { key: 'a', header: t('st.col.available'), render: (r) => fmt(r.available) },
              { key: 'm', header: t('st.col.min'), render: (r) => fmt(r.min_stock) },
              {
                key: 'b',
                header: t('st.col.blocked'),
                render: (r) => (r.blocked > 0 ? fmt(r.blocked) : ''),
              },
              { key: 'e', header: t('st.col.expiry'), render: (r) => r.next_expiry ?? '' },
              {
                key: 's',
                header: t('st.col.state'),
                render: (r) => <Badge tone={TONE[r.state]}>{t(`st.state.${r.state}`)}</Badge>,
              },
            ]}
          />
        </>
      )}

      {tab === 'transfers' && (
        <section className="stack" aria-label={t('st.tab.transfers')}>
          <form
            className="row"
            onSubmit={async (e) => {
              e.preventDefault();
              try {
                const r = await api<{ product: string; qty: number }>(
                  'POST',
                  '/app/stock/transfers/receive',
                  { code },
                );
                toast(t('st.transferReceived', { product: r.product, qty: r.qty }));
                setCode('');
                loadTransfers();
                loadItems();
              } catch (err) {
                toast(errText(err), 'error');
              }
            }}
          >
            <Field
              label={t('st.transferCode')}
              value={code}
              onChange={(e) => setCode(e.target.value.toUpperCase())}
            />
            <Button type="submit" disabled={code.trim() === ''}>
              {t('st.transferReceive')}
            </Button>
          </form>
          <Table
            rowKey={(x: Transfer) => x.id}
            rows={transfers}
            columns={[
              { key: 'c', header: t('st.transferCode'), render: (x) => <b>{x.code}</b> },
              {
                key: 'd',
                header: '',
                render: (x) =>
                  t(x.direction === 'out' ? 'st.transferOut' : 'st.transferIn', {
                    name: x.direction === 'out' ? (x.receiver ?? '…') : x.sender,
                  }),
              },
              {
                key: 'p',
                header: t('st.col.productLot'),
                render: (x) => `${x.product} · ${x.lot} × ${x.qty}`,
              },
              {
                key: 's',
                header: t('st.col.state'),
                render: (x) => (
                  <Badge
                    tone={
                      x.status === 'received' ? 'ok' : x.status === 'cancelled' ? 'neutral' : 'wait'
                    }
                  >
                    {t(`st.transferStatus.${x.status}`)}
                  </Badge>
                ),
              },
              {
                key: 'a',
                header: '',
                render: (x) =>
                  x.direction === 'out' && x.status === 'in_transit' ? (
                    <Button
                      size="sm"
                      variant="secondary"
                      onClick={async () => {
                        await api('POST', `/app/stock/transfers/${x.id}/cancel`, {});
                        loadTransfers();
                        loadItems();
                      }}
                    >
                      {t('common.cancel')}
                    </Button>
                  ) : null,
              },
            ]}
          />
        </section>
      )}

      {tab === 'journal' && (
        <section className="stack" aria-label={t('st.tab.journal')}>
          <div className="row" style={{ margin: '14px 0' }}>
            <label className="sa-field">
              <span className="sa-field__label">{t('st.journalDay')}</span>
              <input
                className="sa-field__input"
                type="date"
                value={day}
                onChange={(e) => e.target.value && setDay(e.target.value)}
              />
            </label>
            <Button variant="secondary" onClick={() => void exportJournal()}>
              {t('st.export')}
            </Button>
          </div>
          {journal === null ? (
            <p className="muted">{t('common.loading')}</p>
          ) : journal.length === 0 ? (
            <p className="muted">{t('st.journalEmpty')}</p>
          ) : (
            <Table
              rowKey={(m: JournalRow) => `${m.at}${m.product}${m.qty}${m.origin}`}
              rows={journal}
              columns={[
                {
                  key: 'h',
                  header: t('st.col.time'),
                  render: (m) =>
                    new Date(m.at.replace(' ', 'T') + 'Z').toLocaleTimeString([], {
                      hour: '2-digit',
                      minute: '2-digit',
                    }),
                },
                { key: 'k', header: t('st.col.type'), render: (m) => t(`st.kind.${m.kind}`) },
                {
                  key: 'p',
                  header: t('st.col.productLot'),
                  render: (m) => (m.lot ? `${m.product} · ${m.lot}` : m.product),
                },
                { key: 'o', header: t('st.col.origin'), render: (m) => m.origin ?? '' },
                {
                  key: 'q',
                  header: t('st.col.qty'),
                  render: (m) => (m.qty > 0 ? `+${fmt(m.qty)}` : fmt(m.qty)),
                },
                { key: 'b', header: t('st.col.by'), render: (m) => m.by ?? t('st.system') },
              ]}
            />
          )}
        </section>
      )}

      {tab === 'alerts' && (
        <div className="panel">
          {alerts.length === 0 && <p className="muted">{t('st.noAlerts')}</p>}
          <ul className="sessions">
            {alerts.map((a) => (
              <li key={a.id}>
                <span>
                  <Badge
                    tone={
                      a.kind === 'out' || a.kind === 'expired' || a.kind === 'expiry_30'
                        ? 'danger'
                        : 'wait'
                    }
                  >
                    {a.kind}
                  </Badge>{' '}
                  {a.message}
                </span>
                <span className="muted">{a.created_at.slice(0, 10)}</span>
              </li>
            ))}
          </ul>
          {unread > 0 && (
            <Button
              variant="secondary"
              onClick={async () => {
                await api('POST', '/app/stock/alerts/read', {});
                loadAlerts();
              }}
            >
              {t('st.markRead')}
            </Button>
          )}
        </div>
      )}

      {tab === 'destructions' && (
        <Table
          rowKey={(d) => d.number}
          rows={destructions}
          columns={[
            { key: 'n', header: 'N°', render: (d) => d.number },
            { key: 'd', header: 'Date', render: (d) => d.date.slice(0, 10) },
            {
              key: 'p',
              header: t('st.col.product'),
              render: (d) => `${d.product} (${t('st.lot')} ${d.lot})`,
            },
            { key: 'q', header: t('st.qty'), render: (d) => fmt(d.qty) },
            { key: 'r', header: t('st.reason'), render: (d) => d.reason },
            {
              key: 'x',
              header: '',
              render: (d) => (
                <button
                  className="link-strong"
                  onClick={() =>
                    setDoc({ title: t('st.pv'), path: `/app/stock/destructions/${d.id}/document` })
                  }
                >
                  {t('st.pv')}
                </button>
              ),
            },
          ]}
        />
      )}

      {open && !action && (
        <Modal title={open.name} onClose={() => setOpen(null)}>
          <h3>{t('st.lots')}</h3>
          <Table
            rowKey={(l) => l.id}
            rows={lots}
            columns={[
              { key: 'l', header: t('st.lot'), render: (l) => l.lot_number },
              { key: 'e', header: t('st.expiry'), render: (l) => l.expiry },
              {
                key: 's',
                header: t('st.col.state'),
                render: (l) => (
                  <Badge tone={l.status === 'available' ? 'ok' : 'danger'}>
                    {t(`st.status.${l.status}`)}
                  </Badge>
                ),
              },
              { key: 'q', header: t('st.qty'), render: (l) => fmt(l.available_qty) },
              {
                key: 'a',
                header: '',
                render: (l) =>
                  write && l.status !== 'destroyed' ? (
                    <span className="row">
                      <button
                        className="link-strong"
                        onClick={() => begin({ kind: 'adjust', lot: l })}
                      >
                        {t('st.adjust')}
                      </button>
                      {l.status === 'available' && l.available_qty > 0 && (
                        <button
                          className="link-strong"
                          onClick={() => begin({ kind: 'transfer', lot: l })}
                        >
                          {t('st.transfer')}
                        </button>
                      )}
                      {l.status === 'available' && (
                        <button
                          className="link-strong"
                          onClick={() => begin({ kind: 'quarantine', lot: l })}
                        >
                          {t('st.quarantine')}
                        </button>
                      )}
                      {l.status === 'quarantine' && (
                        <button className="link-strong" onClick={() => release(l)}>
                          {t('st.release')}
                        </button>
                      )}
                      {can('stock.destroy') &&
                        (l.status === 'quarantine' || l.status === 'expired') && (
                          <button
                            className="link-strong"
                            onClick={() => begin({ kind: 'destroy', lot: l })}
                          >
                            {t('st.destroy')}
                          </button>
                        )}
                    </span>
                  ) : null,
              },
            ]}
          />
          <h3>{t('st.movements')}</h3>
          <ul className="sessions">
            {moves.slice(0, 12).map((m) => (
              <li key={m.id}>
                <span>
                  {m.qty > 0 ? '+' : ''}
                  {m.qty} · {m.kind} <span className="muted">{m.reason ?? ''}</span>
                </span>
                <span className="muted">{m.created_at.slice(0, 16)}</span>
              </li>
            ))}
          </ul>
          <div className="actions">
            {write && (
              <Button
                variant="secondary"
                onClick={() =>
                  begin({ kind: 'receive', product: { id: open.product_id } as ProductLite })
                }
              >
                {t('st.receive')}
              </Button>
            )}
            <Button onClick={() => setOpen(null)}>{t('common.close')}</Button>
          </div>
        </Modal>
      )}

      {action && (
        <Modal
          title={t(`st.${action.kind === 'receive' ? 'receive' : action.kind}`).replace('+ ', '')}
          onClose={() => setAction(null)}
        >
          <div className="stack">
            {action.kind === 'receive' && !action.product && !open && (
              <ProductSearch
                label={t('st.pick')}
                onPick={(p) => setAction({ kind: 'receive', product: p })}
                autoFocus
              />
            )}
            {action.kind === 'receive' && action.product && 'name' in action.product && (
              <b>{action.product.name}</b>
            )}
            {action.kind === 'receive' && (action.product || open) && (
              <>
                <Field label={t('st.lot')} value={f.lot} onChange={set('lot')} />
                <div className="grid2">
                  <Field
                    label={t('st.expiry')}
                    type="date"
                    value={f.expiry}
                    onChange={set('expiry')}
                  />
                  <Field
                    label={t('st.qty')}
                    type="number"
                    min={1}
                    value={f.qty}
                    onChange={set('qty')}
                  />
                </div>
                <Field
                  label={t('st.cost')}
                  type="number"
                  min={0}
                  value={f.cost}
                  onChange={set('cost')}
                />
              </>
            )}
            {action.kind === 'adjust' && (
              <>
                <Field
                  label={t('st.delta')}
                  type="number"
                  value={f.delta}
                  onChange={set('delta')}
                />
                <label className="sa-field">
                  <span className="sa-field__label">{t('st.motive')}</span>
                  <select className="sa-field__input" value={f.motive} onChange={set('motive')}>
                    {MOTIVES.map((m) => (
                      <option key={m} value={m}>
                        {t(`st.kind.${m}`)}
                      </option>
                    ))}
                  </select>
                </label>
                <Field label={t('st.reason')} value={f.reason} onChange={set('reason')} />
              </>
            )}
            {action.kind === 'transfer' && (
              <>
                <p className="muted">{t('st.transferHint')}</p>
                <Field
                  label={t('st.qty')}
                  type="number"
                  min={1}
                  value={f.qty}
                  onChange={set('qty')}
                />
                <Field label={t('st.transferNote')} value={f.reason} onChange={set('reason')} />
              </>
            )}
            {action.kind === 'quarantine' && (
              <Field label={t('st.reason')} value={f.reason} onChange={set('reason')} />
            )}
            {action.kind === 'destroy' && (
              <>
                <Field
                  label={t('st.qty')}
                  type="number"
                  min={1}
                  value={f.qty}
                  onChange={set('qty')}
                />
                <Field label={t('st.reason')} value={f.reason} onChange={set('reason')} />
                <div className="grid2">
                  <Field label={t('st.method')} value={f.method} onChange={set('method')} />
                  <Field label={t('st.witness')} value={f.witness} onChange={set('witness')} />
                </div>
              </>
            )}
            {error && (
              <div role="alert" className="form-error">
                {error}
              </div>
            )}
          </div>
          <div className="actions">
            <Button variant="secondary" onClick={() => setAction(null)}>
              {t('common.cancel')}
            </Button>
            <Button onClick={submit}>{t('common.save')}</Button>
          </div>
        </Modal>
      )}
      {doc && <DocModal title={doc.title} path={doc.path} onClose={() => setDoc(null)} />}
    </div>
  );
}
