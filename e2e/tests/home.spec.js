// @ts-check
const { test, expect } = require('@playwright/test');

test.describe('Home page', () => {
  test('presents germ and leads to the administration', async ({ page }) => {
    await page.goto('/fr');
    await expect(page.locator('h1')).toHaveText('Le planning des services de l’église');
    // The organisation's name comes from the privacy settings.
    await expect(page.locator('.o-kicker', { hasText: 'Association Exemple' })).toBeVisible();
    const admin = page.getByRole('link', { name: 'Admin' });
    await expect(admin).toHaveAttribute('href', '/fr/planning');
    await expect(admin.locator('svg')).toBeVisible();
    await expect(page.locator('footer')).toContainText('Édité par Association Exemple');
  });

  test('the language choice opens, closes and changes the language', async ({ page }) => {
    await page.goto('/fr');
    const entry = page.locator('.g-languages');
    // ALPS's "Language" link, which opens its submenu.
    const button = entry.getByRole('link', { name: 'Langue', exact: true });
    const english = entry.getByRole('link', { name: 'English' });

    await expect(button).toHaveAttribute('aria-expanded', 'false');
    await button.click();
    await expect(button).toHaveAttribute('aria-expanded', 'true');
    await expect(english).toBeVisible();
    await expect(entry.getByRole('link', { name: 'Français' })).toHaveAttribute('aria-current', 'true');

    await page.keyboard.press('Escape');
    await expect(button).toHaveAttribute('aria-expanded', 'false');
    await expect(button).toBeFocused();

    await button.click();
    await english.click();
    // The same page, at its English address.
    await expect(page).toHaveURL('/en');
    await expect(page.locator('html')).toHaveAttribute('lang', 'en');
    await expect(page.locator('h1')).toHaveText('The church service schedule');
    await expect(page.getByRole('link', { name: 'Admin' })).toBeVisible();

    // The choice is kept from one page to the next; an old French address leads to the English page.
    await page.goto('/fr/confidentialite');
    await expect(page).toHaveURL('/en/privacy');
    await expect(page.locator('html')).toHaveAttribute('lang', 'en');
  });

  test('the demo plays the steps, in the page language', async ({ page }) => {
    // The demo takes reading time: the message arrives in a few seconds, the page opens at around 20 s.
    test.setTimeout(90_000);
    await page.goto('/fr/langue/de');
    await page.goto('/#journey');
    const steps = page.locator('#journey .g-steps__button');
    await expect(steps).toHaveCount(6);

    // Step 2: the availability link arrives in the thread, in German.
    await steps.nth(1).click();
    // The demo only plays with the phone visible: on a small screen, the steps are below.
    await page.locator('.g-phone').first().scrollIntoViewIfNeeded();
    // The step being played is marked on its list item.
    await expect(page.locator('#journey .g-steps > li').nth(1)).toHaveAttribute('aria-current', 'step');
    await expect(page.locator('.g-phone__thread')).toContainText('Hallo Camille', { timeout: 20_000 });
    // Then the page opens: the German screenshot.
    await expect(page.locator('.g-phone__view img')).toHaveAttribute('src', /\/images\/demo\/de\/availability/, { timeout: 45_000 });

    // Pause, then play.
    const pause = page.getByRole('button', { name: 'Pause' });
    await pause.click();
    await expect(page.getByRole('button', { name: 'Abspielen' })).toBeVisible();
  });

  test('a person asks to receive the messages', async ({ page }) => {
    require('../data').prepare();
    await page.goto('/fr');
    await page.getByRole('link', { name: 'Recevoir les messages du planning' }).first().click();
    await expect(page).toHaveURL(/#rejoindre$/);

    const form = page.locator('#rejoindre form');
    await form.getByLabel('Ton prénom').fill('Maëlle');
    await form.getByLabel('Ton nom de famille').fill('Exemple');
    await form.getByLabel('Ton e-mail').fill('maelle@example.org');
    await form.getByRole('button', { name: 'Envoyer ma demande' }).click();

    await expect(page.locator('#thanks')).toContainText('Merci, ta demande est enregistrée');
  });

  test('an incomplete request is refused, with the error message', async ({ page }) => {
    await page.goto('/#rejoindre');
    const form = page.locator('#rejoindre form');
    await form.getByLabel('Ton prénom').fill('Maëlle');
    await form.getByLabel('Ton nom de famille').fill('Exemple');
    await form.getByLabel('Ton e-mail').fill('pas-une-adresse@');
    // The browser's validation is bypassed to see the server's answer.
    await form.evaluate((f) => f.setAttribute('novalidate', ''));
    await form.getByRole('button', { name: 'Envoyer ma demande' }).click();
    await expect(page.locator('#rejoindre [role=alert]')).toBeVisible();
    await expect(form.getByLabel('Ton prénom')).toHaveValue('Maëlle');
  });
});

test('the privacy policy gives the coordinator’s contact details', async ({ page }) => {
  await page.goto('/fr');
  await page.locator('footer').getByRole('link', { name: 'Politique de confidentialité' }).click();
  await expect(page).toHaveURL('/fr/confidentialite');
  const article = page.locator('article');
  await expect(article).toContainText('Association Exemple');
  await expect(article).toContainText('contact@example.org');
  await expect(page.locator('#google')).toBeVisible();
});

test('the legal notice gives the publisher, the publication and the host', async ({ page }) => {
  await page.goto('/fr');
  await page.locator('footer').getByRole('link', { name: 'Mentions légales' }).click();
  await expect(page).toHaveURL('/fr/mentions-legales');
  const article = page.locator('article');
  await expect(article).toContainText('Association Exemple');
  await expect(article).toContainText('Dominique Exemple');
  await expect(article).toContainText('Hébergeur Exemple');
  await article.getByRole('link', { name: 'politique de confidentialité' }).click();
  await expect(page).toHaveURL('/fr/confidentialite');
});
