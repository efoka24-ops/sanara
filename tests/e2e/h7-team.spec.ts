import { expect, test } from '@playwright/test';
import { apiAs, loginAs, mailFor } from './helpers';

const stamp = Date.now().toString(36);

/** T302 (H7) : création d'un compte caissier avec ses droits et sa remise plafonnée. */
test('H7 : le titulaire crée un caissier, voit ses droits et fixe sa remise maximale', async ({
  page,
  request,
}) => {
  const email = `caissier-${stamp}@e2e.test`;
  await loginAs(page, 'owner@demo.test');
  await page.getByRole('navigation').getByRole('link', { name: 'Équipe et droits' }).click();
  await page.getByRole('button', { name: '+ Ajouter un membre' }).click();
  const dialog = page.getByRole('dialog');
  await dialog.getByLabel('Nom complet').fill(`Ibrahim ${stamp}`);
  await dialog.getByLabel('E-mail').fill(email);
  await dialog.getByLabel('Téléphone').fill('+237 6 00 00 00 03');
  await expect(dialog.getByRole('radio', { name: 'Caissier' })).toBeChecked();
  const rights = dialog.getByRole('region', { name: 'Droits : Caissier' });
  await expect(rights.getByText('Vendre et encaisser')).toBeVisible();
  await expect(rights.getByText('Annuler une vente')).toBeVisible();
  await rights.getByLabel('Remises jusqu’à').fill('3');
  await dialog.getByRole('radio', { name: 'Magasinier' }).check({ force: true });
  await expect(
    dialog.getByRole('region', { name: 'Droits : Magasinier' }).getByLabel('Remises jusqu’à'),
  ).toHaveCount(0);
  await dialog.getByRole('radio', { name: 'Caissier' }).check({ force: true });
  await dialog.getByRole('button', { name: 'Créer le compte' }).click();

  const row = page.getByRole('row', { name: new RegExp(`Ibrahim ${stamp}`) });
  await expect(row).toContainText('jamais');
  await expect(row.getByLabel(/Remise maximale de/)).toHaveValue('3');
  const invite = await mailFor(request, email, /./);
  expect(invite.text).toContain(`Ibrahim ${stamp}`);

  // Le plafond est appliqué par l'API.
  const owner = await apiAs(request, 'owner@demo.test');
  const team = await owner<{ members: { email: string; max_discount_bp: number | null }[] }>(
    'GET',
    '/app/team',
  );
  expect(team.members.find((m) => m.email === email)?.max_discount_bp).toBe(300);
});
