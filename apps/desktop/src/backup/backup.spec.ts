import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { randomBytes } from 'node:crypto';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { openLocalDatabase, type LocalDatabase } from '../local-db';
import { applyPendingRestore, Backups, PENDING } from './backup';

let dir: string;
let db: LocalDatabase;
const key = randomBytes(32);

beforeEach(() => {
  dir = fs.mkdtempSync(path.join(os.tmpdir(), 'sanara-bak-'));
  db = openLocalDatabase(path.join(dir, 'sanara.db'));
  db.exec("CREATE TABLE note (texte TEXT); INSERT INTO note VALUES ('avant');");
});
afterEach(() => {
  try {
    db.close();
  } catch {
    // déjà fermée
  }
  fs.rmSync(dir, { recursive: true, force: true });
});

describe('sauvegarde locale chiffrée (T265)', () => {
  it('chiffre la sauvegarde : rien de lisible sans la clé', async () => {
    const b = new Backups(db, path.join(dir, 'sauvegardes'), key);
    const info = await b.create();
    const raw = fs.readFileSync(path.join(dir, 'sauvegardes', info.name));
    expect(raw.includes(Buffer.from('SQLite format 3'))).toBe(false);
    expect(raw.includes(Buffer.from('avant'))).toBe(false);
    const other = new Backups(db, path.join(dir, 'sauvegardes'), randomBytes(32));
    expect(() => other.prepareRestore(info.name, dir)).toThrow('backup_invalid');
  });

  it('garde les 7 dernières', async () => {
    let t = Date.parse('2026-12-01T08:00:00Z');
    const b = new Backups(db, path.join(dir, 'sauvegardes'), key, () => new Date((t += 60_000)));
    for (let i = 0; i < 9; i++) await b.create();
    expect(b.list()).toHaveLength(7);
    expect(b.list()[0]!.name).toBe('sanara-20261201-080900.sbak');
  });

  it('restaure au redémarrage une sauvegarde vérifiée, en gardant l’ancienne base', async () => {
    const b = new Backups(db, path.join(dir, 'sauvegardes'), key);
    const info = await b.create();
    db.exec("UPDATE note SET texte = 'apres'");
    b.prepareRestore(info.name, dir);
    expect(fs.existsSync(path.join(dir, PENDING))).toBe(true);
    db.close();

    const file = path.join(dir, 'sanara.db');
    expect(applyPendingRestore(dir, file)).toBe(true);
    expect(fs.existsSync(`${file}.avant-restauration`)).toBe(true);
    db = openLocalDatabase(file);
    expect(db.prepare('SELECT texte FROM note').get()).toEqual({ texte: 'avant' });
    expect(applyPendingRestore(dir, file)).toBe(false);
  });

  it('refuse un nom de fichier étranger', () => {
    const b = new Backups(db, path.join(dir, 'sauvegardes'), key);
    expect(() => b.prepareRestore('../../secret.db', dir)).toThrow('backup_invalid');
  });
});
