import { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { useT } from '@sanara/i18n';
import { Badge, Button, Field, Modal, Table, useToast } from '@sanara/ui';
import { accessHeader, api } from '../api/client';
import { useSession } from '../app/session';
import { money, useErrorText } from '../lib/common';
import { loadLexicon, readPrescription, readText } from '../lib/reader';

type Level = 1 | 2 | 3;
interface Rules {
  min_confidence: number;
  sampling_percent: number;
  alert_below: number;
  allowed_families: string[] | null;
}
interface Overview {
  level: Level;
  rules: Rules;
  alert: boolean;
  samples_pending: number;
  stats: {
    days: number;
    lines: number;
    accepted_rate: number | null;
    auto_quotes: number;
    errors: { product_changed: number; refused_by_patient: number; unavailable: number };
    trend: { week: string; lines: number; accepted_rate: number | null }[];
  };
  history: { from: number; to: number; reason: string | null; by: string | null; at: string }[];
}
interface Sample {
  quote_id: string;
  request_id: string;
  number: string;
  total: number;
  created_at: string;
  lines: { label: string; read_text: string | null; confidence: number | null; quantity: number }[];
}

const pct = (v: number | null, locale: string) =>
  v === null ? '–' : `${v.toLocaleString(locale, { maximumFractionDigits: 1 })} %`;

/** US25 (T209 à T212, H6) : niveau d'autonomie, règles, fiabilité et contrôles a posteriori. */
export function AssistantPage() {
  const { t, locale } = useT();
  const { can } = useSession();
  const toast = useToast();
  const errText = useErrorText();
  const [view, setView] = useState<Overview | null>(null);
  const [samples, setSamples] = useState<Sample[]>([]);
  const [rules, setRules] = useState<Rules | null>(null);
  const [families, setFamilies] = useState<{ id: string; name: string }[]>([]);
  const [asking, setAsking] = useState<{ level: Level; reason: string } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const owner = can('assistant.configure');

  const load = useCallback(() => {
    api<Overview>('GET', '/app/assistant/autonomy').then((v) => {
      setView(v);
      setRules(v.rules);
    });
    api<{ items: Sample[] }>('GET', '/app/assistant/samples').then((r) => setSamples(r.items));
  }, []);
  useEffect(load, [load]);
  useEffect(() => {
    if (owner)
      api<{ items: { id: string; name: string }[] }>('GET', '/app/families').then((r) =>
        setFamilies(r.items),
      );
  }, [owner]);

  async function changeLevel(level: Level, confirm: boolean, reason = '') {
    try {
      await api('PUT', '/app/assistant/autonomy/level', { level, confirm, reason });
      setAsking(null);
      toast(t('ast.levelSaved', { n: level }));
      load();
    } catch (e) {
      setError(errText(e));
    }
  }
  async function saveRules() {
    try {
      await api('PUT', '/app/assistant/autonomy/rules', rules);
      toast(t('ast.rulesSaved'));
      load();
    } catch (e) {
      setError(errText(e));
    }
  }
  async function verdict(s: Sample, v: 'ok' | 'wrong') {
    await api('POST', `/app/assistant/samples/${s.quote_id}`, { verdict: v });
    load();
  }

  if (!view) return <p className="muted">{t('common.loading')}</p>;
  const s = view.stats;
  return (
    <div className="stack">
      <h1>{t('ast.title')}</h1>
      {view.alert && (
        <div role="alert" className="notice notice--danger">
          {t('ast.alert', { rate: pct(s.accepted_rate, locale), min: view.rules.alert_below })}{' '}
          {owner && (
            <button
              className="link-strong"
              onClick={() => changeLevel((view.level - 1) as Level, false)}
            >
              {t('ast.downgrade', { n: view.level - 1 })}
            </button>
          )}
        </div>
      )}
      {error && (
        <div role="alert" className="form-error">
          {error}
        </div>
      )}

      <section className="panel stack" aria-label={t('ast.levels')}>
        <h2>{t('ast.levels')}</h2>
        <div className="cards">
          {([1, 2, 3] as const).map((n) => (
            <div key={n} className={`panel${view.level === n ? ' is-on' : ''}`}>
              <div className="row">
                <b>{t(`ast.level.${n}`)}</b>
                {view.level === n && <Badge tone="ok">{t('ast.current')}</Badge>}
              </div>
              <p className="muted">{t(`ast.level.${n}.desc`)}</p>
              {owner && view.level !== n && (
                <Button
                  variant="secondary"
                  onClick={() =>
                    n < view.level ? changeLevel(n, false) : setAsking({ level: n, reason: '' })
                  }
                >
                  {n < view.level ? t('ast.back', { n }) : t('ast.raise', { n })}
                </Button>
              )}
            </div>
          ))}
        </div>
        <p className="muted">{t('ast.regulatedRule')}</p>
      </section>

      <section className="panel stack" aria-label={t('ast.reliability')}>
        <h2>{t('ast.reliability', { n: s.days })}</h2>
        <div className="kpis">
          <div className="kpi">
            <span>{t('ast.accepted')}</span>
            <b>{pct(s.accepted_rate, locale)}</b>
          </div>
          <div className="kpi">
            <span>{t('ast.lines')}</span>
            <b>{s.lines}</b>
          </div>
          <div className="kpi">
            <span>{t('ast.autoQuotes')}</span>
            <b>{s.auto_quotes}</b>
          </div>
          <div className="kpi">
            <span>{t('ast.samplesPending')}</span>
            <b>{view.samples_pending}</b>
          </div>
        </div>
        <h3>{t('ast.errors')}</h3>
        <ul>
          {(Object.keys(s.errors) as (keyof typeof s.errors)[]).map((k) => (
            <li key={k}>
              {t(`ast.error.${k}`)} : <b>{s.errors[k]}</b>
            </li>
          ))}
        </ul>
        <h3>{t('ast.trend')}</h3>
        <Table
          rowKey={(w: Overview['stats']['trend'][number]) => w.week}
          rows={s.trend}
          columns={[
            {
              key: 'w',
              header: t('ast.week'),
              render: (w) =>
                new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short' }).format(
                  new Date(`${w.week}T00:00:00`),
                ),
            },
            { key: 'n', header: t('ast.lines'), render: (w) => w.lines },
            { key: 'r', header: t('ast.accepted'), render: (w) => pct(w.accepted_rate, locale) },
          ]}
        />
        {s.trend.length === 0 && <p className="muted">{t('ast.noData')}</p>}
      </section>

      <section className="panel stack" aria-label={t('ast.samples')}>
        <h2>{t('ast.samples')}</h2>
        {samples.length === 0 && <p className="muted">{t('ast.noSamples')}</p>}
        {samples.map((x) => (
          <div key={x.quote_id} className="panel stack">
            <div className="row">
              <Link className="link-strong" to={`/app/demandes/${x.request_id}`}>
                {x.number}
              </Link>
              <b>{money(x.total)}</b>
            </div>
            <ul>
              {x.lines.map((l, i) => (
                <li key={i}>
                  {l.quantity} × {l.label}{' '}
                  <span className="muted">
                    · {t('ast.read', { text: l.read_text ?? '', n: l.confidence ?? 0 })}
                  </span>
                </li>
              ))}
            </ul>
            <div className="actions">
              <Button variant="secondary" onClick={() => verdict(x, 'wrong')}>
                {t('ast.wrong')}
              </Button>
              <Button onClick={() => verdict(x, 'ok')}>{t('ast.right')}</Button>
            </div>
          </div>
        ))}
      </section>

      {owner && rules && (
        <section className="panel stack" aria-label={t('ast.rules')}>
          <h2>{t('ast.rules')}</h2>
          <Field
            label={t('ast.minConfidence')}
            type="number"
            value={String(rules.min_confidence)}
            onChange={(e) => setRules({ ...rules, min_confidence: Number(e.target.value) })}
          />
          <Field
            label={t('ast.sampling')}
            type="number"
            value={String(rules.sampling_percent)}
            onChange={(e) => setRules({ ...rules, sampling_percent: Number(e.target.value) })}
          />
          <Field
            label={t('ast.alertBelow')}
            type="number"
            value={String(rules.alert_below)}
            onChange={(e) => setRules({ ...rules, alert_below: Number(e.target.value) })}
          />
          <div className="stack">
            <label>
              <input
                type="checkbox"
                checked={rules.allowed_families === null}
                onChange={(e) =>
                  setRules({ ...rules, allowed_families: e.target.checked ? null : [] })
                }
              />{' '}
              {t('ast.allFamilies')}
            </label>
            {rules.allowed_families !== null && (
              <div className="cards">
                {families.map((f) => (
                  <label key={f.id}>
                    <input
                      type="checkbox"
                      checked={rules.allowed_families!.includes(f.id)}
                      onChange={(e) =>
                        setRules({
                          ...rules,
                          allowed_families: e.target.checked
                            ? [...rules.allowed_families!, f.id]
                            : rules.allowed_families!.filter((id) => id !== f.id),
                        })
                      }
                    />{' '}
                    {f.name}
                  </label>
                ))}
                {families.length === 0 && <p className="muted">{t('ast.noFamilies')}</p>}
              </div>
            )}
          </div>
          <div className="actions">
            <Button onClick={saveRules}>{t('common.save')}</Button>
          </div>
        </section>
      )}

      {view.history.length > 0 && (
        <section className="panel stack" aria-label={t('ast.history')}>
          <h2>{t('ast.history')}</h2>
          <ul>
            {view.history.map((h, i) => (
              <li key={i}>
                {h.at.slice(0, 16).replace('T', ' ')} · N{h.from} → N{h.to}
                {h.by ? ` · ${h.by}` : ''}
                {h.reason ? ` · ${h.reason}` : ''}
              </li>
            ))}
          </ul>
        </section>
      )}

      {asking && (
        <Modal title={t('ast.confirmTitle', { n: asking.level })} onClose={() => setAsking(null)}>
          <div className="stack">
            <p>{t(`ast.level.${asking.level}.desc`)}</p>
            <p className="notice">{t('ast.confirmText')}</p>
            <Field
              label={t('ast.reason')}
              value={asking.reason}
              onChange={(e) => setAsking({ ...asking, reason: e.target.value })}
            />
            <div className="actions">
              <Button variant="secondary" onClick={() => setAsking(null)}>
                {t('common.cancel')}
              </Button>
              <Button onClick={() => changeLevel(asking.level, true, asking.reason)}>
                {t('ast.confirm', { n: asking.level })}
              </Button>
            </div>
          </div>
        </Modal>
      )}
    </div>
  );
}

