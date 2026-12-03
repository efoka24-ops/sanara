import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { expect, test, type Page } from '@playwright/test';
import { E2E } from '../../playwright.config';
import { DEMO_PW, mailFor } from './helpers';

/** Réglage de plateforme écrit directement dans la base de test (le super admin le fait depuis B10). */
function deviceCheck(on: boolean) {
  const db = path.join(E2E.dir, 'db.sqlite').replace(/\\/g, '/');
  execFileSync('php', [
    '-r',
    `$p = new PDO('sqlite:${db}'); $p->exec("DELETE FROM platform_settings WHERE skey = 'new_device_code'"); $p->exec("INSERT INTO platform_settings (skey, svalue, updated_at) VALUES ('new_device_code', '${on ? 1 : 0}', '2026-12-03 10:00:00.000')");`,
  ]);
}

async function signIn(page: Page) {
  await page.goto('/connexion');
  await page.getByLabel('E-mail').fill('storekeeper@demo.test');
  await page.getByLabel('Mot de passe').fill(DEMO_PW);
  await page.getByRole('button', { name: 'Se connecter' }).click();
}

test.afterEach(() => deviceCheck(false));

test('T284 : un nouvel appareil demande un code, puis devient un appareil de confiance', async ({
  page,
  request,
}) => {
  deviceCheck(true);
  await signIn(page);
  await expect(
    page.getByRole('heading', { name: 'Vérifions qu’il s’agit bien de vous' }),
  ).toBeVisible();
  await expect(page.getByText(/Nouvel appareil : .* par e-mail à s•••@demo\.test/)).toBeVisible();
  await expect(page.getByRole('button', { name: /Renvoyer le code dans/ })).toBeDisabled();

  await page.getByLabel('Code reçu par SMS ou par e-mail').fill('123456');
  await page.getByRole('button', { name: 'Valider' }).click();
  await expect(page.getByRole('alert')).toHaveText('Identifiants incorrects.');

  const mail = await mailFor(request, 'storekeeper@demo.test', /Votre code Sanara/);
  const code = mail.subject.match(/\d{6}/)?.[0] ?? '';
  await page.getByLabel('Code reçu par SMS ou par e-mail').fill(code);
  await expect(page.getByLabel('Faire confiance à cet appareil (90 jours)')).toBeChecked();
  await page.getByRole('button', { name: 'Valider' }).click();
  await expect(page.getByRole('heading', { name: 'Tableau de bord' })).toBeVisible();

  // Même navigateur : plus de code.
  await page.getByRole('button', { name: 'Se déconnecter' }).click();
  await signIn(page);
  await expect(page.getByRole('heading', { name: 'Tableau de bord' })).toBeVisible();

  // L'appareil se retire depuis Sécurité ; le code est de nouveau demandé.
  await page.getByRole('navigation').getByRole('link', { name: 'Sécurité' }).click();
  const devices = page.getByRole('region', { name: 'Appareils de confiance' });
  await expect(devices.getByText(/ · /)).toHaveCount(1);
  await devices.getByRole('button', { name: 'Retirer' }).click();
  await expect(devices.getByText('Aucun appareil de confiance.')).toBeVisible();
  await signIn(page);
  await expect(
    page.getByRole('heading', { name: 'Vérifions qu’il s’agit bien de vous' }),
  ).toBeVisible();
});
