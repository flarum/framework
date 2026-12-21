import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import m from 'mithril';
import mq from 'mithril-query';
import PostMeta from '../../../../src/forum/components/PostMeta';

beforeAll(() => bootstrapForum());

describe('PostMeta', () => {
  const model = (): any => ({ createdAt: () => new Date(), user: () => null, ipAddress: undefined });

  it('renders the time without a dropdown when there is no permalink', () => {
    const meta = mq(m(PostMeta, { post: model(), permalink: () => null }));

    expect(meta).toHaveElement('.PostMeta button');
    expect(meta).not.toHaveElement('.PostMeta .Dropdown-menu');
  });

  it('renders the dropdown with the permalink when there is one', () => {
    const meta = mq(m(PostMeta, { post: model(), permalink: () => 'https://example.com/messages/dialog/1/2' }));

    expect(meta).toHaveElement('.PostMeta .Dropdown-menu');
    expect(meta).toHaveElement('.PostMeta .PostMeta-permalink');
  });
});
