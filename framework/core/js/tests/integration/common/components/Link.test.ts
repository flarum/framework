import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import Link from '../../../../src/common/components/Link';
import LinkButton from '../../../../src/common/components/LinkButton';
import m from 'mithril';
import mq from 'mithril-query';

beforeAll(() => bootstrapForum());

describe('Link displays as expected', () => {
  it('renders as simple link', () => {
    const link = mq(
      m(Link, {
        href: '/user',
      })
    );
    expect(link).toHaveElement('a');
  });

  it('renders as button link', () => {
    const link = mq(
      m(LinkButton, {
        href: '/user',
      })
    );
    expect(link).toHaveElement('a');
  });

  it('marks the active button link as the current page', () => {
    const link = mq(m(LinkButton, { href: '/user', active: true }));

    expect(link).toHaveElementAttr('a', 'aria-current', 'page');
    expect(link).not.toHaveElement('a[active]');
  });

  it('does not mark an inactive button link as current', () => {
    const link = mq(m(LinkButton, { href: '/user', active: false }));

    expect(link).not.toHaveElement('a[aria-current]');
    expect(link).not.toHaveElement('a[active]');
  });
});
