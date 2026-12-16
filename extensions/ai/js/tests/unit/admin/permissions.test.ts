import app from 'flarum/admin/app';
import '../../../src/admin/index';
import { bootAdmin, payload } from './setup';

const feature = {
  key: 'acme-tldr.summaries',
  label: 'acme-tldr.admin.summaries_label',
  description: null,
  extension: 'acme-tldr',
  permission: 'ai.feature.acme-tldr.summaries',
  system: false,
};

const systemFeature = {
  key: 'acme-antispam.check',
  label: 'acme-antispam.admin.check_label',
  description: null,
  extension: 'acme-antispam',
  permission: null,
  system: true,
};

describe('feature permissions', () => {
  beforeEach(() => {
    payload.features = [systemFeature, feature] as any;
    bootAdmin();
  });

  afterEach(() => {
    payload.features = [];
  });

  it('can be granted to guests, since features can be called for them', () => {
    const permission = app.registry.getExtensionPermissions('flarum-ai', 'reply').get(feature.permission);

    expect(permission.allowGuest).toBe(true);
  });

  it('lists no permission for a feature only the forum uses', () => {
    const permissions = app.registry.getExtensionPermissions('flarum-ai', 'reply');

    expect(permissions.toArray().length).toBe(1);
    expect(permissions.has(feature.permission)).toBe(true);
  });
});
