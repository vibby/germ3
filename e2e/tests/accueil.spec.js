// @ts-check
const { test, expect } = require('@playwright/test');

test.describe('Page d’accueil', () => {
  test('présente germ et mène à l’administration', async ({ page }) => {
    await page.goto('/');
    await expect(page.locator('h1')).toHaveText('Le planning des services de l’église');
    // Le nom de l'organisation vient des paramètres de confidentialité.
    await expect(page.locator('.o-kicker', { hasText: 'Association Exemple' })).toBeVisible();
    const admin = page.getByRole('link', { name: 'Admin' });
    await expect(admin).toHaveAttribute('href', '/planning');
    await expect(admin.locator('svg')).toBeVisible();
    await expect(page.locator('footer')).toContainText('Édité par Association Exemple');
  });

  test('le choix de langue s’ouvre, se ferme et change la langue', async ({ page }) => {
    await page.goto('/');
    const entree = page.locator('.g-languages');
    // Le lien « Langue » d'ALPS, qui ouvre son sous-menu.
    const bouton = entree.getByRole('link', { name: 'Langue', exact: true });
    const anglais = entree.getByRole('link', { name: 'English' });

    await expect(bouton).toHaveAttribute('aria-expanded', 'false');
    await bouton.click();
    await expect(bouton).toHaveAttribute('aria-expanded', 'true');
    await expect(anglais).toBeVisible();
    await expect(entree.getByRole('link', { name: 'Français' })).toHaveAttribute('aria-current', 'true');

    await page.keyboard.press('Escape');
    await expect(bouton).toHaveAttribute('aria-expanded', 'false');
    await expect(bouton).toBeFocused();

    await bouton.click();
    await anglais.click();
    // La même page, à son adresse en anglais.
    await expect(page).toHaveURL('/en');
    await expect(page.locator('html')).toHaveAttribute('lang', 'en');
    await expect(page.locator('h1')).toHaveText('The church service schedule');
    await expect(page.getByRole('link', { name: 'Admin' })).toBeVisible();

    // Le choix est gardé d'une page à l'autre ; une ancienne adresse française mène à la page en anglais.
    await page.goto('/confidentialite');
    await expect(page).toHaveURL('/en/privacy');
    await expect(page.locator('html')).toHaveAttribute('lang', 'en');
  });

  test('la démonstration joue les étapes, dans la langue de la page', async ({ page }) => {
    // La démo prend le temps de la lecture : le message arrive en quelques secondes, la page s'ouvre vers 20 s.
    test.setTimeout(90_000);
    await page.goto('/langue/de');
    await page.goto('/#parcours');
    const etapes = page.locator('#parcours .g-steps__button');
    await expect(etapes).toHaveCount(6);

    // Étape 2 : le lien des disponibilités arrive dans le fil, en allemand.
    await etapes.nth(1).click();
    // La démo ne joue que téléphone visible : sur un petit écran, les étapes sont dessous.
    await page.locator('.g-phone').first().scrollIntoViewIfNeeded();
    // L'étape jouée est marquée sur son élément de liste.
    await expect(page.locator('#parcours .g-steps > li').nth(1)).toHaveAttribute('aria-current', 'step');
    await expect(page.locator('.g-phone__thread')).toContainText('Hallo Camille', { timeout: 20_000 });
    // Puis la page s'ouvre : la capture allemande.
    await expect(page.locator('.g-phone__view img')).toHaveAttribute('src', /\/images\/demo\/de\/dispos/, { timeout: 45_000 });

    // Pause, puis lecture.
    const pause = page.getByRole('button', { name: 'Pause' });
    await pause.click();
    await expect(page.getByRole('button', { name: 'Abspielen' })).toBeVisible();
  });

  test('une personne demande à recevoir les messages', async ({ page }) => {
    require('../donnees').preparer();
    await page.goto('/');
    await page.getByRole('link', { name: 'Recevoir les messages du planning' }).first().click();
    await expect(page).toHaveURL(/#rejoindre$/);

    const formulaire = page.locator('#rejoindre form');
    await formulaire.getByLabel('Ton prénom').fill('Maëlle');
    await formulaire.getByLabel('Ton nom de famille').fill('Exemple');
    await formulaire.getByLabel('Ton e-mail').fill('maelle@example.org');
    await formulaire.getByRole('button', { name: 'Envoyer ma demande' }).click();

    await expect(page.locator('#merci')).toContainText('Merci, ta demande est enregistrée');
  });

  test('une demande incomplète est refusée, avec le message de l’erreur', async ({ page }) => {
    await page.goto('/#rejoindre');
    const formulaire = page.locator('#rejoindre form');
    await formulaire.getByLabel('Ton prénom').fill('Maëlle');
    await formulaire.getByLabel('Ton nom de famille').fill('Exemple');
    await formulaire.getByLabel('Ton e-mail').fill('pas-une-adresse@');
    // La saisie du navigateur est contournée pour voir la réponse du serveur.
    await formulaire.evaluate((f) => f.setAttribute('novalidate', ''));
    await formulaire.getByRole('button', { name: 'Envoyer ma demande' }).click();
    await expect(page.locator('#rejoindre [role=alert]')).toBeVisible();
    await expect(formulaire.getByLabel('Ton prénom')).toHaveValue('Maëlle');
  });
});

test('la politique de confidentialité donne les coordonnées du responsable', async ({ page }) => {
  await page.goto('/');
  await page.locator('footer').getByRole('link', { name: 'Politique de confidentialité' }).click();
  await expect(page).toHaveURL('/confidentialite');
  const article = page.locator('article');
  await expect(article).toContainText('Association Exemple');
  await expect(article).toContainText('contact@example.org');
  await expect(page.locator('#google')).toBeVisible();
});

test('les mentions légales donnent l’éditeur, la publication et l’hébergeur', async ({ page }) => {
  await page.goto('/');
  await page.locator('footer').getByRole('link', { name: 'Mentions légales' }).click();
  await expect(page).toHaveURL('/mentions-legales');
  const article = page.locator('article');
  await expect(article).toContainText('Association Exemple');
  await expect(article).toContainText('Dominique Exemple');
  await expect(article).toContainText('Hébergeur Exemple');
  await article.getByRole('link', { name: 'politique de confidentialité' }).click();
  await expect(page).toHaveURL('/confidentialite');
});
