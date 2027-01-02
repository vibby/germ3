// @ts-check
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const { prepare } = require('../data');

/*
 * Accessibility (axe, WCAG 2.1 A and AA) of the public pages, the personal pages and the pages behind the
 * login, on a large screen and on a phone. A failure lists each rule broken and the elements concerned.
 */

let tokens;
test.beforeAll(() => {
  tokens = prepare();
});

async function check(page, path) {
  const response = await page.goto(path);
  expect(response?.status(), path).toBeLessThan(400);
  const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
  const violations = results.violations.map((v) => `${v.id} (${v.impact}): ${v.help}\n    ${v.nodes.slice(0, 8).map((n) => `${n.target.join(' ')}: ${n.any[0]?.message ?? n.failureSummary ?? ''}`.replace(/\s+/g, ' ')).join('\n    ')}`);
  expect(violations, `${path}\n  ${violations.join('\n  ')}`).toEqual([]);
}

test.describe('public pages', () => {
  for (const path of ['/fr', '/en', '/fr/confidentialite', '/fr/mentions-legales', '/fr/connexion', '/fr/demo/disponibilites', '/fr/demo/mes-services', '/de/demo/mein-konto']) {
    test(path, async ({ page }) => {
      await check(page, path);
    });
  }
});

test.describe('personal pages', () => {
  test('settings', async ({ page }) => check(page, '/fr/inscription/' + tokens.signup));
  test('availability', async ({ page }) => check(page, '/fr/disponibilites/' + tokens.availability));
  test('my services', async ({ page }) => check(page, '/fr/mes-services/' + tokens.services));
});

test.describe('pages behind the login', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/fr/connexion');
    await page.fill('input[name=username]', 'admin-e2e@example.org');
    await page.fill('input[name=password]', tokens.password);
    await page.click('button[type=submit]');
    await expect(page).not.toHaveURL(/connexion/);
  });

  for (const path of ['/fr/planning', '/fr/trimestres', '/fr/personnes', '/fr/personnes/nouvelle', '/fr/postes', '/fr/evenements/nouveau', '/fr/historique', '/fr/parametres', '/fr/parametres/messages']) {
    test(path, async ({ page }) => {
      await check(page, path);
    });
  }

  test('the records', async ({ page }) => {
    await page.goto('/fr/personnes');
    const person = await page.locator('table a[href^="/fr/personnes/"]').first().getAttribute('href');
    await page.goto('/fr/postes');
    const duty = await page.locator('table a[href^="/fr/postes/"]').first().getAttribute('href');
    const event = await page.locator('table a[href^="/fr/evenements/"]').first().getAttribute('href');
    await page.goto('/fr/parametres/messages');
    const message = await page.locator('a[href^="/fr/parametres/messages/"]').first().getAttribute('href');
    for (const path of [person, duty, event, message]) {
      expect(path).toBeTruthy();
      await check(page, String(path));
    }
  });
});

test.describe('dark theme', () => {
  test.use({ colorScheme: 'dark' });
  test.beforeEach(async ({ page }) => {
    await page.goto('/fr/connexion');
    await page.fill('input[name=username]', 'admin-e2e@example.org');
    await page.fill('input[name=password]', tokens.password);
    await page.click('button[type=submit]');
  });

  for (const path of ['/fr', '/fr/planning', '/fr/personnes', '/fr/postes', '/fr/historique', '/fr/parametres/messages']) {
    test(path, async ({ page }) => {
      await check(page, path);
      await expect(page.locator('body')).toHaveClass(/u-theme--dark/);
    });
  }
});
