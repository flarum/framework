import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import mq from 'mithril-query';

import IndexSidebar from 'flarum/forum/components/IndexSidebar';

import addTagList from '../../../src/forum/addTagList';
import Tag from '../../../src/common/models/Tag';

beforeAll(() => {
  bootstrapForum();
  app.boot();

  (app.store.models as any).tags = Tag;

  const tag = (id: string, attributes: object, parent?: string) => ({
    id,
    type: 'tags',
    attributes: { name: `Tag ${id}`, slug: `tag-${id}`, discussionCount: 0, isChild: !!parent, ...attributes },
    relationships: parent ? { parent: { data: { type: 'tags', id: parent } } } : {},
  });

  app.store.pushPayload({
    data: [
      tag('1', { position: 0, isPrimary: true }),
      tag('2', { position: 0, isPrimary: true }, '1'),
      tag('3', { position: null, isPrimary: false }),
    ],
  });

  app.routes.tag = { path: '/t/:tags', component: {} as any };
  app.routes.tags = { path: '/tags', component: {} as any };

  (app as any).search = { state: { stickyParams: () => ({}) } };
  (app as any).currentTag = () => app.store.getById('tags', '1');

  addTagList();
});

describe('tags in the index sidebar', () => {
  it('have a list item class that says whether they are primary or secondary', () => {
    const sidebar = mq(IndexSidebar, {});

    expect(sidebar).toHaveElement('li.item-tag1.item-primaryTag.active');
    expect(sidebar).toHaveElement('li.item-tag2.item-primaryTag > .TagLinkButton.child');
    expect(sidebar).toHaveElement('li.item-tag3.item-secondaryTag');
    expect(sidebar).not.toHaveElement('.item-tag3.item-primaryTag');
    expect(sidebar).not.toHaveElement('.item-tag1.item-secondaryTag');
  });
});
