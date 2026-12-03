import { useEffect, useState } from 'react';
import { useT } from '@sanara/i18n';
import { isTeamPermissionChecked } from '@sanara/shared';
import { Badge, Button, Field, Modal, Switch, Table, useToast } from '@sanara/ui';
import { api, ApiError } from '../api/client';

interface Station {
  id: string;
  label: string;
  created_at: string;
  last_used_at: string | null;
}
interface Member {
  id: string;
  email: string;
  display_name: string | null;
  phone: string | null;
  role_code: string;
  status: string;
  max_discount_bp: number | null;
  last_login_at: string | null;
  permissions?: string[];
  permission_overrides?: Array<{ permission_code: string; granted: boolean }>;
}
const ROLES = ['pharmacist', 'storekeeper', 'preparateur', 'cashier', 'accountant'];
/** H7 : droits principaux de chaque rôle, rappelés à la création du compte. */
const RIGHTS: Record<string, Record<string, boolean>> = {
  cashier: { sell: true, pickup: true, cancel: false, back: false },
  pharmacist: { sell: true, pickup: true, cancel: true, back: true },
  preparateur: { sell: true, pickup: true, cancel: false, back: false },
  storekeeper: { sell: false, pickup: false, cancel: false, back: true },
  accountant: { sell: false, pickup: false, cancel: false, back: true },
};
const when = (s: string | null) =>
  s
    ? new Date(s.replace(' ', 'T') + 'Z').toLocaleString(undefined, {
        dateStyle: 'short',
        timeStyle: 'short',
      })
    : null;
const TEAM_TOGGLES = ['sales.cancel', 'sales.discount', 'narcotics.dispense', 'finance.read'];
const TONE: Record<string, 'ok' | 'wait' | 'neutral'> = {
  active: 'ok',
  pending_activation: 'wait',
  disabled: 'neutral',
};

