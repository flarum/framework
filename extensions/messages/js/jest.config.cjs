module.exports = require('@flarum/jest-config')({
  moduleNameMapper: {
    '^flarum/(.*)$': '<rootDir>/../../../framework/core/js/src/$1',
    // Flags' dropdown, which reported messages share.
    '^ext:flarum/flags/(.*)$': '<rootDir>/../../flags/js/src/$1',
  },
});
