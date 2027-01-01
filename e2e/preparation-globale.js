// Before all the tests: the germ_e2e database is created and filled (the server starts afterwards).
const { preparer } = require('./donnees');

module.exports = async () => {
  preparer();
};