export function TeamPage() {
  const { t } = useT();
  const toast = useToast();
  const [members, setMembers] = useState<Member[]>([]);
  const [open, setOpen] = useState(false);
  const [f, setF] = useState({ name: '', email: '', phone: '', role: 'cashier', discount: '5' });
  const [err, setErr] = useState<Record<string, string>>({});
  const [stations, setStations] = useState<Station[]>([]);
  const load = () =>
    Promise.all([
      api<{ members: Member[] }>('GET', '/app/team').then((r) => setMembers(r.members)),
      api<{ stations: Station[] }>('GET', '/app/stations').then((r) => setStations(r.stations)),
    ]);
  useEffect(() => {
    void load();
  }, []);

  async function run(p: Promise<unknown>) {
    try {
      await p;
      await load();
    } catch (e) {
      toast(
        e instanceof ApiError && e.code === 'conflict'
          ? t('team.lastOwner')
          : t('errors.server_error'),
        'error',
      );
    }
  }
  async function create() {
    try {
      const { id } = await api<{ id: string }>('POST', '/app/team', {
        name: f.name,
        email: f.email,
        phone: f.phone || null,
        role: f.role,
      });
      if (f.discount.trim() !== '' && RIGHTS[f.role]?.sell)
        await api('PUT', `/app/team/${id}/discount`, {
          max_discount_bp: Math.round(Number(f.discount.replace(',', '.')) * 100),
        });
      toast(t('team.invited'));
      setOpen(false);
      setF({ name: '', email: '', phone: '', role: 'cashier', discount: '5' });
      setErr({});
      await load();
    } catch (e) {
      setErr(e instanceof ApiError ? ((e.details.fields ?? {}) as Record<string, string>) : {});
      if (e instanceof ApiError && e.code === 'conflict') setErr({ email: 'conflict' });
    }
  }

  return (
    <div>
      <div className="row">
        <h1>{t('team.title')}</h1>
        <Button onClick={() => setOpen(true)}>{t('team.add')}</Button>
      </div>
      <Table
        rowKey={(m: Member) => m.id}
        rows={members}
        columns={[
          {
            key: 'e',
            header: t('team.member'),
            render: (m) => (
              <>
                <b>{m.display_name ?? m.email}</b>
                {m.display_name && <div className="muted">{m.email}</div>}
              </>
            ),
          },
          {
            key: 'l',
            header: t('team.lastLogin'),
            render: (m) =>
              when(m.last_login_at) ?? <span className="muted">{t('team.never')}</span>,
          },
          {
            key: 'd',
            header: t('team.discountCap'),
            render: (m) =>
              m.role_code === 'owner' ? (
                ''
              ) : (
                <input
                  className="cell-input"
                  type="number"
                  min={0}
                  max={100}
                  step={0.5}
                  aria-label={t('team.discountFor', { name: m.display_name ?? m.email })}
                  placeholder={t('team.discountDefault')}
                  defaultValue={m.max_discount_bp === null ? '' : m.max_discount_bp / 100}
                  onBlur={(e) => {
                    const v = e.target.value.trim();
                    const bp = v === '' ? null : Math.round(Number(v) * 100);
                    if (bp !== m.max_discount_bp)
                      void run(api('PUT', `/app/team/${m.id}/discount`, { max_discount_bp: bp }));
                  }}
                />
              ),
          },
          {
            key: 'r',
            header: t('team.role'),
            render: (m) =>
              m.role_code === 'owner' ? (
                t('role.owner')
              ) : (
                <select
                  value={m.role_code}
                  onChange={(e) =>
                    run(api('PUT', `/app/team/${m.id}/role`, { role: e.target.value }))
                  }
                >
                  {ROLES.map((r) => (
                    <option key={r} value={r}>
                      {t(`role.${r}`)}
                    </option>
                  ))}
                </select>
              ),
          },
          {
            key: 'p',
            header: 'Droits',
            render: (m) =>
              m.role_code === 'owner' ? (
                ''
              ) : (
                <span className="perms">
                  {TEAM_TOGGLES.map((p) => (
                    <label key={p}>
                      {t(`perm.${p}`)}{' '}
                      <Switch
                        checked={isTeamPermissionChecked(m, p)}
                        onChange={(v) =>
                          run(api('PUT', `/app/team/${m.id}/permissions/${p}`, { granted: v }))
                        }
                        label={t(`perm.${p}`)}
                      />
                    </label>
                  ))}
                </span>
              ),
          },
          {
            key: 's',
            header: '',
            render: (m) => (
              <Badge tone={TONE[m.status] ?? 'neutral'}>{t(`team.status.${m.status}`)}</Badge>
            ),
          },
          {
            key: 'a',
            header: '',
            render: (m) =>
              m.status === 'disabled' ? (
                <Button
                  size="sm"
                  variant="secondary"
                  onClick={() => run(api('POST', `/app/team/${m.id}/reactivate`))}
                >
                  {t('team.reactivate')}
                </Button>
              ) : (
                <Button
                  size="sm"
                  variant="secondary"
                  onClick={() => run(api('POST', `/app/team/${m.id}/deactivate`))}
                >
                  {t('team.deactivate')}
                </Button>
              ),
          },
        ]}
      />
      <section className="panel" aria-labelledby="stations-title">
        <h2 id="stations-title">{t('team.stations')}</h2>
        <p className="muted">{t('team.stationsHint')}</p>
        {stations.length === 0 ? (
          <p>{t('team.stationsNone')}</p>
        ) : (
          <ul className="plain-list">
            {stations.map((s) => (
              <li key={s.id} className="row">
                <span>
                  <b>{s.label}</b>
                  <span className="muted">
                    {' '}
                    · {t('team.stationLastUsed')} :{' '}
                    {new Date(
                      (s.last_used_at ?? s.created_at).replace(' ', 'T') + 'Z',
                    ).toLocaleString()}
                  </span>
                </span>
                <Button
                  size="sm"
                  variant="secondary"
                  onClick={() => run(api('POST', `/app/stations/${s.id}/revoke`))}
                >
                  {t('team.stationForget')}
                </Button>
              </li>
            ))}
          </ul>
        )}
      </section>
      {open && (
        <Modal title={t('team.add')} onClose={() => setOpen(false)}>
          <div className="stack">
            <Field
              label={t('team.name')}
              value={f.name}
              onChange={(e) => setF({ ...f, name: e.target.value })}
              error={err.name ? t('common.required') : undefined}
            />
            <Field
              label={t('team.email')}
              type="email"
              value={f.email}
              onChange={(e) => setF({ ...f, email: e.target.value })}
              error={err.email ? t('apply.invalid') : undefined}
            />
            <Field
              label={t('team.phone')}
              type="tel"
              value={f.phone}
              onChange={(e) => setF({ ...f, phone: e.target.value })}
              error={err.phone ? t('apply.invalid') : undefined}
            />
            <fieldset className="role-pick">
              <legend className="sa-field__label">{t('team.role')}</legend>
              {['cashier', 'storekeeper', 'pharmacist', 'preparateur', 'accountant'].map((r) => (
                <label key={r} className={`chip${f.role === r ? ' chip--on' : ''}`}>
                  <input
                    type="radio"
                    name="role"
                    className="sr-only"
                    checked={f.role === r}
                    onChange={() => setF({ ...f, role: r })}
                  />
                  {t(`role.${r}`)}
                </label>
              ))}
            </fieldset>
            <section className="panel" aria-labelledby="rights-title">
              <h3 id="rights-title">{t('team.rightsOf', { role: t(`role.${f.role}`) })}</h3>
              <dl className="rights">
                {(['sell', 'pickup'] as const).map((k) => (
                  <div key={k}>
                    <dt>{t(`team.right.${k}`)}</dt>
                    <dd>{t(RIGHTS[f.role]?.[k] ? 'common.yes' : 'common.no')}</dd>
                  </div>
                ))}
                {RIGHTS[f.role]?.sell && (
                  <div>
                    <dt>
                      <label htmlFor="new-discount">{t('team.right.discount')}</label>
                    </dt>
                    <dd>
                      <input
                        id="new-discount"
                        className="cell-input"
                        type="number"
                        min={0}
                        max={100}
                        step={0.5}
                        value={f.discount}
                        onChange={(e) => setF({ ...f, discount: e.target.value })}
                      />{' '}
                      %
                    </dd>
                  </div>
                )}
                {(['cancel', 'back'] as const).map((k) => (
                  <div key={k}>
                    <dt>{t(`team.right.${k}`)}</dt>
                    <dd>{t(RIGHTS[f.role]?.[k] ? 'common.yes' : 'common.no')}</dd>
                  </div>
                ))}
              </dl>
              <p className="muted">{t('team.activationHint')}</p>
            </section>
            <div className="actions">
              <Button variant="secondary" onClick={() => setOpen(false)}>
                {t('common.cancel')}
              </Button>
              <Button onClick={create}>{t('team.create')}</Button>
            </div>
          </div>
        </Modal>
      )}
    </div>
  );
}
