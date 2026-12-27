import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import AdvancedPage from '../../../../src/admin/components/AdvancedPage';
import { app } from '../../../../src/admin';
import mq from 'mithril-query';

beforeAll(() => bootstrapAdmin());

describe('AdvancedPage', () => {
  beforeAll(() => {
    app.boot();
  });

  test('it renders', () => {
    const page = mq(AdvancedPage);

    expect(page).toHaveElement('.AdvancedPage');
  });

  test('token lifetime units use the Select component', () => {
    app.data.accessTokenLifetimes = [
      { type: 'session', lifetime: 3600 },
      { type: 'session_remember', lifetime: 157680000 },
    ];

    const page = mq(AdvancedPage, { tab: 'sessions' });

    expect(page).toHaveElement('.SessionLifetime-unit.Select');
    expect(page.find('.SessionLifetime-unit .Select-caret')).toHaveLength(2);
    expect(page).toHaveElement('.SessionLifetime-unit option[value="days"]');
  });

  test('changing a token lifetime unit keeps the number', () => {
    app.data.accessTokenLifetimes = [{ type: 'session', lifetime: 3 * 3600 }];

    const page = mq(AdvancedPage, { tab: 'sessions' });
    const select = page.first('.SessionLifetime-unit select') as HTMLSelectElement;

    select.removeAttribute('value');
    select.value = 'days';
    const change = select.ownerDocument.createEvent('Event');
    change.initEvent('change', true, true);
    select.dispatchEvent(change);
    page.redraw();

    expect((page.first('.SessionLifetime-value') as HTMLInputElement).value).toBe('3');
    expect((page.first('.SessionLifetime-unit select') as HTMLSelectElement).value).toBe('days');
  });
});
