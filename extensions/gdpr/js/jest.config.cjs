module.exports = require('@flarum/jest-config')({
  moduleNameMapper: {
    // The extension imports its own modules from `src/...`.
    '^src/(.*)$': '<rootDir>/src/$1',
  },
});
