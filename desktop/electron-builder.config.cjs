const { createWindowsBuildConfiguration } = require('./src/release-config.cjs');

module.exports = createWindowsBuildConfiguration(process.env);
