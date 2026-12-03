import { expect, test } from '@playwright/test';
import { loginAs } from './helpers';

const stamp = Date.now().toString(36);

/** US31 : dépense, TVA, écritures exportables, clôture d'une période. */
test('US31 : le titulaire saisit une dépense, voit la TVA, exporte les écritures et clôture le mois précédent', async ({
  page,
}) => {
  await loginAs(page, 'owner@demo.test');
  await page.getByRole('navigation').getByRole('link', { name: 'Finances' }).click();
  const form = page.getByRole('region', { name: 'Nouvelle dépense' });
  await form.getByLabel('Catégorie').selectOption({ label: 'Eau et électricité' });
  await form.getByLabel('Libellé').fill(`Électricité ${stamp}`);
  await form.getByLabel('Montant TTC').fill('23850');
  await form.getByLabel('Dont TVA (facultatif)').fill('3850');
  await form.getByLabel('Payé par').selectOption({ label: 'Banque' });
  await form.getByRole('button', { name: 'Enregistrer la dépense' }).click();
  await expect(page.getByRole('row', { name: new RegExp(`Électricité ${stamp}`) })).toContainText(
    '23 850 FCFA',
  );

  await page.getByRole('tab', { name: 'TVA et trésorerie' }).click();
  await expect(page.getByRole('region', { name: 'TVA de la période' })).toContainText(
    'TVA déductible',
  );

  await page.getByRole('tab', { name: 'Écritures' }).click();
  await expect(
    page.getByRole('row', { name: new RegExp(`605.*Électricité ${stamp}`) }),
  ).toContainText('20 000 FCFA');
  const download = page.waitForEvent('download');
  await page.getByRole('button', { name: /Exporter les écritures/ }).click();
  expect((await download).suggestedFilename()).toMatch(/^ecritures-.*\.csv$/);

  await page.getByRole('tab', { name: 'Clôtures' }).click();
  await page.getByRole('button', { name: 'Clôturer' }).click();
  await expect(page.getByText(/clôturée le/)).toBeVisible();
});
