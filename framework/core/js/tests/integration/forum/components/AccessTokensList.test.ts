import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import mq from 'mithril-query';
import app from '../../../../src/forum/app';
import AccessTokensList from '../../../../src/forum/components/AccessTokensList';
import type AccessToken from '../../../../src/common/models/AccessToken';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

describe('AccessTokensList', () => {
  function list(type: 'session' | 'developer_token', device: string | null) {
    const token = app.store.pushPayload<AccessToken>({
      data: {
        type: 'access-tokens',
        id: '1',
        attributes: { title: 'Token', device, createdAt: '2026-01-01T00:00:00Z', lastActivityAt: '2026-01-01T00:00:00Z', isCurrent: false },
      },
    } as any);

    return mq(AccessTokensList as any, { type, tokens: [token] });
  }

  test('shows the client that last used a developer token', () => {
    expect(list('developer_token', 'GuzzleHttp/7').first('.AccessTokensList-item-lastActivityAt .AccessTokensList-item-title-sub').textContent).toBe(
      'GuzzleHttp/7'
    );
  });

  test('shows nothing after the last activity when the client of a developer token is unknown', () => {
    expect(list('developer_token', null)).not.toHaveElement('.AccessTokensList-item-lastActivityAt .AccessTokensList-item-title-sub');
  });

  test('still titles a session whose client is unknown', () => {
    expect(list('session', null).first('.AccessTokensList-item-title-main').textContent).toBe('Unknown device');
  });
});
