// @ts-check
const { test, expect } = require('@playwright/test');
const { preparer } = require('../donnees');

// Les pages qu'une personne au planning ouvre par ses liens personnels, sans compte.
let jetons;
test.beforeEach(() => {
  jetons = preparer();
});

test('les réglages : choisir WhatsApp', async ({ page }) => {
  await page.goto('/inscription/' + jetons.inscription);
  await expect(page.locator('h1')).toHaveText('Tes messages du planning');

  await page.locator('input[value=whatsapp]').check();
  await page.getByLabel('Numéro de téléphone').fill('06 00 00 00 01');
  await page.getByLabel('J’accepte de recevoir les messages du planning par WhatsApp').check();
  await page.getByRole('button', { name: 'Enregistrer mes choix' }).click();

  await expect(page.locator('#merci')).toContainText('Tu recevras les messages par WhatsApp');
});

test('les réglages : WhatsApp sans accord est refusé', async ({ page }) => {
  await page.goto('/inscription/' + jetons.inscription);
  await page.locator('input[value=whatsapp]').check();
  await page.getByLabel('Numéro de téléphone').fill('06 00 00 00 01');
  await page.getByRole('button', { name: 'Enregistrer mes choix' }).click();
  await expect(page.locator('[role=alert]').first()).toContainText('coche la case');
});

test('les disponibilités : dire ses samedis', async ({ page }) => {
  await page.goto('/disponibilites/' + jetons.disponibilites);
  await expect(page.locator('h1')).toHaveText('Tes disponibilités');
  const samedis = page.locator('[data-samedi]');
  expect(await samedis.count()).toBeGreaterThan(10);

  await samedis.nth(2).locator('input[value=non]').check();
  await samedis.nth(3).locator('input[value=peut_etre]').check();
  await page.getByRole('button', { name: 'Enregistrer' }).click();

  await expect(page.locator('#merci')).toContainText('C’est enregistré, merci');
  await expect(page.locator('[data-samedi]').nth(2).locator('input[value=non]')).toBeChecked();
  await expect(page.locator('[data-samedi]').nth(3).locator('input[value=peut_etre]')).toBeChecked();
});

test('mes services : se dire indisponible', async ({ page }) => {
  await page.goto('/mes-services/' + jetons.services);
  await expect(page.locator('h1')).toHaveText('Tes prochains services');
  const services = page.locator('[data-service]');
  await expect(services).toHaveCount(2);

  await services.nth(1).getByRole('button', { name: 'Je ne peux pas' }).click();
  await expect(page.locator('#merci')).toContainText('ta place est libérée');
});

test('un lien personnel inconnu mène à une page d’erreur', async ({ page }) => {
  const reponse = await page.goto('/mes-services/lien-qui-n-existe-pas');
  expect(reponse?.status()).toBe(404);
});

test('les pages personnelles suivent la langue choisie', async ({ page }) => {
  await page.goto('/langue/es');
  await page.goto('/disponibilites/' + jetons.disponibilites);
  await expect(page.locator('html')).toHaveAttribute('lang', 'es');
  await expect(page.locator('h1')).not.toHaveText('Tes disponibilités');
  // Le trimestre est écrit en espagnol.
  await expect(page.locator('main')).not.toContainText(/janvier|avril|juillet|octobre/);
});
