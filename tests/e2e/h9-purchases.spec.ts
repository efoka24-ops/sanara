import { expect, test } from '@playwright/test';
import { apiAs, loginAs } from './helpers';

const stamp = Date.now().toString(36);

/** US15, US16 (H9) : fournisseur, suggestion, bon de commande, réception avec lot, facture et dette. */
test('H9 : de la suggestion à la réception, puis la facture et l’échéancier', async ({
  page,
  request,
}) => {
  const name = `Ibuprofène ${stamp}`;
  const supplier = `Grossiste ${stamp}`;
  const owner = await apiAs(request, 'owner@demo.test');
  await owner('POST', '/app/products', {
    name,
    regulatory_status: 'free',
    sale_price: 1200,
    purchase_price: 700,
    vat_bp: 0,
    min_stock: 30,
  });

  await loginAs(page, 'storekeeper@demo.test');
  await page.getByRole('navigation').getByRole('link', { name: 'Achats' }).click();
  await page.getByRole('tab', { name: 'Fournisseurs', exact: true }).click();
  await page.getByRole('button', { name: '+ Fournisseur' }).click();
  await page.getByRole('dialog').getByLabel('Nom du fournisseur').fill(supplier);
  await page.getByRole('dialog').getByLabel('Délai de paiement (jours)').fill('15');
  await page.getByRole('dialog').getByRole('button', { name: 'Enregistrer' }).click();
  await expect(page.getByRole('row', { name: new RegExp(supplier) })).toContainText('15 jours');

  // Suggestion : le fournisseur habituel se choisit dans la liste, puis le brouillon est créé.
  await page.getByRole('tab', { name: /^Suggestions/ }).click();
  const row = page.getByRole('row', { name: new RegExp(name) });
  await expect(row).toContainText('+30');
  await row.getByLabel(`Fournisseur habituel de ${name}`).selectOption({ label: supplier });
  await expect(row.getByLabel(`Fournisseur habituel de ${name}`)).toHaveValue(/\w+/);
  await page.getByRole('button', { name: 'Créer les bons de commande' }).click();

  const order = page.getByRole('row', { name: new RegExp(supplier) }).first();
  await expect(order).toContainText('Brouillon');
  await order.getByRole('button', { name: 'Marquer envoyé' }).click();
  await expect(order).toContainText('Envoyé');
  await order.getByRole('button', { name: 'Réceptionner' }).click();

  const dialog = page.getByRole('dialog');
  await dialog.getByLabel('Bon de livraison').fill(`BL-${stamp}`);
  await dialog.getByLabel('Quantité').fill('20');
  await dialog.getByLabel('Lot').fill(`L-${stamp}`);
  const soon = new Date(Date.now() + 60 * 86_400_000).toISOString().slice(0, 10);
  await dialog.getByLabel('Péremption').fill(soon);
  await dialog.getByRole('button', { name: 'Valider la réception' }).click();
  await expect(
    page.getByText(new RegExp(`Péremption courte : ${name}, lot L-${stamp}`)),
  ).toBeVisible();
  await expect(order).toContainText('Reliquat ouvert');
  await expect(order).toContainText('20 / 30');

  // Facture avec écart, puis échéancier.
  await page.getByRole('tab', { name: 'Réceptions' }).click();
  const receipt = page.getByRole('row', { name: new RegExp(`BL-${stamp}`) });
  await receipt.getByRole('button', { name: 'Saisir la facture' }).click();
  await dialog.getByLabel('N° de facture').fill(`FA-${stamp}`);
  await dialog.getByLabel('Montant de la facture').fill('14500');
  await expect(dialog.getByText(/Écart avec la réception : 500/)).toBeVisible();
  await dialog.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(receipt).toContainText(/écart 500/);
  await page.getByRole('tab', { name: /^Dettes/ }).click();
  const debt = page.getByRole('row', { name: new RegExp(`FA-${stamp}`) });
  await expect(debt).toContainText('dans 15 j');
  await debt.getByRole('button', { name: 'Marquer payée' }).click();
  await expect(debt).toHaveCount(0);
});
