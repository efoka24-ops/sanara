import { expect, test } from '@playwright/test';
import { apiAs, loginAs } from './helpers';

const stamp = Date.now().toString(36);

/** US17 : dossier patient, ordonnance, délivrance à la caisse avec alerte d'allergie, registre des stupéfiants. */
test('US17 : ordonnance délivrée à la caisse, allergie acquittée, stupéfiant inscrit au registre', async ({
  page,
  request,
}) => {
  test.setTimeout(120_000);
  const owner = await apiAs(request, 'owner@demo.test');
  const make = async (name: string, status: string, dci: string) => {
    const p = await owner<{ id: string }>('POST', '/app/products', {
      name,
      dci,
      regulatory_status: status,
      sale_price: 1000,
      purchase_price: 500,
      vat_bp: 0,
    });
    await owner('POST', '/app/stock/receipts', {
      product_id: p.id,
      lot_number: `L-${stamp}-${dci}`,
      expiry: '2030-01-01',
      quantity: 20,
      unit_cost: 500,
    });
  };
  const morphine = `Morphine ${stamp}`;
  const amox = `Amoxicilline ${stamp}`;
  await make(morphine, 'narcotic', 'morphine');
  await make(amox, 'free', 'amoxicilline');

  await loginAs(page, 'pharmacist@demo.test');
  // Caisse ouverte d'abord : la délivrance y arrive directement.
  await page.getByRole('navigation').getByRole('link', { name: 'Caisse' }).click();
  const station = page.getByLabel('Nom du poste');
  await expect(station.or(page.getByLabel('Scanner ou chercher un produit (F1)'))).toBeVisible();
  if (await station.isVisible()) {
    await station.fill('Ordonnances');
    await page.getByRole('button', { name: 'Ouvrir la caisse' }).click();
  }

  await page.getByRole('navigation').getByRole('link', { name: 'Patients', exact: true }).click();
  await page.getByRole('button', { name: '+ Nouveau patient' }).click();
  const dialog = page.getByRole('dialog');
  await dialog.getByLabel('Prénom').fill('Awa');
  await dialog.getByLabel('Nom', { exact: true }).fill(`Bello ${stamp}`);
  await dialog.getByLabel(/^Allergies/).fill('pénicillines');
  await dialog.getByLabel(/Le patient accepte/).check();
  await dialog.getByRole('button', { name: 'Enregistrer' }).click();
  const fiche = page.getByRole('region', { name: `Awa Bello ${stamp}` });
  await expect(fiche.getByText('pénicillines')).toBeVisible();

  await fiche.getByRole('button', { name: '+ Ordonnance' }).click();
  await dialog.getByLabel('Prescripteur', { exact: true }).fill('Dr Tagne');
  for (const [name, qty] of [
    [morphine, '4'],
    [amox, '1'],
  ] as const) {
    await dialog.getByLabel('Ajouter un produit').fill(name);
    await dialog
      .getByRole('button', { name: new RegExp(name) })
      .first()
      .click();
    await dialog.getByLabel('Quantité').last().fill(qty);
  }
  await dialog.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(fiche.getByText(/À délivrer/)).toBeVisible();

  await fiche.getByRole('link', { name: 'Délivrer à la caisse' }).click();
  await expect(
    page.getByText(new RegExp(`Ordonnance ORD-\\d{4}-\\d{5} · Awa Bello ${stamp}`)),
  ).toBeVisible();
  await expect(page.getByLabel(`Qté ${morphine}`)).toHaveValue('4');
  await page.keyboard.press('F9');
  await page
    .getByRole('dialog', { name: 'Règlement' })
    .getByRole('button', { name: 'Valider la vente' })
    .click();
  const alert = page.getByRole('dialog', { name: 'Alerte allergie' });
  await expect(alert).toContainText(amox);
  await expect(alert).toContainText('pénicillines');
  await alert.getByRole('button', { name: 'Vérifié avec le patient : continuer' }).click();
  await expect(page.getByText(/Vente enregistrée/)).toBeVisible();
  await page.getByRole('button', { name: 'Fermer' }).click();

  await page.getByRole('navigation').getByRole('link', { name: 'Patients', exact: true }).click();
  await page.getByRole('tab', { name: 'Registre des stupéfiants' }).click();
  const row = page.getByRole('row', { name: new RegExp(morphine) });
  await expect(row).toContainText(`Awa Bello ${stamp}`);
  await expect(row).toContainText('Dr Tagne');

  // La caisse est refermée pour les autres scénarios.
  const pharma = await apiAs(request, 'pharmacist@demo.test');
  const { session } = await pharma<{ session: { id: string } | null }>('GET', '/app/cash/current');
  if (session)
    await pharma('POST', `/app/cash/sessions/${session.id}/close`, {
      counts: [],
      reason: 'Fin du test',
    });
});
