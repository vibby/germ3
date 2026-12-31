// Avant tous les tests : la base germ_e2e est créée et remplie (le serveur démarre ensuite).
const { preparer } = require('./donnees');

module.exports = async () => {
  preparer();
};
