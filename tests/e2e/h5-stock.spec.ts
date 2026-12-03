import { expect, test } from '@playwright/test';
import { apiAs, loginAs } from './helpers';

const stamp = Date.now().toString(36);

/** T304 : stock H5 (indicateurs, filtres, import du stock de départ) et journal des mouvements H8. */
test('H5-H8 : indicateurs, import du stock de départ, filtre et journal des mouvements', async ({
  page,
  request,
}) => {
  const name = `Sérum physiologique ${stamp}`;
  const owner = await apiAs(request, 'owner@demo.test');
  await owner('POST', '/app/products', {
    name,
    regulatory_status: 'free',
    sale_price: 250,
    purchase_price: 120,
    vat_bp: 0,
    min_stock: 5,
  });
  await loginAs(page, 'owner@demo.test');
  await page.getByRole('navigation').getByRole('link', { name: 'Stock' }).click();
  const kpis = page.getByRole('region', { name: 'Indicateurs du stock' });
  await expect(kpis.getByText('Valeur du stock')).toBeVisible();

  const soon = new Date(Date.now() + 40 * 86_400_000).toISOString().slice(0, 10);
  await page.locator('input[type=file][accept=".csv,text/csv"]').setInputFiles({
    name: 'stock-initial.csv',
    mimeType: 'text/csv',
    buffer: Buffer.from(
      `produit;lot;peremption;quantite;prix_achat\n${name};S-${stamp};${soon};30;120\nInconnu;X;2030-01-01;1;1\n`,
    ),
  });
  await expect(
    page.getByText(/1 lignes entrées en stock, 1 refusées · ligne 3 : produit inconnu/),
  ).toBeVisible();

  await page.getByRole('button', { name: 'Péremption proche' }).click();
  await expect(page.getByRole('button', { name })).toBeVisible();
  await page.getByRole('button', { name: 'Quarantaine' }).click();
  await expect(page.getByRole('button', { name })).toHaveCount(0);

  await page.getByRole('tab', { name: 'Mouvements' }).click();
  const row = page.getByRole('row', { name: new RegExp(`S-${stamp}`) });
  await expect(row).toContainText('Entrée · achat');
  await expect(row).toContainText('Stock de départ');
  await expect(row).toContainText('+30');
  const download = page.waitForEvent('download');
  await page.getByRole('button', { name: 'Exporter (CSV)' }).click();
  expect((await download).suggestedFilename()).toMatch(/^mouvements-\d{4}-\d{2}-\d{2}\.csv$/);
});
