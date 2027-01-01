// @ts-check
const { test, expect } = require('@playwright/test');
const { prepare } = require('../data');

// The pages a person on the schedule opens through their personal links, without an account.
let tokens;
test.beforeEach(() => {
  tokens = prepare();
});

test('settings: choose WhatsApp', async ({ page }) => {
  await page.goto('/fr/inscription/' + tokens.signup);
  await expect(page.locator('h1')).toHaveText('Tes messages du planning');

  await page.locator('input[value=whatsapp]').check();
  await page.getByLabel('Numéro de téléphone').fill('06 00 00 00 01');
  await page.getByLabel('J’accepte de recevoir les messages du planning par WhatsApp').check();
  await page.getByRole('button', { name: 'Enregistrer mes choix' }).click();

  await expect(page.locator('#thanks')).toContainText('Tu recevras les messages par WhatsApp');
});

test('settings: WhatsApp without consent is refused', async ({ page }) => {
  await page.goto('/fr/inscription/' + tokens.signup);
  await page.locator('input[value=whatsapp]').check();
  await page.getByLabel('Numéro de téléphone').fill('06 00 00 00 01');
  await page.getByRole('button', { name: 'Enregistrer mes choix' }).click();
  await expect(page.locator('[role=alert]').first()).toContainText('coche la case');
});

test('availability: tell one’s Saturdays', async ({ page }) => {
  await page.goto('/fr/disponibilites/' + tokens.availability);
  await expect(page.locator('h1')).toHaveText('Tes disponibilités');
  const saturdays = page.locator('[data-saturday]');
  expect(await saturdays.count()).toBeGreaterThan(10);

  await saturdays.nth(2).locator('input[value=non]').check();
  await saturdays.nth(3).locator('input[value=peut_etre]').check();
  await page.getByRole('button', { name: 'Enregistrer' }).click();

  await expect(page.locator('#thanks')).toContainText('C’est enregistré, merci');
  await expect(page.locator('[data-saturday]').nth(2).locator('input[value=non]')).toBeChecked();
  await expect(page.locator('[data-saturday]').nth(3).locator('input[value=peut_etre]')).toBeChecked();
});

test('my services: say one is unavailable', async ({ page }) => {
  await page.goto('/fr/mes-services/' + tokens.services);
  await expect(page.locator('h1')).toHaveText('Tes prochains services');
  const services = page.locator('[data-service]');
  await expect(services).toHaveCount(2);

  await services.nth(1).getByRole('button', { name: 'Je ne peux pas' }).click();
  await expect(page.locator('#thanks')).toContainText('ta place est libérée');
});

test('an unknown personal link leads to an error page', async ({ page }) => {
  const response = await page.goto('/fr/mes-services/lien-qui-n-existe-pas');
  expect(response?.status()).toBe(404);
});

test('personal pages follow the chosen language', async ({ page }) => {
  await page.goto('/fr/langue/es');
  await page.goto('/fr/disponibilites/' + tokens.availability);
  await expect(page.locator('html')).toHaveAttribute('lang', 'es');
  await expect(page.locator('h1')).not.toHaveText('Tes disponibilités');
  // The quarter is written in Spanish.
  await expect(page.locator('main')).not.toContainText(/janvier|avril|juillet|octobre/);
});
