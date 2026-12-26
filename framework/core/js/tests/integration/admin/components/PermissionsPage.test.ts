import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import PermissionsPage from '../../../../src/admin/components/PermissionsPage';
import { app } from '../../../../src/admin';
import mq from 'mithril-query';

beforeAll(() => bootstrapAdmin());

describe('PermissionsPage', () => {
  beforeAll(() => {
    app.boot();
  });

  test('it renders', () => {
    const page = mq(PermissionsPage);

    expect(page).toHaveElement('.PermissionsPage');
  });

  test('viewing post sources can be granted to everyone, in every tag at once', () => {
    const permission = app.registry.getAllPermissions('view').get('viewPostSource');

    expect(permission).toMatchObject({ permission: 'viewPostSource', allowGuest: true });
    expect(permission).not.toHaveProperty('tagScoped');
  });
});
