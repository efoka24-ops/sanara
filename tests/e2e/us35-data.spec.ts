import { expect, test } from '@playwright/test';
import { loginAs } from './helpers';

/** US35 : notifications, préférences par canal, export complet, journal des consentements. */
test('US35 : préférences de notification, export de l’archive et journal des consentements', async ({
  page,
}) => {
  await loginAs(page, 'owner@demo.test');
  await page.getByRole('button', { name: /^Notifications/ }).click();
  await expect(page.getByRole('region', { name: 'Notifications' })).toBeVisible();

  await page.getByRole('navigation').getByRole('link', { name: 'Sécurité' }).click();
  const prefs = page.getByRole('region', { name: 'Notifications' });
  const box = prefs.getByLabel('Rapport de la semaine · E-mail');
  await expect(box).toBeChecked();
  await box.uncheck();
  await expect(box).not.toBeChecked();
  await box.check();

  const download = page.waitForEvent('download');
  await page.getByRole('button', { name: 'Télécharger l’archive' }).click();
  expect((await download).suggestedFilename()).toMatch(/^sanara-export-\d{4}-\d{2}-\d{2}\.zip$/);

  await page.goto('/connexion');
  await loginAs(page, 'owner@demo.test');
  await page.getByRole('navigation').getByRole('link', { name: 'Patients', exact: true }).click();
  await page.getByRole('tab', { name: 'Consentements' }).click();
  await expect(page.getByRole('table').or(page.getByText('Aucun'))).toBeVisible();
});
