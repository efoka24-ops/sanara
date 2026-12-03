import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useT } from '@sanara/i18n';
import { Button, Field, Switch } from '@sanara/ui';
import { api, ApiError } from '../api/client';
import { Art } from '../app/BrandPanel';
import { defaultDays, HoursEditor, savedDays, type Day } from '../app/HoursEditor';

const STEPS = ['hours', 'team', 'catalog', 'visibility'] as const;
type Step = (typeof STEPS)[number];
interface Onboarding {
  steps: Record<Step, string>;
  current: Step | null;
  percent: number;
  finished: boolean;
}
interface Member {
  name: string;
  email: string;
  phone: string;
  role: string;
  error?: string;
  sent?: boolean;
}
const ROLES = ['pharmacist', 'cashier', 'storekeeper', 'preparateur', 'accountant'];
const blank = (): Member => ({ name: '', email: '', phone: '', role: 'cashier' });

/** T286 : assistant de configuration A8 à A11 (horaires et garde, équipe, catalogue, visibilité). */
export function SetupPage() {
  const { t } = useT();
  const nav = useNavigate();
  const [o, setO] = useState<Onboarding | null>(null);
  const [step, setStep] = useState<Step>('hours');
  const [days, setDays] = useState<Day[]>(defaultDays());
  const [duty, setDuty] = useState({ on: false, date: '', from: '20:00', to: '08:00' });
  const [members, setMembers] = useState<Member[]>([blank()]);
  const [catalog, setCatalog] = useState<'reference' | 'import' | 'empty'>('reference');
  const [csv, setCsv] = useState<File | null>(null);
  const [report, setReport] = useState<string | null>(null);
  const [visible, setVisible] = useState(true);
  const [requests, setRequests] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api<Onboarding>('GET', '/app/onboarding').then((r) => {
      setO(r);
      if (r.current) setStep(r.current);
    });
    api<{ opening_hours: Day[]; settings: Record<string, unknown> }>('GET', '/app/settings').then(
      (r) => {
        setDays(savedDays(r.opening_hours));
        if (r.settings.accept_requests === false) setRequests(false);
      },
    );
  }, []);

  const idx = STEPS.indexOf(step);
  const patch = (i: number, m: Partial<Member>) =>
    setMembers(members.map((x, j) => (j === i ? { ...x, ...m } : x)));

  /** Invitations : chaque ligne remplie part ; les lignes en erreur restent pour correction. */
  async function invite(): Promise<boolean> {
    let ok = true;
    const next = [...members];
    for (const [i, m] of next.entries()) {
      if (m.sent || (!m.name.trim() && !m.email.trim())) continue;
      try {
        await api('POST', '/app/team', {
          name: m.name,
          email: m.email,
          phone: m.phone || null,
          role: m.role,
        });
        next[i] = { ...m, sent: true, error: undefined };
      } catch (e) {
        ok = false;
        const fields = e instanceof ApiError ? Object.keys(e.details.fields ?? {}) : [];
        next[i] = {
          ...m,
          error:
            e instanceof ApiError && e.code === 'conflict'
              ? t('setup.memberExists')
              : fields.length
                ? t('setup.memberInvalid')
                : t('errors.server_error'),
        };
      }
    }
    setMembers(next);
    return ok;
  }

  async function advance(skip = false) {
    setError(null);
    setBusy(true);
    try {
      if (step === 'hours' && !skip) {
        await api('PUT', '/app/opening-hours', { days });
        if (duty.on && duty.date)
          await api('POST', '/app/storefront/duties', {
            date: duty.date,
            from: duty.from,
            to: duty.to,
          });
      }
      if (step === 'team' && !skip && !(await invite())) return;
      if (step === 'catalog' && !skip) {
        if (catalog === 'reference') await api('POST', '/app/products/reference');
        if (catalog === 'import' && csv) {
          const r = await api<{ created: number; updated: number; rejected: unknown[] }>(
            'POST',
            '/app/products/import',
            { csv: await csv.text() },
          );
          setReport(t('cat.importReport', { c: r.created, u: r.updated, r: r.rejected.length }));
        }
      }
      if (step === 'visibility') {
        await api('PUT', '/app/visibility', { visible });
        await api('PUT', '/app/settings', { settings: { accept_requests: requests } });
      }
      const r = await api<Onboarding>('POST', `/app/onboarding/${step}`, { skip });
      setO(r);
      if (idx === STEPS.length - 1 || r.finished) nav('/app');
      else setStep(STEPS[idx + 1]!);
    } catch {
      setError(t('errors.server_error'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="setup">
      <aside className="setup__side">
        <h2>{t('setup.title')}</h2>
        <ol>
          {STEPS.map((s, i) => (
            <li
              key={s}
              className={s === step ? 'is-current' : o?.steps[s] !== 'todo' && o ? 'is-done' : ''}
            >
              <span>{o?.steps[s] !== 'todo' && o && s !== step ? '✓' : i + 1}</span>
              {t(`setup.${s}`)}
            </li>
          ))}
        </ol>
        <p className="muted">{t('setup.progress', { percent: o?.percent ?? 0 })}</p>
        <p className="muted">{t('setup.later')}</p>
        <Art name="stock" className="setup__art" />
      </aside>
      <section className="setup__main">
        {step === 'hours' && (
          <>
            <h1>{t('setup.hoursTitle')}</h1>
            <p className="muted">{t('setup.hoursHint')}</p>
            <HoursEditor days={days} onChange={setDays} />
            <div className="panel">
              <h2>{t('setup.dutyTitle')}</h2>
              <p className="muted">{t('setup.dutyHint')}</p>
              <label className="check">
                <input
                  type="checkbox"
                  checked={duty.on}
                  onChange={(e) => setDuty({ ...duty, on: e.target.checked })}
                />
                {t('setup.dutyOn')}
              </label>
              {duty.on && (
                <div className="grid3">
                  <Field
                    label={t('setup.dutyDate')}
                    type="date"
                    value={duty.date}
                    onChange={(e) => setDuty({ ...duty, date: e.target.value })}
                  />
                  <Field
                    label={t('setup.dutyFrom')}
                    type="time"
                    value={duty.from}
                    onChange={(e) => setDuty({ ...duty, from: e.target.value })}
                  />
                  <Field
                    label={t('setup.dutyTo')}
                    type="time"
                    value={duty.to}
                    onChange={(e) => setDuty({ ...duty, to: e.target.value })}
                  />
                </div>
              )}
            </div>
          </>
        )}
        {step === 'team' && (
          <>
            <h1>{t('setup.teamTitle')}</h1>
            <p className="muted">{t('setup.teamHint')}</p>
            {members.map((m, i) => (
              <fieldset key={i} className="panel member-row" disabled={m.sent}>
                <legend className="sr-only">{t('setup.member', { n: i + 1 })}</legend>
                <Field
                  label={t('team.name')}
                  value={m.name}
                  onChange={(e) => patch(i, { name: e.target.value })}
                />
                <Field
                  label={t('team.email')}
                  type="email"
                  value={m.email}
                  onChange={(e) => patch(i, { email: e.target.value })}
                />
                <Field
                  label={t('team.phone')}
                  type="tel"
                  value={m.phone}
                  onChange={(e) => patch(i, { phone: e.target.value })}
                />
                <label className="sa-field">
                  <span className="sa-field__label">{t('team.role')}</span>
                  <select
                    className="sa-field__input"
                    value={m.role}
                    onChange={(e) => patch(i, { role: e.target.value })}
                  >
                    {ROLES.map((r) => (
                      <option key={r} value={r}>
                        {t(`role.${r}`)}
                      </option>
                    ))}
                  </select>
                </label>
                {m.sent ? (
                  <span className="muted">✓ {t('setup.invited')}</span>
                ) : (
                  members.length > 1 && (
                    <button
                      type="button"
                      className="linklike"
                      aria-label={t('setup.removeMember', { n: i + 1 })}
                      onClick={() => setMembers(members.filter((_, j) => j !== i))}
                    >
                      ✕
                    </button>
                  )
                )}
                {m.error && (
                  <div role="alert" className="form-error">
                    {m.error}
                  </div>
                )}
              </fieldset>
            ))}
            <button
              type="button"
              className="linklike"
              onClick={() => setMembers([...members, blank()])}
            >
              + {t('setup.addMember')}
            </button>
            <ul className="role-help">
              {['pharmacist', 'cashier', 'storekeeper'].map((r) => (
                <li key={r}>
                  <b>{t(`role.${r}`)}</b> {t(`setup.roleHelp.${r}`)}
                </li>
              ))}
            </ul>
          </>
        )}
        {step === 'catalog' && (
          <>
            <h1>{t('setup.catalogTitle')}</h1>
            <p className="muted">{t('setup.catalogChoose')}</p>
            <div className="choice-list" role="radiogroup" aria-label={t('setup.catalogTitle')}>
              {(['reference', 'import', 'empty'] as const).map((c) => (
                <label key={c} className={`choice${catalog === c ? ' choice--on' : ''}`}>
                  <input
                    type="radio"
                    name="catalog"
                    checked={catalog === c}
                    onChange={() => setCatalog(c)}
                  />
                  <span>
                    {c === 'reference' && <em className="eyebrow">{t('setup.advised')}</em>}
                    <b>{t(`setup.cat.${c}`)}</b>
                    <span className="muted">{t(`setup.cat.${c}Hint`)}</span>
                  </span>
                </label>
              ))}
            </div>
            {catalog === 'import' && (
              <label className="dropzone">
                <strong>{csv ? csv.name : t('setup.csvPick')}</strong>
                <span className="muted">{t('setup.csvHint')}</span>
                <input
                  type="file"
                  accept=".csv,text/csv"
                  hidden
                  onChange={(e) => setCsv(e.target.files?.[0] ?? null)}
                />
              </label>
            )}
            {report && (
              <div role="status" className="notice">
                {report}
              </div>
            )}
          </>
        )}
        {step === 'visibility' && (
          <>
            <h1>{t('setup.visTitle')}</h1>
            <p className="muted">{t('setup.visHint')}</p>
            <div className="panel row">
              <div>
                <b>{t('setup.visPublic')}</b>
                <div className="muted">{t('setup.visPublicHint')}</div>
              </div>
              <Switch checked={visible} onChange={setVisible} label={t('setup.visPublic')} />
            </div>
            <div className="panel row">
              <div>
                <b>{t('setup.visRequests')}</b>
                <div className="muted">{t('setup.visRequestsHint')}</div>
              </div>
              <Switch checked={requests} onChange={setRequests} label={t('setup.visRequests')} />
            </div>
            <div className="notice">
              <b>{t('setup.assistantLevel')}</b> {t('setup.assistantLevelHint')}
            </div>
          </>
        )}
        {error && (
          <div role="alert" className="form-error">
            {error}
          </div>
        )}
        <div className="actions">
          {idx > 0 ? (
            <Button variant="secondary" onClick={() => setStep(STEPS[idx - 1]!)}>
              {t('common.back')}
            </Button>
          ) : (
            <button className="link" onClick={() => advance(true)}>
              {t('setup.skip')}
            </button>
          )}
          {idx > 0 && (
            <button className="link" onClick={() => advance(true)}>
              {t('setup.skip')}
            </button>
          )}
          <Button onClick={() => advance(false)} disabled={busy}>
            {step === 'team'
              ? t('setup.sendInvites')
              : step === 'catalog' && catalog !== 'empty'
                ? t('setup.importContinue')
                : idx === STEPS.length - 1
                  ? t('setup.finish')
                  : t('common.continue')}
          </Button>
        </div>
      </section>
    </div>
  );
}
