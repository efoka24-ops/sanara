import { expect, test } from '@playwright/test';
import { apiAs, loginAs } from './helpers';

const stamp = Date.now().toString(36);

/** US30 (C5) : rapports de ventes avec marge, regroupements, export Excel et impression. */
test('C5 : le titulaire suit ses ventes et sa marge, exporte et imprime', async ({
  page,
  request,
}) => {
  const name = `Rapport ${stamp}`;
  const owner = await apiAs(request, 'owner@demo.test');
  const p = await owner<{ id: string }>('POST', '/app/products', {
    name,
    regulatory_status: 'free',
    sale_price: 1000,
    purchase_price: 600,
    vat_bp: 0,
  });
  await owner('POST', '/app/stock/receipts', {
    product_id: p.id,
    lot_number: `R-${stamp}`,
    expiry: '2030-01-01',
    quantity: 10,
    unit_cost: 600,
  });
  const { session } = await owner<{ session: { id: string } | null }>('GET', '/app/cash/current');
  if (!session) await owner('POST', '/app/cash/open', { station: 'RAP', opening_float: 0 });
  await owner('POST', '/app/sales', {
    lines: [{ product_id: p.id, qty: 3 }],
    payments: [{ method: 'cash', amount: 3000 }],
  });

  await loginAs(page, 'owner@demo.test');
  await page.getByRole('navigation').getByRole('link', { name: 'Rapports' }).click();
  await expect(page.getByRole('region', { name: 'Totaux de la période' })).toContainText(
    'Taux de marge',
  );
  await page.getByRole('tab', { name: 'Par produit' }).click();
  const row = page
    .getByRole('table')
    .first()
    .getByRole('row', { name: new RegExp(name) });
  await expect(row).toContainText('3 000 FCFA');
  await expect(row).toContainText('1 200 FCFA');
  await expect(row).toContainText('40 %');

  const download = page.waitForEvent('download');
  await page.getByRole('button', { name: 'Exporter (Excel)' }).click();
  expect((await download).suggestedFilename()).toMatch(/^ventes-.*\.csv$/);
  await page.getByRole('button', { name: 'Imprimer ou PDF' }).click();
  await expect(
    page.frameLocator('iframe[title="Imprimer ou PDF"]').getByText('Ventes par produit'),
  ).toBeVisible();

  // La caisse ouverte pour le test est refermée.
  const cur = await owner<{ session: { id: string } | null }>('GET', '/app/cash/current');
  if (cur.session)
    await owner('POST', `/app/cash/sessions/${cur.session.id}/close`, {
      counts: [{ denomination: 1, qty: 3000 }],
      reason: 'Fin du test',
    });
});
