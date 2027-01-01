// Before all the tests: the germ_e2e database is created and filled (the server starts afterwards).
const { prepare } = require('./data');

module.exports = async () => {
  prepare();
};
