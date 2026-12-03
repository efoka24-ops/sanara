import { useCallback, useEffect, useState } from 'react';
import { useT } from '@sanara/i18n';
import { Badge, Button, Field, Modal, Table, useToast } from '@sanara/ui';
import { api, ApiError } from '../api/client';
import { ProductSearch, fmt, money, useErrorText, type ProductLite } from '../lib/common';

interface Supplier {
  id: string;
  name: string;
  phone: string | null;
  email: string | null;
  payment_days: number;
  active: boolean;
}
interface Suggestion {
  product_id: string;
  name: string;
  stock: number;
  min: number;
  sold_30d: number;
  last_year: number;
  suggested: number;
  supplier: string | null;
}
interface OrderRow {
  id: string;
  number: string;
  status: string;
  supplier: string;
  total: number;
  ordered: number;
  received: number;
  created_at: string;
}
interface OrderLine {
  id: string;
  name: string;
  qty_ordered: number;
  qty_received: number;
  remaining: number;
  unit_cost: number;
}
interface Order {
  id: string;
  number: string;
  status: string;
  supplier: string;
  lines: OrderLine[];
}
interface Receipt {
  id: string;
  number: string;
  created_at: string;
  delivery_note: string | null;
  total: number;
  supplier: string;
  invoice: string | null;
  gap: number | null;
}
interface Debt {
  id: string;
  number: string;
  supplier: string;
  due_date: string;
  total: number;
  gap: number;
  days_left: number;
}
interface SupplierReturn {
  id: string;
  number: string;
  product: string;
  lot_number: string;
  qty: number;
  supplier: string;
  credit_amount: number;
  credit_received_at: string | null;
}
interface ReceiveLine {
  order_line_id?: string;
  product?: ProductLite;
  name: string;
  qty: string;
  lot_number: string;
  expiry: string;
  unit_cost: string;
}

const TABS = ['suggestions', 'orders', 'receipts', 'debts', 'returns', 'suppliers'] as const;
type Tab = (typeof TABS)[number];
const ORDER_TONE: Record<string, 'ok' | 'wait' | 'danger' | 'neutral'> = {
  draft: 'neutral',
  sent: 'wait',
  partial: 'wait',
  received: 'ok',
  cancelled: 'danger',
};

