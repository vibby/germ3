// @ts-check
const { defineConfig, devices } = require('@playwright/test');

/*
 * End-to-end tests of the public pages. PHP's built-in server serves the application in dev, on the germ_e2e
 * database (DATABASE_URL), which e2e/preparer.php fills with invented data before each scenario.
 *   cd e2e && npm ci && npx playwright test
 */
const PORT = process.env.E2E_PORT || '8090';
const DATABASE_URL = process.env.E2E_DATABASE_URL || 'mysql://germ:germ@127.0.0.1:3306/germ_e2e?serverVersion=8.4.0&charset=utf8mb4';
process.env.E2E_DATABASE_URL = DATABASE_URL;

module.exports = defineConfig({
  testDir: './tests',
  // A single database: the scenarios run one after the other.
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
    // A static file: the database is only filled afterwards, by preparation-globale.js.
    url: `http://127.0.0.1:${PORT}/favicon.svg`,
    // Symfony's dev log is chatty; E2E_JOURNAL=1 shows it.
    stdout: 'ignore',
    stderr: process.env.E2E_JOURNAL ? 'pipe' : 'ignore',
    reuseExistingServer: !process.env.CI,
    env: { APP_ENV: 'dev', APP_DEBUG: '1', DATABASE_URL },
    timeout: 60_000,
  },
  globalSetup: require.resolve('./preparation-globale.js'),
});
