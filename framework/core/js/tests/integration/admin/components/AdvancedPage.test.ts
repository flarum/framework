import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import AdvancedPage from '../../../../src/admin/components/AdvancedPage';
import { app } from '../../../../src/admin';
import mq from 'mithril-query';
import type Mithril from 'mithril';
import type { IPageAttrs } from '../../../../src/common/components/Page';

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

  describe('typing a token lifetime', () => {
    const sessionsPage = (lifetime: number) => {
      delete app.data.settings['session.tokens.session'];
      app.data.accessTokenLifetimes = [{ type: 'session', lifetime }];

      let instance!: AdvancedPage;

      class SessionsPage extends AdvancedPage {
        oninit(vnode: Mithril.Vnode<IPageAttrs, this>) {
          super.oninit(vnode);
          instance = this;
        }
      }

      const page = mq(SessionsPage, { tab: 'sessions' });
      const input = () => page.first('.SessionLifetime-value') as HTMLInputElement;

      return {
        input,
        unit: () => (page.first('.SessionLifetime-unit select') as HTMLSelectElement).value,
        saved: () => instance.dirty()['session.tokens.session'],
        type: (value: string) => {
          input().value = value;
          const event = input().ownerDocument.createEvent('Event');
          event.initEvent('input', true, true);
          input().dispatchEvent(event);
          page.redraw();
        },
      };
    };

    test('clearing it leaves the field empty and goes back to the default', () => {
      const { input, unit, saved, type } = sessionsPage(3 * 3600);

      type('');

      expect(input().value).toBe('');
      expect(unit()).toBe('hours');
      expect(saved()).toBe('');
    });

    test.each([
      ['never', '0', '0'],
      ['the default', '', ''],
      ['a value the server ignores', 'abc', '3'],
    ])('coming back to the page after saving %s', (_, saved, shown) => {
      sessionsPage(3 * 3600);
      app.data.settings['session.tokens.session'] = saved;

      const page = mq(AdvancedPage, { tab: 'sessions' });

      expect((page.first('.SessionLifetime-value') as HTMLInputElement).value).toBe(shown);
    });

    test('zero is shown as typed and means never', () => {
      const { input, saved, type } = sessionsPage(3 * 3600);

      type('0');

      expect(input().value).toBe('0');
      expect(saved()).toBe('0');
    });

    test('the unit stays put while a longer number is typed', () => {
      const { input, unit, saved, type } = sessionsPage(90 * 60);

      type('6');
      type('60');

      expect(input().value).toBe('60');
      expect(unit()).toBe('minutes');
      expect(saved()).toBe('3600');
    });

    test.each([
      ['-5', '-18000'],
      ['0.0001', '0.0001'],
      ['-0.0001', '-0.0001'],
    ])('%s is sent for the server to refuse, not turned into never', (typed, sent) => {
      const { saved, type } = sessionsPage(3 * 3600);

      type(typed);

      expect(saved()).toBe(sent);
    });
  });
});
