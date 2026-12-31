// Remet la base germ_e2e à son état de départ et rend les jetons des liens personnels de Camille.
const { execFileSync } = require('child_process');
const path = require('path');

function preparer() {
  const sortie = execFileSync('php', [path.join(__dirname, 'preparer.php')], {
    env: { ...process.env, APP_ENV: 'dev', APP_DEBUG: '1', DATABASE_URL: process.env.E2E_DATABASE_URL },
    stdio: ['ignore', 'pipe', 'ignore'],
  }).toString();

  return JSON.parse(sortie.trim().split('\n').pop());
}

module.exports = { preparer };
