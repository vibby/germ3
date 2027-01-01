// Resets the germ_e2e database to its starting state and returns the tokens of Camille's personal links.
const { execFileSync } = require('child_process');
const path = require('path');

function prepare() {
  const output = execFileSync('php', [path.join(__dirname, 'prepare.php')], {
    env: { ...process.env, APP_ENV: 'dev', APP_DEBUG: '1', DATABASE_URL: process.env.E2E_DATABASE_URL },
    stdio: ['ignore', 'pipe', 'ignore'],
  }).toString();

  return JSON.parse(output.trim().split('\n').pop());
}

module.exports = { prepare };
