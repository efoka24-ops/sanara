import { useEffect, useState, type FormEvent } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { useT } from '@sanara/i18n';
import { Button, Field } from '@sanara/ui';
import { api, ApiError, setTokens } from '../api/client';
import { useSession, type Role } from '../app/session';
import { BrandPanel } from '../app/BrandPanel';
import { useDesktop } from '../app/desktop';

interface Tokens {
  access: string;
  refresh: string;
  user: { mfa_setup_required?: boolean };
}
type LoginResult = Partial<Tokens> & { mfa_required?: boolean; mfa_token?: string };
interface Staff {
  id: string;
  name: string;
  role: string;
}

/** A7 : poste reconnu de la pharmacie (« Se souvenir de ce poste »). */
const STATION_KEY = 'sanara.station';
const readStation = () => {
  try {
    return localStorage.getItem(STATION_KEY);
  } catch {
    return null;
  }
};

export function LoginPage() {
  const { t } = useT();
  const { signIn } = useSession();
  const nav = useNavigate();
  const [stationToken, setStationToken] = useState<string | null>(readStation);
  const [mode, setMode] = useState<'email' | 'pin'>(stationToken ? 'pin' : 'email');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [remember, setRemember] = useState(false);
  const [mfaToken, setMfaToken] = useState<string | null>(null);
  const [code, setCode] = useState('');
  const [staff, setStaff] = useState<Staff[] | null>(null);
  const [who, setWho] = useState('');
  const [pin, setPin] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const { desktop, status, refresh } = useDesktop();
  const [station, setStation] = useState('');
  // D2 : un poste pas encore nommé s'active à la première connexion.
  const activation = desktop && status !== null && status.station === null;

  // Un poste desktop pas encore activé se nomme à la connexion par e-mail.
  useEffect(() => {
    if (activation) setMode('email');
  }, [activation]);

  useEffect(() => {
    if (mode !== 'pin' || !stationToken) return;
    let live = true;
    api<{ staff: Staff[] }>('POST', '/auth/station/staff', { station_token: stationToken })
      .then((r) => {
        if (!live) return;
        setStaff(r.staff);
        if (r.staff.length === 1) setWho(r.staff[0]!.id);
      })
      .catch((err: unknown) => {
        if (!live) return;
        if (err instanceof ApiError && err.code === 'invalid_station') {
          localStorage.removeItem(STATION_KEY);
          setStationToken(null);
        } else
          setError(err instanceof ApiError ? t(`errors.${err.code}`) : t('errors.server_error'));
      });
    return () => {
      live = false;
    };
  }, [mode, stationToken, t]);

  async function finish(r: Tokens) {
    setTokens(r.access, r.refresh);
    const me = await api<{
      role: Role;
      permissions: string[];
      mfa_setup_required: boolean;
      tenant_id: string | null;
    }>('GET', '/auth/me');
    if (activation && station.trim() !== '' && me.permissions.includes('sales.create')) {
      await api('POST', '/_desktop/station', { name: station });
      await refresh();
    }
    if (remember && me.tenant_id && !me.mfa_setup_required) {
      const label = station.trim() || status?.station || t('login.stationLabel');
      const s = await api<{ station_token: string }>('POST', '/auth/station', { label });
      localStorage.setItem(STATION_KEY, s.station_token);
    }
    signIn({ role: me.role, permissions: me.permissions, mfaSetupRequired: me.mfa_setup_required });
    nav(me.mfa_setup_required ? '/securite' : me.role === 'super_admin' ? '/admin' : '/app', {
      replace: true,
    });
  }

  async function submit(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      if (mode === 'pin') {
        await finish(
          await api<Tokens>('POST', '/auth/pin-login', {
            station_token: stationToken,
            user_id: who,
            pin,
          }),
        );
      } else if (mfaToken) {
        await finish(await api<Tokens>('POST', '/auth/mfa/verify', { mfa_token: mfaToken, code }));
      } else {
        const r = await api<LoginResult>('POST', '/auth/login', {
          email,
          password,
          device_label: navigator.userAgent.includes('Electron') ? 'Poste Sanara' : 'Navigateur',
        });
        if (r.mfa_required && r.mfa_token) setMfaToken(r.mfa_token);
        else await finish(r as Tokens);
      }
    } catch (err) {
      setError(err instanceof ApiError ? t(`errors.${err.code}`) : t('errors.server_error'));
      if (mode === 'pin') setPin('');
    } finally {
      setBusy(false);
    }
  }

  const choose = (m: 'email' | 'pin') => {
    setMode(m);
    setError(null);
  };

  return (
    <div className="brand-split brand-split--login">
      <BrandPanel
        image={desktop ? 'hors-ligne' : 'officine'}
        title={t('home.title')}
        lead={t('home.lead')}
      />
      <form className="card-form" onSubmit={submit}>
        <h1>{mfaToken ? t('mfa.title') : t(activation ? 'desk.activate' : 'login.title')}</h1>
        {!mfaToken && !activation && (
          <div className="seg" role="tablist" aria-label={t('login.title')}>
            {(['email', 'pin'] as const).map((m) => (
              <button
                key={m}
                type="button"
                role="tab"
                aria-selected={mode === m}
                className={`seg__item${mode === m ? ' seg__item--on' : ''}`}
                onClick={() => choose(m)}
              >
                {t(m === 'email' ? 'auth.email' : 'auth.pinTab')}
              </button>
            ))}
          </div>
        )}
        {activation && !mfaToken && <p className="muted">{t('desk.activateHint')}</p>}
        {mode === 'email' && !mfaToken && (
          <>
            <Field
              label={t('auth.email')}
              type="email"
              autoComplete="username"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              required
            />
            <Field
              label={t('auth.password')}
              type="password"
              autoComplete="current-password"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              required
            />
            {activation && (
              <Field
                label={t('desk.stationName')}
                value={station}
                maxLength={20}
                onChange={(e) => setStation(e.target.value)}
              />
            )}
            <label className="check">
              <input
                type="checkbox"
                checked={remember}
                onChange={(e) => setRemember(e.target.checked)}
              />
              {t('login.remember')}
            </label>
          </>
        )}
        {mode === 'pin' && !stationToken && <p className="notice">{t('login.pinNoStation')}</p>}
        {mode === 'pin' && stationToken && staff !== null && staff.length === 0 && (
          <p className="notice">{t('login.pinNobody')}</p>
        )}
        {mode === 'pin' && stationToken && staff !== null && staff.length > 0 && (
          <>
            <label className="sa-field">
              <span className="sa-field__label">{t('login.who')}</span>
              <select
                className="sa-field__input"
                value={who}
                required
                onChange={(e) => setWho(e.target.value)}
              >
                <option value="">{t('login.whoPick')}</option>
                {staff.map((s) => (
                  <option key={s.id} value={s.id}>
                    {s.name} · {t(`role.${s.role}`)}
                  </option>
                ))}
              </select>
            </label>
            <Field
              label={t('login.pin')}
              type="password"
              inputMode="numeric"
              autoComplete="off"
              pattern="\d{4}"
              maxLength={4}
              value={pin}
              onChange={(e) => setPin(e.target.value.replace(/\D/g, ''))}
              required
            />
          </>
        )}
        {mfaToken && (
          <Field
            label={t('mfa.code')}
            inputMode="numeric"
            autoComplete="one-time-code"
            autoFocus
            value={code}
            onChange={(e) => setCode(e.target.value)}
            required
          />
        )}
        {error && (
          <div role="alert" className="form-error">
            {error}
          </div>
        )}
        {(mode === 'email' || (stationToken && staff !== null && staff.length > 0)) && (
          <Button type="submit" block disabled={busy}>
            {mfaToken ? t('mfa.verify') : t('login.submit')}
          </Button>
        )}
        {!mfaToken && (
          <p className="muted">
            {mode === 'email' && (
              <>
                <Link to="/mot-de-passe-oublie">{t('auth.forgot')}</Link>
                <br />
              </>
            )}
            {t('login.noAccount')} <Link to="/inscription">{t('login.apply')}</Link>
          </p>
        )}
      </form>
    </div>
  );
}
