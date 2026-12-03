import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { useT } from '@sanara/i18n';
import { Badge, Button, Field, Modal, Table, useToast } from '@sanara/ui';
import { accessHeader, api } from '../api/client';
import { useSession } from '../app/session';
import { ProductSearch, fmt, money, useErrorText, type ProductLite } from '../lib/common';

interface Patient {
  id: string;
  first_name: string;
  last_name: string;
  birth_date: string | null;
  sex: string | null;
  phone: string | null;
  allergies: string[];
  chronic: string[];
  history: string | null;
  anonymized_at: string | null;
}
interface RxLine {
  id: string;
  label: string;
  posology: string | null;
  qty_prescribed: number;
  qty_dispensed: number;
  remaining: number;
}
interface Prescription {
  id: string;
  number: string;
  prescriber: string;
  issued_on: string;
  status: string;
  renewals: number;
  has_scan: boolean;
  lines: RxLine[];
}
interface Detail extends Patient {
  prescriptions: Prescription[];
}
interface HistoryRow {
  number: string;
  created_at: string;
  name: string;
  qty: number;
  line_total: number;
  prescription: string | null;
}
interface RegisterRow {
  number: string;
  created_at: string;
  product_name: string;
  lot_number: string | null;
  qty: number;
  patient_name: string;
  prescriber: string;
  prescription_ref: string;
  pharmacist: string;
  sale: string;
}
type Form = {
  first_name: string;
  last_name: string;
  birth_date: string;
  sex: string;
  phone: string;
  allergies: string;
  chronic: string;
  history: string;
  consent: boolean;
};

const blankForm = (): Form => ({
  first_name: '',
  last_name: '',
  birth_date: '',
  sex: '',
  phone: '',
  allergies: '',
  chronic: '',
  history: '',
  consent: false,
});
const toList = (s: string) =>
  s
    .split(',')
    .map((x) => x.trim())
    .filter(Boolean);
const iso = (d: Date) =>
  new Date(d.getTime() - d.getTimezoneOffset() * 60_000).toISOString().slice(0, 10);
const RX_TONE: Record<string, 'ok' | 'wait' | 'neutral'> = {
  open: 'neutral',
  partial: 'wait',
  complete: 'ok',
};

