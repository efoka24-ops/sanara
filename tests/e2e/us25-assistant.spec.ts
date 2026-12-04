import { expect, test } from '@playwright/test';
import { apiAs, loginAs } from './helpers';

const PDF = Buffer.from('%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF');
const stamp = Date.now().toString(36);

test.afterEach(async ({ request }) => {
  const owner = await apiAs(request, 'owner@demo.test');
  await owner('PUT', '/app/assistant/autonomy/level', { level: 1, confirm: false });
});

test('US25 : le titulaire change de niveau, l’adjoint et le caissier ont des droits restreints', async ({
  page,
  request,
}) => {
  await loginAs(page, 'owner@demo.test');
  await page.getByRole('link', { name: 'Assistant' }).click();
  await expect(
    page.getByRole('heading', { name: 'Assistant de lecture des ordonnances' }),
  ).toBeVisible();

  // Monter au niveau 3 exige une confirmation explicite.
  await page.getByRole('button', { name: 'Passer au niveau 3' }).click();
  await expect(page.getByRole('heading', { name: 'Passer au niveau 3 ?' })).toBeVisible();
  await page.getByRole('button', { name: 'Je confirme le niveau 3' }).click();
  await expect(page.getByText('Niveau 3 enregistré.')).toBeVisible();
  await expect(page.getByText('Niveau actuel')).toBeVisible();
  await expect(page.getByText(/N3 ·/).locator('..').getByText('Niveau actuel')).toBeVisible();

  // L'historique garde la trace du changement.
  await expect(page.getByRole('heading', { name: 'Historique' })).toBeVisible();
  await expect(page.getByText(/N1 → N3/)).toBeVisible();

  // Redescendre ne demande pas de confirmation.
  await page.getByRole('button', { name: 'Revenir au niveau 1' }).click();
  await expect(page.getByText('Niveau 1 enregistré.')).toBeVisible();
  await expect(page.getByText(/N3 → N1/)).toBeVisible();

  await page.context().clearCookies();
  await page.goto('/connexion');

  // L'adjoint voit la page, sans les boutons de niveau ni les règles.
  await loginAs(page, 'pharmacist@demo.test');
  await page.getByRole('link', { name: 'Assistant' }).click();
  await expect(
    page.getByRole('heading', { name: 'Assistant de lecture des ordonnances' }),
  ).toBeVisible();
  await expect(page.getByRole('button', { name: /Passer au niveau/ })).toHaveCount(0);
  await expect(page.getByRole('heading', { name: 'Réglages' })).toHaveCount(0);

  await page.context().clearCookies();
  await page.goto('/connexion');

  // Le caissier n'a pas le menu « Assistant ».
  await loginAs(page, 'cashier@demo.test');
  await expect(page.getByRole('link', { name: 'Assistant' })).toHaveCount(0);

  // Remet le niveau à 1 pour l'autre test de ce fichier (afterEach ne joue qu'après le test en cours).
  const owner = await apiAs(request, 'owner@demo.test');
  await owner('PUT', '/app/assistant/autonomy/level', { level: 1, confirm: false });
});

test('US25 : un devis automatique de niveau 3 est signalé à la pharmacie et au patient', async ({
  page,
  request,
}) => {
  const name = `Paracétamol 500 mg ${stamp}`;
  const owner = await apiAs(request, 'owner@demo.test');
  await owner('PUT', '/app/visibility', { visible: true });
  const product = await owner<{ id: string }>('POST', '/app/products', {
    name,
    regulatory_status: 'free',
    sale_price: 1000,
    purchase_price: 600,
    vat_bp: 0,
  });
  await owner('POST', '/app/stock/receipts', {
    product_id: product.id,
    lot_number: `AQ-${stamp}`,
    expiry: '2031-06-30',
    quantity: 10,
    unit_cost: 600,
  });
  await owner('PUT', '/app/assistant/autonomy/level', { level: 3, confirm: true });

  const found = await (
    await request.get('http://127.0.0.1:8081/public/pharmacies?q=d%C3%A9mo')
  ).json();
  const pharmacy = found.items[0].id as string;

  await page.goto(`/pharmacies/${pharmacy}`);
  await page.getByRole('link', { name: 'Envoyer mon ordonnance' }).click();
  await page.locator('input[type=file]').setInputFiles({
    name: 'ordonnance.pdf',
    mimeType: 'application/pdf',
    buffer: PDF,
  });
  await expect(page.getByText(/ordonnance\.pdf/)).toBeVisible();
  await page.getByLabel('Votre prénom').fill('Biloa');
  await page.getByLabel('Votre téléphone').fill('+237 690 44 55 66');
  await page.getByLabel(/J’accepte que mon ordonnance/).check();
  await page.getByRole('button', { name: 'Envoyer au pharmacien' }).click();
  await expect(page).toHaveURL(/\/suivi\/[0-9A-F]{40}$/);
  const trackCode = page.url().split('/suivi/')[1];

  const items = await owner<{ items: { id: string; number: string; first_name: string }[] }>(
    'GET',
    '/app/requests',
  );
  const request_ = items.items.find((r) => r.first_name === 'Biloa');
  expect(request_).toBeTruthy();
  if (!request_) throw new Error('demande introuvable');

  const result = await owner<{ mode: string }>('POST', `/app/requests/${request_.id}/auto-quote`, {
    lines: [{ product_id: product.id, quantity: 1, read_text: name, read_confidence: 95 }],
    anomalies: [],
  });
  expect(result.mode).toBe('auto');

  await page.context().clearCookies();
  await loginAs(page, 'owner@demo.test');
  await page.getByRole('link', { name: 'Demandes patients' }).click();
  await page.getByRole('link', { name: request_.number }).click();
  await expect(page.getByText('Devis automatique · niveau 3')).toBeVisible();

  await page.context().clearCookies();
  await page.goto(`/suivi/${trackCode}`);
  await expect(
    page.getByText(
      'Devis préparé automatiquement par l’assistant de la pharmacie. Le pharmacien vérifie votre commande au retrait.',
    ),
  ).toBeVisible();

  await owner('PUT', '/app/assistant/autonomy/level', { level: 1, confirm: false });
});
