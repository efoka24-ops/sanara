import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useT } from '@sanara/i18n';
import { Badge, Button, Field, Modal, Table, useToast } from '@sanara/ui';
import { saleLine, settle, type PayMethod } from '@sanara/shared';
import { api, ApiError } from '../api/client';
import { useSession } from '../app/session';
import { useDesktop } from '../app/desktop';
import { DocModal, ProductSearch, fmt, money, useErrorText, type ProductLite } from '../lib/common';

interface CashSession {
  id: string;
  station: string;
  opening_float: number;
  stale: boolean;
}
interface CartLine {
  product: ProductLite;
  qty: number;
  discountBp: number;
  stock: number | null;
  /** US17 : ligne de l'ordonnance délivrée (reste à délivrer suivi). */
  rxLine?: string;
}
interface Prescription {
  id: string;
  number: string;
  prescriber: string;
  patient_name: string;
  lines: {
    id: string;
    product_id: string | null;
    product_name: string | null;
    label: string;
    remaining: number;
    sale_price: number | null;
    vat_bp: number;
    regulatory_status: string | null;
  }[];
}
interface AllergyMatch {
  product: string;
  allergy: string;
}
interface Account {
  id: string;
  name: string;
  credit_limit: number;
  balance: number;
  active: boolean;
}
interface Held {
  id: string;
  label: string;
  cart: {
    lines: { product: ProductLite; qty: number; discountBp: number }[];
    customer?: string;
    account?: Account;
  };
}
interface Approver {
  id: string;
  email: string;
  role: string;
}
interface PayRow {
  method: PayMethod;
  amount: string;
  reference: string;
}
interface Sale {
  id: string;
  number: string;
  total: number;
  change: number;
}
interface Pickup {
  request_id: string;
  number: string;
  first_name: string;
  lines: {
    product_id: string;
    name: string;
    quantity: number;
    unit_price: number;
    regulatory_status: string;
    vat_bp: number;
  }[];
}
const METHODS: PayMethod[] = ['cash', 'momo_mtn', 'momo_orange', 'card', 'credit', 'insurer'];
const DENOMS = [10000, 5000, 2000, 1000, 500, 100, 50, 25, 10, 5];