/** US17 : dossiers patients, ordonnances et registre des stupéfiants. */
export function PatientsPage() {
  const { t } = useT();
  const toast = useToast();
  const errText = useErrorText();
  const { can } = useSession();
  const [tab, setTab] = useState<'patients' | 'register' | 'consents'>('patients');
  const [consents, setConsents] = useState<
    | {
        created_at: string;
        subject_type: string;
        purpose: string;
        granted: boolean;
        subject: string;
      }[]
    | null
  >(null);
  useEffect(() => {
    if (tab !== 'consents') return;
    api<{ items: NonNullable<typeof consents> }>('GET', '/app/consents')
      .then((r) => setConsents(r.items))
      .catch(() => setConsents([]));
  }, [tab]);
  const [q, setQ] = useState('');
  const [items, setItems] = useState<Patient[]>([]);
  const [open, setOpen] = useState<Detail | null>(null);
  const [history, setHistory] = useState<HistoryRow[]>([]);
  const [form, setForm] = useState<(Form & { id?: string }) | null>(null);
  const [rxForm, setRxForm] = useState<{
    prescriber: string;
    number: string;
    date: string;
    renewals: string;
    lines: { product: ProductLite | null; label: string; qty: string; posology: string }[];
    scan: File | null;
  } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [range, setRange] = useState<[string, string]>([
    iso(new Date(new Date().getFullYear(), new Date().getMonth(), 1)),
    iso(new Date()),
  ]);
  const [register, setRegister] = useState<RegisterRow[] | null>(null);
  const write = can('patients.write');

  const search = useCallback(() => {
    api<{ items: Patient[] }>('GET', `/app/patients?q=${encodeURIComponent(q)}`).then((r) =>
      setItems(r.items),
    );
  }, [q]);
  useEffect(() => {
    const h = setTimeout(search, 200);
    return () => clearTimeout(h);
  }, [search]);
  useEffect(() => {
    if (tab !== 'register') return;
    setRegister(null);
    api<{ items: RegisterRow[] }>('GET', `/app/register?from=${range[0]}&to=${range[1]}`)
      .then((r) => setRegister(r.items))
      .catch(() => setRegister([]));
  }, [tab, range]);

  async function openPatient(id: string) {
    const [d, h] = await Promise.all([
      api<Detail>('GET', `/app/patients/${id}`),
      api<{ items: HistoryRow[] }>('GET', `/app/patients/${id}/history`),
    ]);
    setOpen(d);
    setHistory(h.items);
  }

  async function savePatient() {
    if (!form) return;
    setError(null);
    const body = {
      ...form,
      allergies: toList(form.allergies),
      chronic: toList(form.chronic),
      sex: form.sex || null,
    };
    try {
      if (form.id) await api('PUT', `/app/patients/${form.id}`, body);
      else {
        const r = await api<{ id: string }>('POST', '/app/patients', body);
        form.id = r.id;
      }
      toast(t('pat.saved'));
      const id = form.id!;
      setForm(null);
      search();
      await openPatient(id);
    } catch (e) {
      setError(errText(e));
    }
  }

  async function savePrescription() {
    if (!rxForm || !open) return;
    setError(null);
    try {
      let scan: { name: string; base64: string } | undefined;
      if (rxForm.scan) {
        const buf = new Uint8Array(await rxForm.scan.arrayBuffer());
        let bin = '';
        for (let i = 0; i < buf.length; i += 0x8000)
          bin += String.fromCharCode(...buf.subarray(i, i + 0x8000));
        scan = { name: rxForm.scan.name, base64: btoa(bin) };
      }
      await api('POST', `/app/patients/${open.id}/prescriptions`, {
        prescriber: rxForm.prescriber,
        prescriber_number: rxForm.number || null,
        issued_on: rxForm.date,
        renewals: Number(rxForm.renewals || 0),
        lines: rxForm.lines.map((l) => ({
          product_id: l.product?.id ?? null,
          label: l.label,
          qty: Number(l.qty),
          posology: l.posology || null,
        })),
        scan,
      });
      toast(t('pat.rxSaved'));
      setRxForm(null);
      await openPatient(open.id);
    } catch (e) {
      setError(errText(e));
    }
  }

  async function viewScan(id: string) {
    const base = (import.meta.env.VITE_API_URL as string | undefined) ?? '/api';
    const res = await fetch(`${base}/app/prescriptions/${id}/scan`, { headers: accessHeader() });
    window.open(URL.createObjectURL(await res.blob()), '_blank', 'noopener');
  }

  async function exportRegister() {
    const base = (import.meta.env.VITE_API_URL as string | undefined) ?? '/api';
    const res = await fetch(`${base}/app/register?from=${range[0]}&to=${range[1]}&format=csv`, {
      headers: accessHeader(),
    });
    const url = URL.createObjectURL(await res.blob());
    const a = document.createElement('a');
    a.href = url;
    a.download = `registre-stupefiants-${range[0]}-${range[1]}.csv`;
    a.click();
    URL.revokeObjectURL(url);
  }

  return (
    <div className="stack">
      <div className="row">
        <h1>{t('pat.title')}</h1>
        {write && tab === 'patients' && (
          <Button onClick={() => setForm(blankForm())}>{t('pat.new')}</Button>
        )}
      </div>
      <div className="tabs" role="tablist">
        <button
          role="tab"
          aria-selected={tab === 'patients'}
          className={`chip${tab === 'patients' ? ' chip--on' : ''}`}
          onClick={() => setTab('patients')}
        >
          {t('pat.tab.patients')}
        </button>
        <button
          role="tab"
          aria-selected={tab === 'consents'}
          className={`chip${tab === 'consents' ? ' chip--on' : ''}`}
          onClick={() => setTab('consents')}
        >
          {t('pat.tab.consents')}
        </button>
        {can('narcotics.dispense') && (
          <button
            role="tab"
            aria-selected={tab === 'register'}
            className={`chip${tab === 'register' ? ' chip--on' : ''}`}
            onClick={() => setTab('register')}
          >
            {t('pat.tab.register')}
          </button>
        )}
      </div>
      {error && (
        <div role="alert" className="form-error">
          {error}
        </div>
      )}

      {tab === 'consents' && (
        <Table
          rowKey={(c) => `${c.created_at}${c.subject}${c.purpose}`}
          rows={consents ?? []}
          columns={[
            { key: 'd', header: t('fin.date'), render: (c) => c.created_at.slice(0, 16) },
            { key: 's', header: t('pat.col.name'), render: (c) => c.subject },
            { key: 'p', header: t('data.purpose'), render: (c) => t(`data.purposes.${c.purpose}`) },
            {
              key: 'g',
              header: '',
              render: (c) => (
                <Badge tone={c.granted ? 'ok' : 'neutral'}>
                  {t(c.granted ? 'data.granted' : 'data.withdrawn')}
                </Badge>
              ),
            },
          ]}
        />
      )}

      {tab === 'patients' && (
        <>
          <input
            className="search"
            aria-label={t('pat.search')}
            placeholder={t('pat.search')}
            value={q}
            onChange={(e) => setQ(e.target.value)}
          />
          <Table
            rowKey={(p: Patient) => p.id}
            rows={items}
            columns={[
              {
                key: 'n',
                header: t('pat.col.name'),
                render: (p) => (
                  <button
                    className="link-strong"
                    onClick={() => void openPatient(p.id)}
                  >{`${p.last_name} ${p.first_name}`}</button>
                ),
              },
              { key: 'b', header: t('pat.col.birth'), render: (p) => p.birth_date ?? '' },
              { key: 't', header: t('team.phone'), render: (p) => p.phone ?? '' },
              {
                key: 'a',
                header: t('pat.col.allergies'),
                render: (p) =>
                  p.allergies.map((a) => (
                    <Badge key={a} tone="danger">
                      {a}
                    </Badge>
                  )),
              },
            ]}
          />
          {items.length === 0 && <p className="muted">{t('pat.none')}</p>}

          {open && (
            <section className="panel stack" aria-labelledby="patient-title">
              <div className="row">
                <h2 id="patient-title">{`${open.first_name} ${open.last_name}`}</h2>
                {write && !open.anonymized_at && (
                  <span className="row">
                    <Button
                      size="sm"
                      variant="secondary"
                      onClick={() =>
                        setForm({
                          id: open.id,
                          first_name: open.first_name,
                          last_name: open.last_name,
                          birth_date: open.birth_date ?? '',
                          sex: open.sex ?? '',
                          phone: open.phone ?? '',
                          allergies: open.allergies.join(', '),
                          chronic: open.chronic.join(', '),
                          history: open.history ?? '',
                          consent: true,
                        })
                      }
                    >
                      {t('common.edit')}
                    </Button>
                    <Button
                      size="sm"
                      onClick={() =>
                        setRxForm({
                          prescriber: '',
                          number: '',
                          date: iso(new Date()),
                          renewals: '0',
                          lines: [],
                          scan: null,
                        })
                      }
                    >
                      {t('pat.newRx')}
                    </Button>
                    <Button
                      size="sm"
                      variant="danger"
                      onClick={async () => {
                        if (!window.confirm(t('pat.eraseConfirm'))) return;
                        try {
                          await api('POST', `/app/patients/${open.id}/anonymize`);
                          toast(t('pat.erased'));
                          setOpen(null);
                          search();
                        } catch (e) {
                          setError(errText(e));
                        }
                      }}
                    >
                      {t('pat.erase')}
                    </Button>
                  </span>
                )}
              </div>
              <dl className="rights">
                <div>
                  <dt>{t('pat.col.birth')}</dt>
                  <dd>{open.birth_date ?? '—'}</dd>
                </div>
                <div>
                  <dt>{t('team.phone')}</dt>
                  <dd>{open.phone ?? '—'}</dd>
                </div>
                <div>
                  <dt>{t('pat.col.allergies')}</dt>
                  <dd>
                    {open.allergies.length
                      ? open.allergies.map((a) => (
                          <Badge key={a} tone="danger">
                            {a}
                          </Badge>
                        ))
                      : t('pat.noneKnown')}
                  </dd>
                </div>
                <div>
                  <dt>{t('pat.chronic')}</dt>
                  <dd>{open.chronic.join(', ') || '—'}</dd>
                </div>
              </dl>
              {open.history && <p className="muted">{open.history}</p>}

              <h3>{t('pat.prescriptions')}</h3>
              {open.prescriptions.length === 0 && <p className="muted">{t('pat.noRx')}</p>}
              {open.prescriptions.map((p) => (
                <div key={p.id} className="panel">
                  <div className="row">
                    <span>
                      <b>{p.number}</b> · {p.prescriber} · {p.issued_on}{' '}
                      <Badge tone={RX_TONE[p.status] ?? 'neutral'}>
                        {t(`pat.rxStatus.${p.status}`)}
                      </Badge>
                    </span>
                    <span className="row">
                      {p.has_scan && (
                        <Button size="sm" variant="secondary" onClick={() => void viewScan(p.id)}>
                          {t('pat.viewScan')}
                        </Button>
                      )}
                      {p.status !== 'complete' && can('sales.create') && (
                        <Link className="sa-btn" to={`/app/caisse?ordonnance=${p.id}`}>
                          {t('pat.dispense')}
                        </Link>
                      )}
                    </span>
                  </div>
                  <ul className="plain-list">
                    {p.lines.map((l) => (
                      <li key={l.id}>
                        {l.label}
                        {l.posology ? ` · ${l.posology}` : ''} —{' '}
                        {t('pat.dispensed', { done: l.qty_dispensed, total: l.qty_prescribed })}
                        {l.remaining > 0 && <b> · {t('pat.remaining', { n: l.remaining })}</b>}
                      </li>
                    ))}
                  </ul>
                </div>
              ))}

              <h3>{t('pat.history')}</h3>
              {history.length === 0 ? (
                <p className="muted">{t('pat.noHistory')}</p>
              ) : (
                <Table
                  rowKey={(h: HistoryRow) => `${h.number}${h.name}`}
                  rows={history}
                  columns={[
                    { key: 'd', header: t('rep.from'), render: (h) => h.created_at.slice(0, 10) },
                    { key: 'p', header: t('pur.col.product'), render: (h) => h.name },
                    { key: 'q', header: t('rep.qty'), render: (h) => fmt(h.qty) },
                    { key: 'm', header: t('pur.col.total'), render: (h) => money(h.line_total) },
                    { key: 'o', header: t('pat.rx'), render: (h) => h.prescription ?? '' },
                  ]}
                />
              )}
            </section>
          )}
        </>
      )}

      {tab === 'register' && (
        <section className="stack">
          <div className="row">
            <label className="sa-field">
              <span className="sa-field__label">{t('rep.from')}</span>
              <input
                className="sa-field__input"
                type="date"
                value={range[0]}
                onChange={(e) => e.target.value && setRange([e.target.value, range[1]])}
              />
            </label>
            <label className="sa-field">
              <span className="sa-field__label">{t('rep.to')}</span>
              <input
                className="sa-field__input"
                type="date"
                value={range[1]}
                onChange={(e) => e.target.value && setRange([range[0], e.target.value])}
              />
            </label>
            <Button variant="secondary" onClick={() => void exportRegister()}>
              {t('st.export')}
            </Button>
          </div>
          {register === null ? (
            <p className="muted">{t('common.loading')}</p>
          ) : register.length === 0 ? (
            <p className="muted">{t('pat.registerEmpty')}</p>
          ) : (
            <Table
              rowKey={(r: RegisterRow) => r.number}
              rows={register}
              columns={[
                { key: 'n', header: 'N°', render: (r) => <b>{r.number}</b> },
                { key: 'd', header: t('rep.from'), render: (r) => r.created_at.slice(0, 16) },
                {
                  key: 'p',
                  header: t('pur.col.product'),
                  render: (r) => `${r.product_name}${r.lot_number ? ` · ${r.lot_number}` : ''}`,
                },
                { key: 'q', header: t('rep.qty'), render: (r) => fmt(r.qty) },
                { key: 'pa', header: t('pat.col.name'), render: (r) => r.patient_name },
                {
                  key: 'pr',
                  header: t('pat.prescriber'),
                  render: (r) => `${r.prescriber} · ${r.prescription_ref}`,
                },
                { key: 'ph', header: t('pat.pharmacist'), render: (r) => r.pharmacist },
              ]}
            />
          )}
        </section>
      )}

      {form && (
        <Modal title={t(form.id ? 'pat.edit' : 'pat.new')} onClose={() => setForm(null)}>
          <div className="stack">
            <Field
              label={t('pat.firstName')}
              value={form.first_name}
              onChange={(e) => setForm({ ...form, first_name: e.target.value })}
            />
            <Field
              label={t('pat.lastName')}
              value={form.last_name}
              onChange={(e) => setForm({ ...form, last_name: e.target.value })}
            />
            <Field
              label={t('pat.col.birth')}
              type="date"
              value={form.birth_date}
              onChange={(e) => setForm({ ...form, birth_date: e.target.value })}
            />
            <Field
              label={t('team.phone')}
              type="tel"
              value={form.phone}
              onChange={(e) => setForm({ ...form, phone: e.target.value })}
            />
            <Field
              label={t('pat.allergiesInput')}
              value={form.allergies}
              onChange={(e) => setForm({ ...form, allergies: e.target.value })}
            />
            <Field
              label={t('pat.chronicInput')}
              value={form.chronic}
              onChange={(e) => setForm({ ...form, chronic: e.target.value })}
            />
            <Field
              label={t('pat.historyInput')}
              value={form.history}
              onChange={(e) => setForm({ ...form, history: e.target.value })}
            />
            <label className="check">
              <input
                type="checkbox"
                checked={form.consent}
                onChange={(e) => setForm({ ...form, consent: e.target.checked })}
              />
              {t('pat.consent')}
            </label>
            <div className="actions">
              <Button variant="secondary" onClick={() => setForm(null)}>
                {t('common.cancel')}
              </Button>
              <Button onClick={() => void savePatient()}>{t('common.save')}</Button>
            </div>
          </div>
        </Modal>
      )}

      {rxForm && (
        <Modal title={t('pat.newRx')} onClose={() => setRxForm(null)}>
          <div className="stack">
            <Field
              label={t('pat.prescriber')}
              value={rxForm.prescriber}
              onChange={(e) => setRxForm({ ...rxForm, prescriber: e.target.value })}
            />
            <Field
              label={t('pat.prescriberNumber')}
              value={rxForm.number}
              onChange={(e) => setRxForm({ ...rxForm, number: e.target.value })}
            />
            <Field
              label={t('pat.issuedOn')}
              type="date"
              value={rxForm.date}
              onChange={(e) => setRxForm({ ...rxForm, date: e.target.value })}
            />
            <Field
              label={t('pat.renewals')}
              type="number"
              min={0}
              max={12}
              value={rxForm.renewals}
              onChange={(e) => setRxForm({ ...rxForm, renewals: e.target.value })}
            />
            <ProductSearch
              label={t('pur.addProduct')}
              onPick={(p) =>
                setRxForm(
                  (r) =>
                    r && {
                      ...r,
                      lines: [...r.lines, { product: p, label: p.name, qty: '1', posology: '' }],
                    },
                )
              }
            />
            {rxForm.lines.map((l, i) => {
              const set = (x: Partial<(typeof rxForm.lines)[number]>) =>
                setRxForm({
                  ...rxForm,
                  lines: rxForm.lines.map((y, k) => (k === i ? { ...y, ...x } : y)),
                });
              return (
                <fieldset key={i} className="panel receive-line">
                  <legend>
                    <b>{l.label}</b>
                  </legend>
                  <Field
                    label={t('pur.col.qty')}
                    type="number"
                    min={1}
                    value={l.qty}
                    onChange={(e) => set({ qty: e.target.value })}
                  />
                  <Field
                    label={t('pat.posology')}
                    value={l.posology}
                    onChange={(e) => set({ posology: e.target.value })}
                  />
                </fieldset>
              );
            })}
            <label className="dropzone">
              <strong>{rxForm.scan ? rxForm.scan.name : t('pat.scan')}</strong>
              <span className="muted">{t('pat.scanHint')}</span>
              <input
                type="file"
                accept="image/jpeg,image/png,application/pdf"
                hidden
                onChange={(e) => setRxForm({ ...rxForm, scan: e.target.files?.[0] ?? null })}
              />
            </label>
            <div className="actions">
              <Button variant="secondary" onClick={() => setRxForm(null)}>
                {t('common.cancel')}
              </Button>
              <Button disabled={rxForm.lines.length === 0} onClick={() => void savePrescription()}>
                {t('common.save')}
              </Button>
            </div>
          </div>
        </Modal>
      )}
    </div>
  );
}
