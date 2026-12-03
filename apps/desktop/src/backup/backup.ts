/**
 * US35 (T265) : sauvegardes locales chiffrées de la base du poste (AES-256-GCM), les 7 dernières gardées,
 * et restauration au prochain démarrage (la base ne peut pas être remplacée pendant qu'elle est ouverte).
 */
import { createCipheriv, createDecipheriv, randomBytes } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import type { LocalDatabase } from '../local-db';

const MAGIC = Buffer.from('SANARA-BAK1');
const KEEP = 7;
export const PENDING = 'restauration-en-attente.db';

export interface BackupInfo {
  name: string;
  size: number;
  createdAt: string;
}

const stamp = (d: Date) =>
  d.toISOString().replace(/[-:]/g, '').replace(/\..+$/, '').replace('T', '-');

function encrypt(bytes: Buffer, key: Buffer): Buffer {
  const iv = randomBytes(12);
  const cipher = createCipheriv('aes-256-gcm', key, iv);
  const body = Buffer.concat([cipher.update(bytes), cipher.final()]);
  return Buffer.concat([MAGIC, iv, cipher.getAuthTag(), body]);
}

function decrypt(file: Buffer, key: Buffer): Buffer {
  if (!file.subarray(0, MAGIC.length).equals(MAGIC)) throw new Error('backup_invalid');
  const iv = file.subarray(MAGIC.length, MAGIC.length + 12);
  const tag = file.subarray(MAGIC.length + 12, MAGIC.length + 28);
  const decipher = createDecipheriv('aes-256-gcm', key, iv);
  decipher.setAuthTag(tag);
  try {
    return Buffer.concat([decipher.update(file.subarray(MAGIC.length + 28)), decipher.final()]);
  } catch {
    throw new Error('backup_invalid');
  }
}

export class Backups {
  constructor(
    private readonly db: LocalDatabase,
    private readonly dir: string,
    private readonly key: Buffer,
    private readonly now: () => Date = () => new Date(),
  ) {
    if (key.length !== 32) throw new Error('backup_key');
  }

  /** Copie cohérente de la base (API de sauvegarde de SQLite), chiffrée, puis rotation. */
  async create(): Promise<BackupInfo> {
    fs.mkdirSync(this.dir, { recursive: true });
    const tmp = path.join(this.dir, `.en-cours-${process.pid}.db`);
    await this.db.backup(tmp);
    const sealed = encrypt(fs.readFileSync(tmp), this.key);
    fs.rmSync(tmp, { force: true });
    const name = `sanara-${stamp(this.now())}.sbak`;
    fs.writeFileSync(path.join(this.dir, name), sealed);
    for (const old of this.list().slice(KEEP))
      fs.rmSync(path.join(this.dir, old.name), { force: true });
    return this.list().find((b) => b.name === name)!;
  }

  /** Les plus récentes d'abord. */
  list(): BackupInfo[] {
    if (!fs.existsSync(this.dir)) return [];
    return fs
      .readdirSync(this.dir)
      .filter((f) => /^sanara-\d{8}-\d{6}\.sbak$/.test(f))
      .sort()
      .reverse()
      .map((name) => {
        const st = fs.statSync(path.join(this.dir, name));
        return { name, size: st.size, createdAt: st.mtime.toISOString() };
      });
  }

  /**
   * Prépare la restauration : la sauvegarde est déchiffrée et vérifiée maintenant, et la base sera remplacée
   * au prochain démarrage par applyPendingRestore().
   */
  prepareRestore(name: string, dataDir: string): void {
    if (!/^sanara-\d{8}-\d{6}\.sbak$/.test(name)) throw new Error('backup_invalid');
    const plain = decrypt(fs.readFileSync(path.join(this.dir, name)), this.key);
    if (!plain.subarray(0, 16).toString('latin1').startsWith('SQLite format 3'))
      throw new Error('backup_invalid');
    fs.writeFileSync(path.join(dataDir, PENDING), plain);
  }
}

/** Au démarrage, avant d'ouvrir la base : remplace la base par la sauvegarde préparée, en gardant l'ancienne. */
export function applyPendingRestore(dataDir: string, dbFile: string): boolean {
  const pending = path.join(dataDir, PENDING);
  if (!fs.existsSync(pending)) return false;
  if (fs.existsSync(dbFile)) fs.renameSync(dbFile, `${dbFile}.avant-restauration`);
  for (const ext of ['-wal', '-shm']) fs.rmSync(dbFile + ext, { force: true });
  fs.renameSync(pending, dbFile);
  return true;
}
