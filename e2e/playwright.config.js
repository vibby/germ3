// @ts-check
const { defineConfig, devices } = require('@playwright/test');

/*
 * Tests de bout en bout des pages publiques. Le serveur intégré de PHP sert l'application en dev, sur la base
 * germ_e2e (DATABASE_URL), que e2e/preparer.php remplit de données inventées avant chaque scénario.
 *   cd e2e && npm ci && npx playwright test
 */
const PORT = process.env.E2E_PORT || '8090';
const DATABASE_URL = process.env.E2E_DATABASE_URL || 'mysql://germ:germ@127.0.0.1:3306/germ_e2e?serverVersion=8.4.0&charset=utf8mb4';
process.env.E2E_DATABASE_URL = DATABASE_URL;

module.exports = defineConfig({
  testDir: './tests',
  // Une seule base : les scénarios passent l'un après l'autre.
  workers: 1,
  fullyParallel: false,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 1 : 0,
  reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
  use: {
    baseURL: `http://127.0.0.1:${PORT}`,
    locale: 'fr-FR',
    trace: 'off',
    screenshot: 'only-on-failure',
  },
  projects: [
    { name: 'bureau', use: { ...devices['Desktop Chrome'], viewport: { width: 1440, height: 900 } } },
    { name: 'telephone', use: { ...devices['Pixel 7'] } },
  ],
  webServer: {
    command: `php -S 127.0.0.1:${PORT} -t ../public routeur.php`,
    // Un fichier statique : la base n'est remplie qu'ensuite, par preparation-globale.js.
    url: `http://127.0.0.1:${PORT}/favicon.svg`,
    // Le journal de Symfony en dev est bavard ; E2E_JOURNAL=1 le montre.
    stdout: 'ignore',
    stderr: process.env.E2E_JOURNAL ? 'pipe' : 'ignore',
    reuseExistingServer: !process.env.CI,
    env: { APP_ENV: 'dev', APP_DEBUG: '1', DATABASE_URL },
    timeout: 60_000,
  },
  globalSetup: require.resolve('./preparation-globale.js'),
});