interface QueueItem {
  id: string;
  number: string;
  status: string;
  locked_by: string | null;
  pages?: number;
  total: number | null;
}

const TRIED = 'sanara.autoReader.tried';
const SWITCH = 'sanara.autoReader.on';

/**
 * US25 (T207) : au niveau 3, ce poste lit les ordonnances qui arrivent et envoie ses lignes au serveur,
 * qui décide seul si le devis peut partir. La lecture reste sur le poste : rien ne part ailleurs.
 */
export function AutoReader({ items }: { items: QueueItem[] }) {
  const { t } = useT();
  const [level, setLevel] = useState<number | null>(null);
  const [on, setOn] = useState(() => localStorage.getItem(SWITCH) === '1');
  const [busy, setBusy] = useState<string | null>(null);
  const [log, setLog] = useState<{ number: string; outcome: string }[]>([]);
  const tried = useRef(new Set<string>(JSON.parse(sessionStorage.getItem(TRIED) ?? '[]')));

  useEffect(() => {
    api<{ level: number }>('GET', '/app/assistant/autonomy')
      .then((v) => setLevel(v.level))
      .catch(() => setLevel(null));
  }, []);

  useEffect(() => {
    if (!on || level !== 3 || busy) return;
    const next = items.find(
      (r) =>
        r.status === 'received' &&
        r.locked_by === null &&
        r.total === null &&
        (r.pages ?? 0) > 0 &&
        !tried.current.has(r.id),
    );
    if (!next) return;
    tried.current.add(next.id);
    sessionStorage.setItem(TRIED, JSON.stringify([...tried.current].slice(-200)));
    setBusy(next.id);
    void run(next)
      .then((outcome) => setLog((l) => [{ number: next.number, outcome }, ...l].slice(0, 8)))
      .finally(() => setBusy(null));
  }, [on, level, busy, items]);

  async function run(r: QueueItem): Promise<string> {
    try {
      const d = await api<{ documents: { id: string; mime: string }[] }>(
        'GET',
        `/app/requests/${r.id}`,
      );
      const images = d.documents.filter((x) => x.mime !== 'application/pdf');
      if (images.length === 0) return 'pdf';
      await api('POST', '/app/assistant/readings', { request_id: r.id });
      const lexicon = await loadLexicon();
      const base = (import.meta.env.VITE_API_URL as string | undefined) ?? '/api';
      const pages = await Promise.all(
        images.map((x) =>
          fetch(`${base}/app/requests/${r.id}/documents/${x.id}`, { headers: accessHeader() }).then(
            (res) => res.blob(),
          ),
        ),
      );
      const { reading, proposals } = await readPrescription(pages, lexicon.links, () => {});
      const lines = proposals.map((p) => {
        const best = p.matches[0];
        return {
          product_id: best?.product.id ?? null,
          quantity: p.line.quantity ?? 1,
          read_text: readText(p.line),
          // Confiance de la ligne : la plus faible entre la lecture et le rapprochement au catalogue.
          read_confidence: Math.round(best ? Math.min(p.line.confidence, best.score) : 0),
        };
      });
      const res = await api<{ mode: string; reason?: string }>(
        'POST',
        `/app/requests/${r.id}/auto-quote`,
        { lines, anomalies: reading.anomalies },
      );
      return res.mode === 'auto' ? 'auto' : (res.reason ?? 'level');
    } catch (e) {
      console.error('lecture automatique', e);
      return 'failed';
    }
  }

  if (level !== 3) return null;
  return (
    <section className="panel stack" aria-label={t('ast.auto.title')}>
      <div className="row">
        <b>{t('ast.auto.title')}</b>
        <label className="row">
          <input
            type="checkbox"
            checked={on}
            onChange={(e) => {
              setOn(e.target.checked);
              localStorage.setItem(SWITCH, e.target.checked ? '1' : '0');
            }}
          />{' '}
          {t('ast.auto.switch')}
        </label>
      </div>
      <p className="muted">{t(busy ? 'ast.auto.busy' : 'ast.auto.hint')}</p>
      {log.length > 0 && (
        <ul>
          {log.map((l, i) => (
            <li key={i}>
              {l.number} · {t(`ast.outcome.${l.outcome}`)}
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}
