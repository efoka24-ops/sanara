import { expect, test } from '@playwright/test';
import { apiAs, DEMO_PW } from './helpers';

/** T285, maquette A7 : « Se souvenir de ce poste », puis connexion par code PIN de caisse. */
test('A7 : un poste reconnu permet au caissier de se connecter avec son PIN', async ({
  page,
  request,
}) => {
  const cashier = await apiAs(request, 'cashier@demo.test');
  await cashier('PUT', '/auth/pin', { pin: '1357' });

  await page.goto('/connexion');
  await page.getByRole('tab', { name: 'Code PIN caisse' }).click();
  await expect(page.getByText(/Ce poste n’est pas encore reconnu/)).toBeVisible();

  await page.getByRole('tab', { name: 'E-mail' }).click();
  await page.getByLabel('E-mail').fill('owner@demo.test');
  await page.getByLabel('Mot de passe').fill(DEMO_PW);
  await page.getByLabel('Se souvenir de ce poste').check();
  await page.getByRole('button', { name: 'Se connecter' }).click();
  await expect(page.getByRole('heading', { name: 'Tableau de bord' })).toBeVisible();
  await page.getByRole('button', { name: 'Se déconnecter' }).click();

  await page.goto('/connexion');
  await expect(page.getByRole('tab', { name: 'Code PIN caisse' })).toHaveAttribute(
    'aria-selected',
    'true',
  );
  await page.getByLabel('Votre nom').selectOption({ label: 'cashier · Caissier' });
  await page.getByLabel('Code PIN (4 chiffres)').fill('0000');
  await page.getByRole('button', { name: 'Se connecter' }).click();
  await expect(page.getByRole('alert')).toHaveText('Identifiants incorrects.');

  await page.getByLabel('Code PIN (4 chiffres)').fill('1357');
  await page.getByRole('button', { name: 'Se connecter' }).click();
  await expect(page.getByRole('heading', { name: 'Tableau de bord' })).toBeVisible();
  const menu = page.getByRole('navigation');
  await expect(menu.getByRole('link', { name: 'Caisse' })).toBeVisible();
  await expect(menu.getByRole('link', { name: 'Équipe et droits' })).toHaveCount(0);

  // Le titulaire retrouve le poste dans « Équipe et droits ».
  await page.getByRole('button', { name: 'Se déconnecter' }).click();
  await page.goto('/connexion');
  await page.getByRole('tab', { name: 'E-mail' }).click();
  await page.getByLabel('E-mail').fill('owner@demo.test');
  await page.getByLabel('Mot de passe').fill(DEMO_PW);
  await page.getByRole('button', { name: 'Se connecter' }).click();
  await menu.getByRole('link', { name: 'Équipe et droits' }).click();
  const stations = page.getByRole('region', { name: 'Postes reconnus' });
  await expect(stations.getByText('Poste de caisse').first()).toBeVisible();
});
