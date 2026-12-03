import { expect, test, type Page } from '@playwright/test';
import { E2E } from '../../playwright.config';
import { mailFor, PDF, submitApplication } from './helpers';

async function adminOpens(page: Page, number: string) {
  await page.goto('/connexion');
  await page.getByLabel('E-mail').fill(E2E.admin.email);
  await page.getByLabel('Mot de passe').fill(E2E.admin.password);
  await page.getByRole('button', { name: 'Se connecter' }).click();
  await expect(page.getByRole('heading', { name: 'Tableau de bord' })).toBeVisible();
  await page.getByRole('link', { name: 'Demandes d’accès' }).click();
  await page
    .getByRole('row', { name: new RegExp(number) })
    .getByRole('link', { name: /Examiner/ })
    .click();
}

/** T282 (B2) : complément demandé, document renvoyé depuis le suivi, puis rejet avec un motif prédéfini. */
test('B2 : demande de complément, renvoi par le demandeur, rejet motivé', async ({
  page,
  request,
}) => {
  const number = await submitApplication(page, 'b2');
  await adminOpens(page, number);
  await page.getByRole('button', { name: 'Demander un complément' }).click();
  await page.getByLabel('Carte de l’Ordre des pharmaciens').check();
  await page
    .getByLabel('Message au demandeur')
    .fill('La carte est illisible : envoyez une photo nette.');
  await page.getByRole('button', { name: 'Demander un complément' }).last().click();
  await expect(page.getByText('Décision enregistrée.')).toBeVisible();

  // Le demandeur suit le lien de l'e-mail et renvoie le document.
  const mail = await mailFor(request, 'owner-b2@e2e.test', /document est à renvoyer/);
  const link = mail.text.match(/http:\/\/127\.0\.0\.1:5173\/inscription\/suivi\/\w+/)?.[0];
  expect(link, 'lien de suivi dans l’e-mail').toBeTruthy();
  await page.goto(link!);
  await expect(
    page.getByText('Complément demandé : renvoyez le document ci-dessous'),
  ).toBeVisible();
  await expect(page.getByText('La carte est illisible : envoyez une photo nette.')).toBeVisible();
  await page
    .locator('input[type=file]')
    .setInputFiles({ name: 'carte.pdf', mimeType: 'application/pdf', buffer: PDF });
  await expect(page.getByText('Document reçu, merci.', { exact: false })).toBeVisible();
  await expect(page.getByText('Demande reçue, vérification en cours')).toBeVisible();

  // Le super admin rejette avec un motif de la liste ; le demandeur peut refaire une demande.
  await adminOpens(page, number);
  await page.getByRole('button', { name: 'Rejeter avec motif' }).click();
  await expect(page.getByRole('button', { name: 'Rejeter avec motif' }).last()).toBeDisabled();
  await page.getByLabel('Motif').selectOption({ label: 'Agrément expiré ou invalide' });
  await page.getByLabel('Autoriser une nouvelle demande').check();
  await page.getByRole('button', { name: 'Rejeter avec motif' }).last().click();
  await expect(page.getByText('Décision enregistrée.')).toBeVisible();
  const rejected = await mailFor(request, 'owner-b2@e2e.test', /Votre demande d'accès Sanara/);
  expect(rejected.text).toContain('Agrément expiré ou invalide');
  await page.goto(link!);
  await expect(page.getByText('Demande rejetée')).toBeVisible();
  await expect(
    page.getByRole('link', { name: 'Vous pouvez déposer une nouvelle demande.' }),
  ).toBeVisible();
});