/** US15, US16 (maquette H9) : achats et fournisseurs. */
export function PurchasesPage() {
  const { t } = useT();
  const toast = useToast();
  const errText = useErrorText();
  const [tab, setTab] = useState<Tab>('suggestions');
  const [suppliers, setSuppliers] = useState<Supplier[]>([]);
  const [suggestions, setSuggestions] = useState<Suggestion[]>([]);
  const [orders, setOrders] = useState<OrderRow[]>([]);
  const [receipts, setReceipts] = useState<Receipt[]>([]);
  const [debts, setDebts] = useState<{
    items: Debt[];
    total: number;
    overdue: number;
    due_soon: number;
  } | null>(null);
  const [returns, setReturns] = useState<SupplierReturn[]>([]);
  const [newOrder, setNewOrder] = useState<{
    supplier_id: string;
    lines: { product: ProductLite; qty: string; cost: string }[];
  } | null>(null);
  const [receiving, setReceiving] = useState<{
    order: Order | null;
    supplier_id: string;
    note: string;
    lines: ReceiveLine[];
  } | null>(null);
  const [invoicing, setInvoicing] = useState<Receipt | null>(null);
  const [inv, setInv] = useState({ number: '', date: '', due: '', total: '' });
  const [supplierForm, setSupplierForm] = useState<Partial<Supplier> | null>(null);
  const [returning, setReturning] = useState<{
    supplier_id: string;
    product: ProductLite | null;
    lots: { id: string; lot_number: string; available_qty: number }[];
    lot_id: string;
    qty: string;
    reason: string;
  } | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    void api<{ items: Supplier[] }>('GET', '/app/purchases/suppliers').then((r) =>
      setSuppliers(r.items),
    );
    void api<{ items: Suggestion[] }>('GET', '/app/purchases/suggestions').then((r) =>
      setSuggestions(r.items),
    );
    void api<{ items: OrderRow[] }>('GET', '/app/purchases/orders').then((r) => setOrders(r.items));
    void api<{ items: Receipt[] }>('GET', '/app/purchases/receipts').then((r) =>
      setReceipts(r.items),
    );
    void api<{ items: Debt[]; total: number; overdue: number; due_soon: number }>(
      'GET',
      '/app/purchases/debts',
    ).then(setDebts);
    void api<{ items: SupplierReturn[] }>('GET', '/app/purchases/returns').then((r) =>
      setReturns(r.items),
    );
  }, []);
  useEffect(load, [load]);

  async function run(p: Promise<unknown>, ok?: string) {
    setError(null);
    try {
      await p;
      if (ok) toast(ok);
      load();
      return true;
    } catch (e) {
      setError(errText(e));
      return false;
    }
  }

  async function openReceive(o: OrderRow | null) {
    setError(null);
    if (!o) {
      setReceiving({ order: null, supplier_id: suppliers[0]?.id ?? '', note: '', lines: [] });
      return;
    }
    const order = await api<Order>('GET', `/app/purchases/orders/${o.id}`);
    setReceiving({
      order,
      supplier_id: '',
      note: '',
      lines: order.lines
        .filter((l) => l.remaining > 0)
        .map((l) => ({
          order_line_id: l.id,
          name: l.name,
          qty: String(l.remaining),
          lot_number: '',
          expiry: '',
          unit_cost: String(l.unit_cost),
        })),
    });
  }

  async function submitReceive() {
    if (!receiving) return;
    setError(null);
    try {
      const r = await api<{
        number: string;
        total: number;
        short_dated: { product: string; lot: string; expiry: string }[];
      }>('POST', '/app/purchases/receipts', {
        order_id: receiving.order?.id,
        supplier_id: receiving.order ? undefined : receiving.supplier_id,
        delivery_note: receiving.note,
        lines: receiving.lines.map((l) => ({
          order_line_id: l.order_line_id,
          product_id: l.product?.id,
          qty: Number(l.qty),
          lot_number: l.lot_number,
          expiry: l.expiry,
          unit_cost: Number(l.unit_cost),
        })),
      });
      toast(t('pur.received', { number: r.number, total: money(r.total) }));
      for (const s of r.short_dated) toast(t('pur.shortDated', s), 'error');
      setReceiving(null);
      load();
    } catch (e) {
      setError(
        e instanceof ApiError && e.code === 'validation_failed' ? t('pur.checkLines') : errText(e),
      );
    }
  }

  const supplierOptions = suppliers.filter((s) => s.active);

  return (
    <div>
      <div className="row">
        <h1>{t('pur.title')}</h1>
        <div className="row">
          <Button
            variant="secondary"
            onClick={() => void openReceive(null)}
            disabled={supplierOptions.length === 0}
          >
            {t('pur.receiveFree')}
          </Button>
          <Button
            onClick={() => setNewOrder({ supplier_id: supplierOptions[0]?.id ?? '', lines: [] })}
            disabled={supplierOptions.length === 0}
          >
            {t('pur.newOrder')}
          </Button>
        </div>
      </div>
      {supplierOptions.length === 0 && <p className="notice">{t('pur.noSupplier')}</p>}

      <div className="tabs" role="tablist">
        {TABS.map((k) => (
          <button
            key={k}
            role="tab"
            aria-selected={tab === k}
            className={`chip${tab === k ? ' chip--on' : ''}`}
            onClick={() => setTab(k)}
          >
            {t(`pur.tab.${k}`)}
            {k === 'suggestions' && suggestions.length > 0 ? ` · ${suggestions.length}` : ''}
            {k === 'debts' && debts && debts.due_soon + debts.overdue > 0
              ? ` · ${debts.due_soon + debts.overdue}`
              : ''}
          </button>
        ))}
      </div>
      {error && (
        <div role="alert" className="form-error">
          {error}
        </div>
      )}

      {tab === 'suggestions' && (
        <section className="stack">
          <p className="muted">{t('pur.suggestHint')}</p>
          <Table
            rowKey={(s: Suggestion) => s.product_id}
            rows={suggestions}
            columns={[
              { key: 'n', header: t('pur.col.product'), render: (s) => <b>{s.name}</b> },
              { key: 's', header: t('pur.col.stock'), render: (s) => fmt(s.stock) },
              { key: 'm', header: t('pur.col.min'), render: (s) => fmt(s.min) },
              { key: 'v', header: t('pur.col.sold30'), render: (s) => fmt(s.sold_30d) },
              { key: 'q', header: t('pur.col.toOrder'), render: (s) => <b>+{fmt(s.suggested)}</b> },
              {
                key: 'f',
                header: t('pur.col.supplier'),
                // Fournisseur habituel du produit : les brouillons sont regroupés par fournisseur.
                render: (s) => (
                  <select
                    className="cell-input"
                    style={{ width: 'auto' }}
                    aria-label={t('pur.usualSupplier', { name: s.name })}
                    value={suppliers.find((x) => x.name === s.supplier)?.id ?? ''}
                    onChange={(e) =>
                      void run(
                        api('PUT', `/app/purchases/products/${s.product_id}/supplier`, {
                          supplier_id: e.target.value || null,
                        }),
                      )
                    }
                  >
                    <option value="">{t('pur.noDefault')}</option>
                    {supplierOptions.map((x) => (
                      <option key={x.id} value={x.id}>
                        {x.name}
                      </option>
                    ))}
                  </select>
                ),
              },
            ]}
          />
          {suggestions.length === 0 ? (
            <p className="muted">{t('pur.noSuggestion')}</p>
          ) : (
            <Button
              onClick={async () => {
                try {
                  const r = await api<{ orders: string[]; without_supplier: string[] }>(
                    'POST',
                    '/app/purchases/suggestions/drafts',
                  );
                  toast(t('pur.draftsDone', { n: r.orders.length }));
                  if (r.without_supplier.length)
                    toast(
                      t('pur.draftsWithout', { names: r.without_supplier.join(', ') }),
                      'error',
                    );
                  load();
                  setTab('orders');
                } catch (e) {
                  setError(errText(e));
                }
              }}
            >
              {t('pur.createDrafts')}
            </Button>
          )}
        </section>
      )}

      {tab === 'orders' && (
        <Table
          rowKey={(o: OrderRow) => o.id}
          rows={orders}
          columns={[
            { key: 'n', header: 'N°', render: (o) => <b>{o.number}</b> },
            { key: 'f', header: t('pur.col.supplier'), render: (o) => o.supplier },
            {
              key: 's',
              header: t('pur.col.status'),
              render: (o) => (
                <Badge tone={ORDER_TONE[o.status] ?? 'neutral'}>
                  {t(`pur.status.${o.status}`)}
                </Badge>
              ),
            },
            {
              key: 'r',
              header: t('pur.col.progress'),
              render: (o) => `${fmt(o.received)} / ${fmt(o.ordered)}`,
            },
            { key: 't', header: t('pur.col.total'), render: (o) => money(o.total) },
            {
              key: 'a',
              header: '',
              render: (o) => (
                <span className="row">
                  {o.status === 'draft' && (
                    <Button
                      size="sm"
                      onClick={() =>
                        void run(api('POST', `/app/purchases/orders/${o.id}/send`), t('pur.sent'))
                      }
                    >
                      {t('pur.send')}
                    </Button>
                  )}
                  {(o.status === 'sent' || o.status === 'partial') && (
                    <Button size="sm" onClick={() => void openReceive(o)}>
                      {t('pur.receive')}
                    </Button>
                  )}
                  {(o.status === 'draft' || o.status === 'sent') && (
                    <Button
                      size="sm"
                      variant="secondary"
                      onClick={() => void run(api('POST', `/app/purchases/orders/${o.id}/cancel`))}
                    >
                      {t('common.cancel')}
                    </Button>
                  )}
                </span>
              ),
            },
          ]}
        />
      )}

      {tab === 'receipts' && (
        <Table
          rowKey={(r: Receipt) => r.id}
          rows={receipts}
          columns={[
            { key: 'n', header: 'N°', render: (r) => <b>{r.number}</b> },
            { key: 'b', header: t('pur.col.note'), render: (r) => r.delivery_note ?? '' },
            { key: 'f', header: t('pur.col.supplier'), render: (r) => r.supplier },
            { key: 't', header: t('pur.col.total'), render: (r) => money(r.total) },
            {
              key: 'i',
              header: t('pur.col.invoice'),
              render: (r) =>
                r.invoice ? (
                  <span>
                    {r.invoice}{' '}
                    {r.gap ? (
                      <Badge tone="danger">{t('pur.gap', { gap: money(r.gap) })}</Badge>
                    ) : (
                      <Badge tone="ok">{t('pur.matched')}</Badge>
                    )}
                  </span>
                ) : (
                  <Button
                    size="sm"
                    variant="secondary"
                    onClick={() => {
                      setInvoicing(r);
                      setInv({
                        number: '',
                        date: new Date().toISOString().slice(0, 10),
                        due: '',
                        total: String(r.total),
                      });
                    }}
                  >
                    {t('pur.addInvoice')}
                  </Button>
                ),
            },
          ]}
        />
      )}

      {tab === 'debts' && debts && (
        <section className="stack">
          <section className="kpis" aria-label={t('pur.debtsKpi')}>
            <div className="kpi">
              <span>{t('pur.debtTotal')}</span>
              <b>{money(debts.total)}</b>
            </div>
            <div className="kpi">
              <span>{t('pur.dueSoon')}</span>
              <b>{fmt(debts.due_soon)}</b>
            </div>
            <div className="kpi">
              <span>{t('pur.overdue')}</span>
              <b>{fmt(debts.overdue)}</b>
            </div>
          </section>
          <Table
            rowKey={(d: Debt) => d.id}
            rows={debts.items}
            columns={[
              { key: 'n', header: t('pur.col.invoice'), render: (d) => <b>{d.number}</b> },
              { key: 'f', header: t('pur.col.supplier'), render: (d) => d.supplier },
              {
                key: 'e',
                header: t('pur.col.due'),
                render: (d) => (
                  <span>
                    {d.due_date}{' '}
                    <Badge
                      tone={d.days_left < 0 ? 'danger' : d.days_left <= 3 ? 'wait' : 'neutral'}
                    >
                      {d.days_left < 0
                        ? t('pur.late', { n: -d.days_left })
                        : t('pur.daysLeft', { n: d.days_left })}
                    </Badge>
                  </span>
                ),
              },
              { key: 't', header: t('pur.col.total'), render: (d) => money(d.total) },
              {
                key: 'p',
                header: '',
                render: (d) => (
                  <Button
                    size="sm"
                    onClick={() =>
                      void run(
                        api('POST', `/app/purchases/invoices/${d.id}/pay`, { reference: '' }),
                        t('pur.paid'),
                      )
                    }
                  >
                    {t('pur.markPaid')}
                  </Button>
                ),
              },
            ]}
          />
        </section>
      )}

      {tab === 'returns' && (
        <section className="stack">
          <Button
            variant="secondary"
            disabled={supplierOptions.length === 0}
            onClick={() =>
              setReturning({
                supplier_id: supplierOptions[0]?.id ?? '',
                product: null,
                lots: [],
                lot_id: '',
                qty: '',
                reason: '',
              })
            }
          >
            {t('pur.newReturn')}
          </Button>
          <Table
            rowKey={(r: SupplierReturn) => r.id}
            rows={returns}
            columns={[
              { key: 'n', header: 'N°', render: (r) => <b>{r.number}</b> },
              {
                key: 'p',
                header: t('pur.col.product'),
                render: (r) => `${r.product} · ${r.lot_number} × ${r.qty}`,
              },
              { key: 'f', header: t('pur.col.supplier'), render: (r) => r.supplier },
              { key: 'c', header: t('pur.col.credit'), render: (r) => money(r.credit_amount) },
              {
                key: 's',
                header: '',
                render: (r) =>
                  r.credit_received_at ? (
                    <Badge tone="ok">{t('pur.creditReceived')}</Badge>
                  ) : (
                    <Button
                      size="sm"
                      variant="secondary"
                      onClick={() => void run(api('POST', `/app/purchases/returns/${r.id}/credit`))}
                    >
                      {t('pur.creditExpected')}
                    </Button>
                  ),
              },
            ]}
          />
        </section>
      )}

      {tab === 'suppliers' && (
        <section className="stack">
          <Button
            variant="secondary"
            onClick={() =>
              setSupplierForm({ name: '', phone: '', email: '', payment_days: 30, active: true })
            }
          >
            {t('pur.newSupplier')}
          </Button>
          <Table
            rowKey={(s: Supplier) => s.id}
            rows={suppliers}
            columns={[
              { key: 'n', header: t('pur.col.supplier'), render: (s) => <b>{s.name}</b> },
              {
                key: 'c',
                header: t('pur.col.contact'),
                render: (s) => [s.phone, s.email].filter(Boolean).join(' · '),
              },
              {
                key: 'd',
                header: t('pur.col.paymentDays'),
                render: (s) => t('pur.days', { n: s.payment_days }),
              },
              {
                key: 'a',
                header: '',
                render: (s) => (s.active ? '' : <Badge tone="neutral">{t('pur.inactive')}</Badge>),
              },
              {
                key: 'e',
                header: '',
                render: (s) => (
                  <Button size="sm" variant="secondary" onClick={() => setSupplierForm(s)}>
                    {t('common.edit')}
                  </Button>
                ),
              },
            ]}
          />
        </section>
      )}

      {supplierForm && (
        <Modal
          title={t(supplierForm.id ? 'pur.editSupplier' : 'pur.newSupplier')}
          onClose={() => setSupplierForm(null)}
        >
          <div className="stack">
            <Field
              label={t('pur.supplierName')}
              value={supplierForm.name ?? ''}
              onChange={(e) => setSupplierForm({ ...supplierForm, name: e.target.value })}
            />
            <Field
              label={t('team.phone')}
              value={supplierForm.phone ?? ''}
              onChange={(e) => setSupplierForm({ ...supplierForm, phone: e.target.value })}
            />
            <Field
              label={t('team.email')}
              type="email"
              value={supplierForm.email ?? ''}
              onChange={(e) => setSupplierForm({ ...supplierForm, email: e.target.value })}
            />
            <Field
              label={t('pur.col.paymentDays')}
              type="number"
              min={0}
              max={180}
              value={supplierForm.payment_days ?? 30}
              onChange={(e) =>
                setSupplierForm({ ...supplierForm, payment_days: Number(e.target.value) })
              }
            />
            <div className="actions">
              <Button variant="secondary" onClick={() => setSupplierForm(null)}>
                {t('common.cancel')}
              </Button>
              <Button
                onClick={async () => {
                  const body = {
                    name: supplierForm.name,
                    phone: supplierForm.phone,
                    email: supplierForm.email,
                    payment_days: supplierForm.payment_days,
                    active: supplierForm.active ?? true,
                  };
                  const ok = await run(
                    supplierForm.id
                      ? api('PUT', `/app/purchases/suppliers/${supplierForm.id}`, body)
                      : api('POST', '/app/purchases/suppliers', body),
                  );
                  if (ok) setSupplierForm(null);
                }}
              >
                {t('common.save')}
              </Button>
            </div>
          </div>
        </Modal>
      )}

      {newOrder && (
        <Modal title={t('pur.newOrder')} onClose={() => setNewOrder(null)}>
          <div className="stack">
            <SupplierSelect
              suppliers={supplierOptions}
              value={newOrder.supplier_id}
              onChange={(v) => setNewOrder({ ...newOrder, supplier_id: v })}
            />
            <ProductSearch
              label={t('pur.addProduct')}
              onPick={(p) =>
                setNewOrder(
                  (o) => o && { ...o, lines: [...o.lines, { product: p, qty: '1', cost: '' }] },
                )
              }
            />
            {newOrder.lines.map((l, i) => (
              <div key={i} className="grid3">
                <b>{l.product.name}</b>
                <Field
                  label={t('pur.col.qty')}
                  type="number"
                  min={1}
                  value={l.qty}
                  onChange={(e) =>
                    setNewOrder({
                      ...newOrder,
                      lines: newOrder.lines.map((x, k) =>
                        k === i ? { ...x, qty: e.target.value } : x,
                      ),
                    })
                  }
                />
                <Field
                  label={t('pur.col.unitCost')}
                  type="number"
                  min={0}
                  value={l.cost}
                  onChange={(e) =>
                    setNewOrder({
                      ...newOrder,
                      lines: newOrder.lines.map((x, k) =>
                        k === i ? { ...x, cost: e.target.value } : x,
                      ),
                    })
                  }
                />
              </div>
            ))}
            <div className="actions">
              <Button variant="secondary" onClick={() => setNewOrder(null)}>
                {t('common.cancel')}
              </Button>
              <Button
                disabled={newOrder.lines.length === 0}
                onClick={async () => {
                  const ok = await run(
                    api('POST', '/app/purchases/orders', {
                      supplier_id: newOrder.supplier_id,
                      lines: newOrder.lines.map((l) => ({
                        product_id: l.product.id,
                        qty: Number(l.qty),
                        unit_cost: Number(l.cost || 0),
                      })),
                    }),
                    t('pur.orderCreated'),
                  );
                  if (ok) {
                    setNewOrder(null);
                    setTab('orders');
                  }
                }}
              >
                {t('pur.createOrder')}
              </Button>
            </div>
          </div>
        </Modal>
      )}

      {receiving && (
        <Modal
          title={
            receiving.order
              ? t('pur.receiveOrder', { number: receiving.order.number })
              : t('pur.receiveFree')
          }
          onClose={() => setReceiving(null)}
        >
          <div className="stack">
            {!receiving.order && (
              <>
                <SupplierSelect
                  suppliers={supplierOptions}
                  value={receiving.supplier_id}
                  onChange={(v) => setReceiving({ ...receiving, supplier_id: v })}
                />
                <ProductSearch
                  label={t('pur.addProduct')}
                  onPick={(p) =>
                    setReceiving(
                      (r) =>
                        r && {
                          ...r,
                          lines: [
                            ...r.lines,
                            {
                              product: p,
                              name: p.name,
                              qty: '1',
                              lot_number: '',
                              expiry: '',
                              unit_cost: '',
                            },
                          ],
                        },
                    )
                  }
                />
              </>
            )}
            <Field
              label={t('pur.col.note')}
              value={receiving.note}
              onChange={(e) => setReceiving({ ...receiving, note: e.target.value })}
            />
            {receiving.lines.map((l, i) => {
              const set = (p: Partial<ReceiveLine>) =>
                setReceiving({
                  ...receiving,
                  lines: receiving.lines.map((x, k) => (k === i ? { ...x, ...p } : x)),
                });
              return (
                <fieldset key={i} className="panel receive-line">
                  <legend>
                    <b>{l.name}</b>
                  </legend>
                  <Field
                    label={t('pur.col.qty')}
                    type="number"
                    min={1}
                    value={l.qty}
                    onChange={(e) => set({ qty: e.target.value })}
                  />
                  <Field
                    label={t('st.lot')}
                    value={l.lot_number}
                    onChange={(e) => set({ lot_number: e.target.value })}
                    required
                  />
                  <Field
                    label={t('st.expiry')}
                    type="date"
                    value={l.expiry}
                    onChange={(e) => set({ expiry: e.target.value })}
                    required
                  />
                  <Field
                    label={t('pur.col.unitCost')}
                    type="number"
                    min={0}
                    value={l.unit_cost}
                    onChange={(e) => set({ unit_cost: e.target.value })}
                  />
                </fieldset>
              );
            })}
            {error && (
              <div role="alert" className="form-error">
                {error}
              </div>
            )}
            <div className="actions">
              <Button variant="secondary" onClick={() => setReceiving(null)}>
                {t('common.cancel')}
              </Button>
              <Button disabled={receiving.lines.length === 0} onClick={() => void submitReceive()}>
                {t('pur.validateReceipt')}
              </Button>
            </div>
          </div>
        </Modal>
      )}

      {invoicing && (
        <Modal
          title={t('pur.invoiceFor', { number: invoicing.number })}
          onClose={() => setInvoicing(null)}
        >
          <div className="stack">
            <p className="muted">{t('pur.receivedTotal', { total: money(invoicing.total) })}</p>
            <Field
              label={t('pur.invoiceNumber')}
              value={inv.number}
              onChange={(e) => setInv({ ...inv, number: e.target.value })}
            />
            <Field
              label={t('pur.invoiceDate')}
              type="date"
              value={inv.date}
              onChange={(e) => setInv({ ...inv, date: e.target.value })}
            />
            <Field
              label={t('pur.dueDate')}
              type="date"
              value={inv.due}
              onChange={(e) => setInv({ ...inv, due: e.target.value })}
            />
            <Field
              label={t('pur.invoiceTotal')}
              type="number"
              min={0}
              value={inv.total}
              onChange={(e) => setInv({ ...inv, total: e.target.value })}
            />
            {Number(inv.total) !== invoicing.total && inv.total !== '' && (
              <p className="form-error">
                {t('pur.gapWarning', { gap: money(Number(inv.total) - invoicing.total) })}
              </p>
            )}
            <div className="actions">
              <Button variant="secondary" onClick={() => setInvoicing(null)}>
                {t('common.cancel')}
              </Button>
              <Button
                onClick={async () => {
                  const ok = await run(
                    api('POST', '/app/purchases/invoices', {
                      receipt_id: invoicing.id,
                      number: inv.number,
                      invoice_date: inv.date,
                      due_date: inv.due || undefined,
                      total: Number(inv.total),
                    }),
                    t('pur.invoiceSaved'),
                  );
                  if (ok) setInvoicing(null);
                }}
              >
                {t('common.save')}
              </Button>
            </div>
          </div>
        </Modal>
      )}

      {returning && (
        <Modal title={t('pur.newReturn')} onClose={() => setReturning(null)}>
          <div className="stack">
            <SupplierSelect
              suppliers={supplierOptions}
              value={returning.supplier_id}
              onChange={(v) => setReturning({ ...returning, supplier_id: v })}
            />
            <ProductSearch
              label={t('pur.addProduct')}
              onPick={async (p) => {
                const r = await api<{
                  items: {
                    id: string;
                    lot_number: string;
                    available_qty: number;
                    status: string;
                  }[];
                }>('GET', `/app/stock/products/${p.id}/lots`);
                const lots = r.items.filter((l) => l.available_qty > 0);
                setReturning((x) => x && { ...x, product: p, lots, lot_id: lots[0]?.id ?? '' });
              }}
            />
            {returning.product && (
              <label className="sa-field">
                <span className="sa-field__label">{t('st.lot')}</span>
                <select
                  className="sa-field__input"
                  value={returning.lot_id}
                  onChange={(e) => setReturning({ ...returning, lot_id: e.target.value })}
                >
                  {returning.lots.map((l) => (
                    <option key={l.id} value={l.id}>
                      {l.lot_number} · {fmt(l.available_qty)}
                    </option>
                  ))}
                </select>
              </label>
            )}
            <Field
              label={t('pur.col.qty')}
              type="number"
              min={1}
              value={returning.qty}
              onChange={(e) => setReturning({ ...returning, qty: e.target.value })}
            />
            <Field
              label={t('st.reason')}
              value={returning.reason}
              onChange={(e) => setReturning({ ...returning, reason: e.target.value })}
            />
            <div className="actions">
              <Button variant="secondary" onClick={() => setReturning(null)}>
                {t('common.cancel')}
              </Button>
              <Button
                disabled={!returning.lot_id}
                onClick={async () => {
                  const ok = await run(
                    api('POST', '/app/purchases/returns', {
                      supplier_id: returning.supplier_id,
                      lot_id: returning.lot_id,
                      qty: Number(returning.qty),
                      reason: returning.reason,
                    }),
                    t('pur.returnDone'),
                  );
                  if (ok) setReturning(null);
                }}
              >
                {t('pur.validateReturn')}
              </Button>
            </div>
          </div>
        </Modal>
      )}
    </div>
  );
}

function SupplierSelect({
  suppliers,
  value,
  onChange,
}: {
  suppliers: Supplier[];
  value: string;
  onChange: (v: string) => void;
}) {
  const { t } = useT();
  return (
    <label className="sa-field">
      <span className="sa-field__label">{t('pur.col.supplier')}</span>
      <select className="sa-field__input" value={value} onChange={(e) => onChange(e.target.value)}>
        {suppliers.map((s) => (
          <option key={s.id} value={s.id}>
            {s.name}
          </option>
        ))}
      </select>
    </label>
  );
}