export function PosPage() {
  const { t } = useT();
  const toast = useToast();
  const errText = useErrorText();
  const nav = useNavigate();
  const { can } = useSession();
  const search = useRef<HTMLInputElement>(null);
  const { desktop, status: post } = useDesktop();
  const offline = post !== null && !post.online;
  const [session, setSession] = useState<CashSession | null | undefined>(undefined);
  const [openForm, setOpenForm] = useState({ station: '', float: '0' });
  // Le poste enregistré propose son nom ; la saisie l'emporte.
  const station = openForm.station || post?.station || (desktop ? '' : 'CAISSE1');
  const [cart, setCart] = useState<CartLine[]>([]);
  const [sel, setSel] = useState(0);
  const [customer, setCustomer] = useState('');
  const [account, setAccount] = useState<Account | null>(null);
  const [accounts, setAccounts] = useState<Account[]>([]);
  const [held, setHeld] = useState<Held[]>([]);
  const [paying, setPaying] = useState(false);
  const [rows, setRows] = useState<PayRow[]>([]);
  const [rx, setRx] = useState({ ref: '', prescriber: '', patient: '', pharmacist: '', pin: '' });
  const [appr, setAppr] = useState({ needed: false, user: '', pin: '' });
  const [pharmacists, setPharmacists] = useState<Approver[]>([]);
  const [managers, setManagers] = useState<Approver[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<Sale | null>(null);
  const [alts, setAlts] = useState<
    { product_id: string; name: string; sale_price: number; available: number }[] | null
  >(null);
  const [closing, setClosing] = useState<{
    expected: number;
    counts: Record<number, string>;
    reason: string;
  } | null>(null);
  const [doc, setDoc] = useState<{ title: string; path: string } | null>(null);
  const [discountFor, setDiscountFor] = useState<number | null>(null);
  const [discountPct, setDiscountPct] = useState('');
  const [askCustomer, setAskCustomer] = useState(false);
  // Retrait d'une commande patient : panier figé aux produits, quantités et prix du devis.
  const [pickup, setPickup] = useState<Pickup | null>(null);
  const [askPickup, setAskPickup] = useState<string | null>(null);
  const [pickupError, setPickupError] = useState<string | null>(null);
  // US17 : ordonnance enregistrée à délivrer (lien « Délivrer à la caisse » du dossier patient).
  const [rxDoc, setRxDoc] = useState<{ id: string; number: string; patient: string } | null>(null);
  const [allergy, setAllergy] = useState<AllergyMatch[] | null>(null);
  useEffect(() => {
    const id = new URLSearchParams(window.location.search).get('ordonnance');
    if (!id) return;
    api<Prescription>('GET', `/app/prescriptions/${encodeURIComponent(id)}`)
      .then((p) => {
        setRxDoc({ id: p.id, number: p.number, patient: p.patient_name });
        setCart(
          p.lines
            .filter((l) => l.product_id && l.remaining > 0 && l.sale_price !== null)
            .map((l) => ({
              product: {
                id: l.product_id!,
                name: l.product_name ?? l.label,
                dci: null,
                strength: null,
                form: null,
                sale_price: l.sale_price!,
                vat_bp: l.vat_bp,
                regulatory_status: l.regulatory_status ?? 'free',
              },
              qty: l.remaining,
              discountBp: 0,
              stock: null,
              rxLine: l.id,
            })),
        );
        setCustomer(p.patient_name);
        setRx({
          ref: p.number,
          prescriber: p.prescriber,
          patient: p.patient_name,
          pharmacist: '',
          pin: '',
        });
      })
      .catch((e) => setError(errText(e)));
    // Une seule fois, à l'ouverture de la caisse depuis le dossier patient.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Comptes proposés pendant la saisie du client (F8).
  useEffect(() => {
    if (!askCustomer || !can('customers.read')) return;
    let live = true;
    const query = new URLSearchParams({ q: account ? '' : customer, picker: '1' });
    api<{ items: Account[] }>('GET', `/app/customers?${query}`)
      .then((r) => live && setAccounts(r.items.slice(0, 8)))
      .catch(() => live && setAccounts([]));
    return () => {
      live = false;
    };
  }, [askCustomer, customer]);

  const loadSession = useCallback(async () => {
    const r = await api<{ session: CashSession | null }>('GET', '/app/cash/current');
    setSession(r.session);
  }, []);
  const loadHeld = useCallback(() => {
    api<{ items: Held[] }>('GET', '/app/pos/held').then((r) => setHeld(r.items));
  }, []);
  useEffect(() => {
    loadSession();
    loadHeld();
  }, [loadSession, loadHeld]);

  const lines = useMemo(
    () =>
      cart.map((l) => ({
        l,
        m: saleLine(l.qty, l.product.sale_price, l.discountBp, l.product.vat_bp),
      })),
    [cart],
  );
  const total = lines.reduce((s, x) => s + x.m.total, 0);
  const regulated = cart.some((l) => l.product.regulatory_status !== 'free');
  const needsPharmacist = regulated && !can('narcotics.dispense');

  async function findPickup(code: string) {
    setPickupError(null);
    try {
      const found = await api<Pickup>('GET', `/app/pickups/${encodeURIComponent(code.trim())}`);
      setPickup(found);
      setCart(
        found.lines.map((l) => ({
          product: {
            id: l.product_id,
            name: l.name,
            dci: null,
            strength: null,
            form: null,
            sale_price: l.unit_price,
            vat_bp: l.vat_bp,
            regulatory_status: l.regulatory_status,
          },
          qty: l.quantity,
          discountBp: 0,
          stock: null,
        })),
      );
      setCustomer(found.first_name);
      setAccount(null);
      setRx({
        ref: found.number,
        prescriber: '',
        patient: found.first_name,
        pharmacist: '',
        pin: '',
      });
      setAskPickup(null);
      setDone(null);
    } catch (e) {
      setPickupError(
        e instanceof ApiError && e.code === 'not_found' ? t('pickup.unknown') : errText(e),
      );
    }
  }
  function dropPickup() {
    setPickup(null);
    setCart([]);
    setCustomer('');
    setRx({ ref: '', prescriber: '', patient: '', pharmacist: '', pin: '' });
  }

  async function add(p: ProductLite) {
    if (pickup) return;
    setDone(null);
    const idx = cart.findIndex((l) => l.product.id === p.id);
    if (idx >= 0) {
      setCart(cart.map((l, i) => (i === idx ? { ...l, qty: l.qty + 1 } : l)));
      setSel(idx);
    } else {
      setCart([...cart, { product: p, qty: 1, discountBp: 0, stock: null }]);
      setSel(cart.length);
      api<{ on_hand: number }>('GET', `/app/stock/products/${p.id}/on-hand?picker=1`)
        .then((r) =>
          setCart((c) => c.map((l) => (l.product.id === p.id ? { ...l, stock: r.on_hand } : l))),
        )
        .catch(() => undefined);
    }
  }
  const setQty = (i: number, qty: number) =>
    setCart(cart.map((l, k) => (k === i ? { ...l, qty: Math.max(1, qty) } : l)));
  const remove = (i: number) => {
    setCart(cart.filter((_, k) => k !== i));
    setSel(0);
  };

  async function hold() {
    if (cart.length === 0) return;
    await api('POST', '/app/pos/held', {
      label: customer || cart[0]!.product.name,
      cart: {
        lines: cart.map((l) => ({ product: l.product, qty: l.qty, discountBp: l.discountBp })),
        customer,
        account: account ?? undefined,
      },
    });
    setCart([]);
    setCustomer('');
    setAccount(null);
    loadHeld();
    search.current?.focus();
  }
  async function resume(h: Held) {
    setCart(h.cart.lines.map((l) => ({ ...l, stock: null })));
    setCustomer(h.cart.customer ?? '');
    setAccount(h.cart.account ?? null);
    await api('DELETE', `/app/pos/held/${h.id}`);
    loadHeld();
  }

  async function startPay() {
    if (cart.length === 0) return;
    setError(null);
    setAppr({ needed: false, user: '', pin: '' });
    setRows([{ method: 'cash', amount: String(total), reference: '' }]);
    setPaying(true);
    if (needsPharmacist) {
      api<{ items: Approver[] }>('GET', '/app/approvers?permission=narcotics.dispense').then((r) =>
        setPharmacists(r.items),
      );
    }
  }
  async function loadManagers() {
    const r = await api<{ items: Approver[] }>(
      'GET',
      '/app/approvers?permission=sales.discount_override',
    );
    setManagers(r.items);
  }

  const payments = rows.map((r) => ({ method: r.method, amount: Number(r.amount || 0) }));
  const result = settle(total, payments);
  const paid = payments.reduce((s, p) => s + p.amount, 0);
  const remaining = Math.max(0, total - paid);

  async function confirm(allergyAck = false) {
    setError(null);
    const body: Record<string, unknown> = {
      lines: cart.map((l) => ({
        product_id: l.product.id,
        qty: l.qty,
        discount_bp: l.discountBp,
        prescription_line_id: l.rxLine,
      })),
      prescription_id: rxDoc?.id,
      allergy_ack: allergyAck || undefined,
      payments: rows.map((r) => ({
        method: r.method,
        amount: Number(r.amount),
        reference: r.reference || undefined,
      })),
      customer_name: customer || undefined,
      customer_id: account?.id,
      request_id: pickup?.request_id,
    };
    if (regulated) {
      body.prescription = { ref: rx.ref, prescriber: rx.prescriber, patient_name: rx.patient };
      if (needsPharmacist) body.pharmacist = { user_id: rx.pharmacist, pin: rx.pin };
    }
    if (appr.needed) body.approver = { user_id: appr.user, pin: appr.pin };
    try {
      const sale = await api<Sale>('POST', '/app/sales', body);
      setDone(sale);
      setPaying(false);
      setPickup(null);
      setRxDoc(null);
      setAllergy(null);
      setCart([]);
      setCustomer('');
      setAccount(null);
      setRx({ ref: '', prescriber: '', patient: '', pharmacist: '', pin: '' });
      setDoc({ title: sale.number, path: `/app/sales/${sale.id}/receipt` });
    } catch (e) {
      if (e instanceof ApiError && e.code === 'allergy_alert') {
        // L'alerte passe devant le règlement ; les montants saisis restent pour la suite.
        setPaying(false);
        setAllergy((e.details.matches ?? []) as AllergyMatch[]);
        return;
      }
      if (e instanceof ApiError && e.code === 'discount_needs_approval') {
        setAppr({ needed: true, user: '', pin: '' });
        loadManagers();
      }
      if (e instanceof ApiError && e.code === 'insufficient_stock') {
        const pid = String(e.details.product_id ?? '');
        if (pid) {
          const r = await api<{ items: NonNullable<typeof alts> }>(
            'GET',
            `/app/sales/alternatives/${pid}`,
          );
          setAlts(r.items);
        }
      }
      if (e instanceof ApiError && e.code === 'cash_session_stale') loadSession();
      setError(errText(e));
    }
  }

  async function startClose() {
    if (!session) return;
    const r = await api<{ totals: { expected_cash: number } }>(
      'GET',
      `/app/cash/sessions/${session.id}/preview`,
    );
    setClosing({ expected: r.totals.expected_cash, counts: {}, reason: '' });
    setError(null);
  }
  const counted = closing ? DENOMS.reduce((s, d) => s + d * Number(closing.counts[d] || 0), 0) : 0;
  async function doClose() {
    if (!closing || !session) return;
    try {
      await api('POST', `/app/cash/sessions/${session.id}/close`, {
        counts: DENOMS.filter((d) => Number(closing.counts[d] || 0) > 0).map((d) => ({
          denomination: d,
          qty: Number(closing.counts[d]),
        })),
        reason: closing.reason || undefined,
      });
      setDoc({ title: t('cash.zReport'), path: `/app/cash/sessions/${session.id}/z` });
      setClosing(null);
      setSession(null);
    } catch (e) {
      setError(errText(e));
    }
  }

  async function openCash() {
    try {
      await api('POST', '/app/cash/open', {
        station,
        opening_float: Number(openForm.float || 0),
      });
      await loadSession();
    } catch (e) {
      toast(errText(e), 'error');
    }
  }

  useEffect(() => {
    const h = (e: KeyboardEvent) => {
      if (!session || session.stale) return;
      const map: Record<string, () => void> = {
        F1: () => search.current?.focus(),
        F2: () => void hold(),
        F4: () => cart.length > 0 && (setDiscountFor(sel), setDiscountPct('')),
        F6: () => nav('/app/ventes'),
        F8: () => setAskCustomer(true),
        F9: () => void startPay(),
        F10: () => void startClose(),
      };
      const fn = map[e.key];
      if (fn) {
        e.preventDefault();
        fn();
      }
    };
    window.addEventListener('keydown', h);
    return () => window.removeEventListener('keydown', h);
  });

  if (session === undefined) return <div />;

  if (session === null || session.stale) {
    return (
      <div>
        <h1>{t('pos.title')}</h1>
        {session?.stale ? (
          <div className="panel">
            <p role="alert" className="form-error">
              {t('pos.stale')}
            </p>
            <Button onClick={startClose}>{t('pos.close')}</Button>
          </div>
        ) : (
          <div className="panel stack" style={{ maxWidth: 420 }}>
            <p className="muted">{t('pos.mustOpen')}</p>
            <Field
              label={t('pos.station')}
              value={station}
              onChange={(e) => setOpenForm({ ...openForm, station: e.target.value })}
            />
            <Field
              label={t('pos.float')}
              type="number"
              min={0}
              value={openForm.float}
              onChange={(e) => setOpenForm({ ...openForm, float: e.target.value })}
            />
            <Button onClick={openCash}>{t('pos.open')}</Button>
          </div>
        )}
        {closing && renderClose()}
        {doc && <DocModal title={doc.title} path={doc.path} onClose={() => setDoc(null)} />}
      </div>
    );
  }

  function renderClose() {
    if (!closing) return null;
    const gap = counted - closing.expected;
    return (
      <Modal title={t('cash.closeTitle')} onClose={() => setClosing(null)}>
        <div className="stack">
          <div className="grid2">
            {DENOMS.map((d) => (
              <Field
                key={d}
                label={`${t('cash.denomination')} ${fmt(d)}`}
                type="number"
                min={0}
                value={closing.counts[d] ?? ''}
                onChange={(e) =>
                  setClosing({ ...closing, counts: { ...closing.counts, [d]: e.target.value } })
                }
              />
            ))}
          </div>
          <p>
            {t('cash.expected')} : <b>{money(closing.expected)}</b> · {t('cash.counted')} :{' '}
            <b>{money(counted)}</b> · {t('cash.gap')} :{' '}
            <Badge tone={gap === 0 ? 'ok' : 'danger'}>{money(gap)}</Badge>
          </p>
          {gap !== 0 && (
            <Field
              label={t('cash.gapReason')}
              value={closing.reason}
              onChange={(e) => setClosing({ ...closing, reason: e.target.value })}
            />
          )}
          {error && (
            <div role="alert" className="form-error">
              {error}
            </div>
          )}
        </div>
        <div className="actions">
          <Button variant="secondary" onClick={() => setClosing(null)}>
            {t('common.cancel')}
          </Button>
          <Button onClick={doClose}>{t('cash.confirmClose')}</Button>
        </div>
      </Modal>
    );
  }

  return (
    <div className="pos">
      <div className="pos__main">
        <div className="row">
          <h1>{t('pos.title')}</h1>
          <span className="muted">{session.station}</span>
        </div>
        {rxDoc && (
          <p className="notice">{t('rx.banner', { number: rxDoc.number, name: rxDoc.patient })}</p>
        )}
        {pickup ? (
          <p className="notice row">
            <span>{t('pickup.banner', { number: pickup.number, name: pickup.first_name })}</span>
            <button type="button" className="link-strong" onClick={dropPickup}>
              {t('pickup.drop')}
            </button>
          </p>
        ) : (
          <ProductSearch label={t('pos.search')} onPick={add} autoFocus inputRef={search} />
        )}
        <Table
          rowKey={(x) => x.l.product.id}
          rows={lines}
          columns={[
            {
              key: 'n',
              header: t('st.col.product'),
              render: (x) => (
                <button
                  className={`link-strong${lines[sel]?.l === x.l ? ' is-sel' : ''}`}
                  onClick={() => setSel(lines.indexOf(x))}
                >
                  {x.l.product.name}
                </button>
              ),
            },
            {
              key: 'f',
              header: '',
              render: (x) => (
                <span className="row">
                  {x.l.product.regulatory_status !== 'free' && (
                    <Badge tone="danger">{t('pos.regulated')}</Badge>
                  )}
                  {x.l.stock !== null &&
                    (x.l.stock <= 0 ? (
                      <Badge tone="danger">{t('pos.noStock')}</Badge>
                    ) : (
                      <span className="muted">{t('pos.stock', { n: x.l.stock })}</span>
                    ))}
                </span>
              ),
            },
            {
              key: 'q',
              header: t('pos.qty'),
              render: (x) => (
                <input
                  className="qty"
                  type="number"
                  min={1}
                  disabled={pickup !== null}
                  aria-label={`${t('pos.qty')} ${x.l.product.name}`}
                  value={x.l.qty}
                  onChange={(e) => setQty(lines.indexOf(x), Number(e.target.value))}
                />
              ),
            },
            { key: 'p', header: t('pos.price'), render: (x) => money(x.l.product.sale_price) },
            {
              key: 'd',
              header: '%',
              render: (x) => (x.l.discountBp > 0 ? `−${x.l.discountBp / 100} %` : ''),
            },
            { key: 't', header: t('pos.total'), render: (x) => money(x.m.total) },
            {
              key: 'x',
              header: '',
              render: (x) => (
                <button
                  className="link"
                  disabled={pickup !== null}
                  onClick={() => remove(lines.indexOf(x))}
                >
                  {t('pos.remove')}
                </button>
              ),
            },
          ]}
        />
        {cart.length === 0 && <p className="muted">{t('pos.empty')}</p>}
      </div>

      <aside className="pos__side panel">
        <div className="pos__total">
          <span className="muted">{t('pos.total')}</span>
          <b>{money(total)}</b>
        </div>
        {customer && (
          <p className="muted">
            {customer}
            {account &&
              ` · ${t('pay.available', { amount: money(Math.max(0, account.credit_limit - account.balance)) })}`}
          </p>
        )}
        <div className="stack">
          <Button onClick={startPay} disabled={cart.length === 0}>
            {t('pos.pay')}
          </Button>
          <Button
            variant="secondary"
            disabled={pickup !== null}
            onClick={() => {
              setPickupError(null);
              setAskPickup('');
            }}
          >
            {t('pickup.open')}
          </Button>
          <Button
            variant="secondary"
            onClick={hold}
            disabled={cart.length === 0 || pickup !== null}
          >
            {t('pos.hold')}
          </Button>
          <Button
            variant="secondary"
            onClick={() => {
              setDiscountFor(sel);
              setDiscountPct('');
            }}
            disabled={cart.length === 0 || !can('sales.discount') || pickup !== null}
          >
            {t('pos.discount')}
          </Button>
          <Button variant="secondary" onClick={() => setAskCustomer(true)}>
            {t('pos.customer')}
          </Button>
          <Button variant="secondary" onClick={() => nav('/app/ventes')}>
            {t('pos.returns')}
          </Button>
          <Button variant="warning" onClick={startClose}>
            {t('pos.close')}
          </Button>
        </div>
        {held.length > 0 && (
          <>
            <h3>{t('pos.held')}</h3>
            <ul className="sessions">
              {held.map((h) => (
                <li key={h.id}>
                  <span>{h.label}</span>
                  <button className="link-strong" onClick={() => resume(h)}>
                    {t('pos.resume')}
                  </button>
                </li>
              ))}
            </ul>
          </>
        )}
        {done && (
          <p role="status" className="notice">
            {t('pay.done')} {done.number}
            {done.change > 0 ? ` · ${t('pay.change')} ${money(done.change)}` : ''}
          </p>
        )}
      </aside>

      {allergy && (
        <Modal title={t('rx.allergyTitle')} onClose={() => setAllergy(null)}>
          <div className="stack">
            <div role="alert" className="notice notice--danger">
              {t('rx.allergyLead')}
              <ul>
                {allergy.map((a) => (
                  <li key={a.product}>
                    <b>{a.product}</b> · {t('rx.allergyOn', { allergy: a.allergy })}
                  </li>
                ))}
              </ul>
            </div>
            <div className="actions">
              <Button variant="secondary" onClick={() => setAllergy(null)}>
                {t('rx.allergyBack')}
              </Button>
              <Button variant="danger" onClick={() => void confirm(true)}>
                {t('rx.allergyAck')}
              </Button>
            </div>
          </div>
        </Modal>
      )}

      {askPickup !== null && (
        <Modal title={t('pickup.open')} onClose={() => setAskPickup(null)}>
          <form
            className="stack"
            onSubmit={(e) => {
              e.preventDefault();
              void findPickup(askPickup);
            }}
          >
            <Field
              label={t('pickup.code')}
              autoFocus
              autoComplete="off"
              value={askPickup}
              onChange={(e) => setAskPickup(e.target.value.toUpperCase())}
            />
            {/* K1 : pavé tactile ; un lecteur de QR code saisit le code dans le champ ci-dessus. */}
            <div className="keypad" role="group" aria-label={t('pickup.keypad')}>
              {['1', '2', '3', '4', '5', '6', '7', '8', '9', '⌫', '0', 'OK'].map((k) => (
                <button
                  key={k}
                  type={k === 'OK' ? 'submit' : 'button'}
                  className={`keypad__key${k === 'OK' ? ' keypad__key--ok' : ''}`}
                  aria-label={k === '⌫' ? t('pickup.erase') : undefined}
                  disabled={k === 'OK' && askPickup.trim() === ''}
                  onClick={
                    k === 'OK'
                      ? undefined
                      : () => setAskPickup(k === '⌫' ? askPickup.slice(0, -1) : askPickup + k)
                  }
                >
                  {k}
                </button>
              ))}
            </div>
            <p className="muted">{t('pickup.scanHint')}</p>
            {pickupError && (
              <div role="alert" className="form-error">
                {pickupError}
              </div>
            )}
            <div className="actions">
              <Button variant="secondary" onClick={() => setAskPickup(null)}>
                {t('common.cancel')}
              </Button>
              <Button type="submit" disabled={askPickup.trim() === ''}>
                {t('pickup.find')}
              </Button>
            </div>
          </form>
        </Modal>
      )}

      {paying && (
        <Modal title={t('pay.title')} onClose={() => setPaying(false)}>
          <div className="stack">
            <p className="pos__total">
              <span>{t('pos.total')}</span> <b>{money(total)}</b>
            </p>
            {regulated && (
              <fieldset className="panel stack">
                <legend>{t('rx.title')}</legend>
                <Field
                  label={t('rx.ref')}
                  value={rx.ref}
                  onChange={(e) => setRx({ ...rx, ref: e.target.value })}
                />
                <div className="grid2">
                  <Field
                    label={t('rx.prescriber')}
                    value={rx.prescriber}
                    onChange={(e) => setRx({ ...rx, prescriber: e.target.value })}
                  />
                  <Field
                    label={t('rx.patient')}
                    value={rx.patient}
                    onChange={(e) => setRx({ ...rx, patient: e.target.value })}
                  />
                </div>
                {needsPharmacist && (
                  <div className="grid2">
                    <label className="sa-field">
                      <span className="sa-field__label">{t('rx.pharmacist')}</span>
                      <select
                        className="sa-field__input"
                        value={rx.pharmacist}
                        onChange={(e) => setRx({ ...rx, pharmacist: e.target.value })}
                      >
                        <option value="" />
                        {pharmacists.map((p) => (
                          <option key={p.id} value={p.id}>
                            {p.email}
                          </option>
                        ))}
                      </select>
                    </label>
                    <Field
                      label={t('appr.pin')}
                      type="password"
                      inputMode="numeric"
                      maxLength={4}
                      value={rx.pin}
                      onChange={(e) => setRx({ ...rx, pin: e.target.value })}
                    />
                  </div>
                )}
              </fieldset>
            )}
            {rows.map((r, i) => (
              <div key={i} className="grid2">
                <label className="sa-field">
                  <span className="sa-field__label">{t('pay.title')}</span>
                  <select
                    className="sa-field__input"
                    value={r.method}
                    onChange={(e) =>
                      setRows(
                        rows.map((x, k) =>
                          k === i ? { ...x, method: e.target.value as PayMethod } : x,
                        ),
                      )
                    }
                  >
                    {METHODS.map((m) => (
                      <option key={m} value={m} disabled={offline && m.startsWith('momo')}>
                        {t(`pay.method.${m}`)}
                        {offline && m.startsWith('momo') ? ` (${t('desk.onlineOnly')})` : ''}
                      </option>
                    ))}
                  </select>
                </label>
                <Field
                  label={t('pay.amount')}
                  type="number"
                  min={0}
                  value={r.amount}
                  onChange={(e) =>
                    setRows(rows.map((x, k) => (k === i ? { ...x, amount: e.target.value } : x)))
                  }
                />
                {(r.method === 'momo_mtn' ||
                  r.method === 'momo_orange' ||
                  r.method === 'card' ||
                  r.method === 'insurer') && (
                  <Field
                    label={t(r.method === 'insurer' ? 'pay.insurerRef' : 'pay.reference')}
                    placeholder={r.method === 'insurer' ? t('pay.insurerExample') : undefined}
                    value={r.reference}
                    onChange={(e) =>
                      setRows(
                        rows.map((x, k) => (k === i ? { ...x, reference: e.target.value } : x)),
                      )
                    }
                  />
                )}
                {r.method === 'credit' && (
                  <p className="muted">
                    {account
                      ? `${account.name} · ${t('pay.available', { amount: money(Math.max(0, account.credit_limit - account.balance)) })}`
                      : `${t('pay.chooseAccount')} (F8)`}
                  </p>
                )}
              </div>
            ))}
            <div className="row">
              <button
                className="link-strong"
                onClick={() =>
                  setRows([
                    ...rows,
                    {
                      method: offline ? 'card' : 'momo_mtn',
                      amount: String(remaining),
                      reference: '',
                    },
                  ])
                }
              >
                {t('pay.addMethod')}
              </button>
              <span>
                {remaining > 0 ? (
                  <>
                    {t('pay.remaining')} : <b>{money(remaining)}</b>
                  </>
                ) : result ? (
                  <>
                    {t('pay.change')} : <b>{money(result.change)}</b>
                  </>
                ) : null}
              </span>
            </div>
            {offline && <p className="notice">{t('desk.momoOffline')}</p>}
            {appr.needed && (
              <fieldset className="panel stack">
                <legend>{t('appr.who')}</legend>
                <p className="muted">{t('appr.discount')}</p>
                <div className="grid2">
                  <label className="sa-field">
                    <span className="sa-field__label">{t('appr.who')}</span>
                    <select
                      className="sa-field__input"
                      value={appr.user}
                      onChange={(e) => setAppr({ ...appr, user: e.target.value })}
                    >
                      <option value="" />
                      {managers.map((p) => (
                        <option key={p.id} value={p.id}>
                          {p.email}
                        </option>
                      ))}
                    </select>
                  </label>
                  <Field
                    label={t('appr.pin')}
                    type="password"
                    inputMode="numeric"
                    maxLength={4}
                    value={appr.pin}
                    onChange={(e) => setAppr({ ...appr, pin: e.target.value })}
                  />
                </div>
              </fieldset>
            )}
            {error && (
              <div role="alert" className="form-error">
                {error}
              </div>
            )}
          </div>
          <div className="actions">
            <Button variant="secondary" onClick={() => setPaying(false)}>
              {t('common.cancel')}
            </Button>
            <Button onClick={() => void confirm()} disabled={!result}>
              {t('pay.confirm')}
            </Button>
          </div>
        </Modal>
      )}

      {alts && (
        <Modal title={t('pos.alternatives')} onClose={() => setAlts(null)}>
          {alts.length === 0 ? (
            <p className="muted">{t('pos.noStock')}</p>
          ) : (
            <ul className="sessions">
              {alts.map((a) => (
                <li key={a.product_id}>
                  <span>
                    {a.name} · {money(a.sale_price)} · {t('pos.stock', { n: a.available })}
                  </span>
                  <button
                    className="link-strong"
                    onClick={async () => {
                      const r = await api<ProductLite>('GET', `/app/products/${a.product_id}`);
                      await add(r);
                      setAlts(null);
                      setPaying(false);
                    }}
                  >
                    {t('pos.addAlt')}
                  </button>
                </li>
              ))}
            </ul>
          )}
        </Modal>
      )}

      {discountFor !== null && cart[discountFor] && (
        <Modal title={t('pos.discount')} onClose={() => setDiscountFor(null)}>
          <Field
            label={`% · ${cart[discountFor]!.product.name}`}
            type="number"
            min={0}
            max={100}
            value={discountPct}
            autoFocus
            onChange={(e) => setDiscountPct(e.target.value)}
          />
          <div className="actions">
            <Button variant="secondary" onClick={() => setDiscountFor(null)}>
              {t('common.cancel')}
            </Button>
            <Button
              onClick={() => {
                setCart(
                  cart.map((l, i) =>
                    i === discountFor
                      ? { ...l, discountBp: Math.round(Number(discountPct || 0) * 100) }
                      : l,
                  ),
                );
                setDiscountFor(null);
              }}
            >
              {t('common.save')}
            </Button>
          </div>
        </Modal>
      )}

      {askCustomer && (
        <Modal title={t('pos.customer')} onClose={() => setAskCustomer(false)}>
          <Field
            label={t('pay.customerName')}
            value={customer}
            autoFocus
            onChange={(e) => {
              // Un nom saisi à la main n'ouvre pas de crédit : seul un compte choisi le permet.
              setCustomer(e.target.value);
              setAccount(null);
            }}
            onKeyDown={(e) => e.key === 'Enter' && setAskCustomer(false)}
          />
          <ul className="sessions">
            {accounts.map((a) => (
              <li key={a.id}>
                <span>
                  {a.name} ·{' '}
                  {t('pay.available', { amount: money(Math.max(0, a.credit_limit - a.balance)) })}
                </span>
                <button
                  className="link-strong"
                  disabled={!a.active}
                  onClick={() => {
                    setAccount(a);
                    setCustomer(a.name);
                    setAskCustomer(false);
                  }}
                >
                  {t(a.active ? 'pay.useAccount' : 'cust.inactive')}
                </button>
              </li>
            ))}
          </ul>
          <div className="actions">
            <Button onClick={() => setAskCustomer(false)}>{t('common.save')}</Button>
          </div>
        </Modal>
      )}

      {renderClose()}
      {doc && (
        <DocModal
          title={doc.title}
          path={doc.path}
          onClose={() => {
            setDoc(null);
            search.current?.focus();
          }}
        />
      )}
    </div>
  );
}
