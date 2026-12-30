import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import Link from '../../../../src/common/components/Link';
import LinkButton from '../../../../src/common/components/LinkButton';
import { jest } from '@jest/globals';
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

  it.each([
    ['/thing/a:b?sort=latest', true],
    ['/thing/a%3ab', true],
    ['/thing/a%253Ab', false],
  ])('sets the active attribute for %s to %s', (currentRoute, active) => {
    const route = jest.spyOn(m.route, 'get').mockReturnValue(currentRoute);

    try {
      const link = mq(m(LinkButton, { href: '/thing/a%3Ab' }, 'Open the tag'));

      expect(link).toHaveElementAttr('a', 'active', String(active));
    } finally {
      route.mockRestore();
    }
  });

  it('replaces the history entry when following the encoded link to a legacy URL', () => {
    const route = jest.spyOn(m.route, 'get').mockReturnValue('/thing/a:b?sort=latest');

    try {
      const samePage = {};
      const differentQuery = {};

      mq(m(Link, { href: '/thing/a%3Ab?sort=latest', options: samePage }, 'Current page'));
      mq(m(Link, { href: '/thing/a%3Ab?sort=oldest', options: differentQuery }, 'Different sort'));

      expect(samePage).toHaveProperty('replace', true);
      expect(differentQuery).not.toHaveProperty('replace');
    } finally {
      route.mockRestore();
    }
  });
});
