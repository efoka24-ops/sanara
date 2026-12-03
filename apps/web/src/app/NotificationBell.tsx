import { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { useT } from '@sanara/i18n';
import { api } from '../api/client';

interface Item {
  id: string;
  kind: string;
  title: string;
  body: string | null;
  link: string | null;
  created_at: string;
  read_at: string | null;
}

/** US35 (T263) : centre de notifications ; sur le poste Windows, une notification système annonce les nouvelles. */
export function NotificationBell() {
  const { t } = useT();
  const [open, setOpen] = useState(false);
  const [items, setItems] = useState<Item[]>([]);
  const [unread, setUnread] = useState(0);
  const seen = useRef<number | null>(null);

  const load = useCallback(() => {
    api<{ items: Item[]; unread: number }>('GET', '/app/notifications')
      .then((r) => {
        setItems(r.items);
        setUnread(r.unread);
        // Notification système quand de nouvelles arrivent (application de bureau ou navigateur autorisé).
        if (
          seen.current !== null &&
          r.unread > seen.current &&
          'Notification' in window &&
          Notification.permission === 'granted' &&
          r.items[0]
        ) {
          new Notification(r.items[0].title, { body: r.items[0].body ?? undefined });
        }
        seen.current = r.unread;
      })
      .catch(() => undefined);
  }, []);
  useEffect(() => {
    load();
    const id = window.setInterval(() => document.visibilityState === 'visible' && load(), 60_000);
    return () => window.clearInterval(id);
  }, [load]);

  async function readAll() {
    await api('POST', '/app/notifications/read', {});
    load();
  }

  return (
    <div className="bell">
      <button
        type="button"
        className="sidebar__item bell__button"
        aria-expanded={open}
        onClick={() => {
          setOpen(!open);
          if (!open && 'Notification' in window && Notification.permission === 'default')
            void Notification.requestPermission();
        }}
      >
        {t('notif.title')}
        {unread > 0 && <span className="bell__count">{unread}</span>}
      </button>
      {open && (
        <section className="bell__panel" aria-label={t('notif.title')}>
          {items.length === 0 ? (
            <p className="muted">{t('notif.none')}</p>
          ) : (
            <ul className="plain-list">
              {items.map((n) => (
                <li key={n.id} className={n.read_at ? 'muted' : ''}>
                  {n.link ? (
                    <Link to={n.link} onClick={() => setOpen(false)}>
                      <b>{n.title}</b>
                    </Link>
                  ) : (
                    <b>{n.title}</b>
                  )}
                  {n.body && <div className="muted">{n.body}</div>}
                </li>
              ))}
            </ul>
          )}
          {unread > 0 && (
            <button type="button" className="linklike" onClick={() => void readAll()}>
              {t('notif.readAll')}
            </button>
          )}
        </section>
      )}
    </div>
  );
}
