import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import Discussion from 'flarum/common/models/Discussion';
import ModalManager from 'flarum/common/components/ModalManager';
import m from 'mithril';

import TagDiscussionModal from '../../../src/forum/components/TagDiscussionModal';
import Tag from '../../../src/common/models/Tag';

let root: HTMLElement;

const tag = (id: string, name: string, position: number | null, canAdd: boolean) => ({
  type: 'tags',
  id,
  attributes: {
    name,
    slug: name.toLowerCase(),
    position,
    isChild: false,
    isPrimary: position !== null,
    canStartDiscussion: canAdd,
    canAddToDiscussion: canAdd,
  },
});

beforeAll(() => {
  bootstrapForum();
  app.boot();

  app.store.models.tags = Tag;
  Discussion.prototype.tags = Discussion.hasMany<Tag>('tags');
  app.store.pushPayload({
    data: [tag('1', 'General', 0, true), tag('2', 'Support', null, false), tag('3', 'Staff', null, false)],
  });
  app.store.pushPayload({
    data: {
      type: 'discussions',
      id: '1',
      attributes: { title: 'Refund' },
      relationships: {
        tags: {
          data: [
            { type: 'tags', id: '1' },
            { type: 'tags', id: '2' },
          ],
        },
      },
    },
  });
  app.forum.pushAttributes({ minPrimaryTags: 1, maxPrimaryTags: 1, minSecondaryTags: 0, maxSecondaryTags: 3 });

  app.tagList = { load: () => Promise.resolve(app.store.all<Tag>('tags')) } as any;
});

async function open(discussionId: string) {
  root = document.body.appendChild(document.createElement('div'));
  m.mount(root, { view: () => m(ModalManager, { state: app.modal }) });
  app.modal.show(TagDiscussionModal, { discussion: app.store.getById<Discussion>('discussions', discussionId)! });
  m.redraw.sync();
  await new Promise((resolve) => setTimeout(resolve, 0));
  m.redraw.sync();
}

afterEach(() => {
  app.modal.close();
  m.mount(root, null);
  root.remove();
});

const names = (selector: string) => Array.from(root.querySelectorAll(selector)).map((element) => element.textContent!.trim());

it("keeps a discussion's tag selected when the user cannot start discussions in it", async () => {
  await open('1');

  expect(names('.TagsInput-tag')).toEqual(['General', 'Support']);
});

it('does not offer other tags the user cannot add', async () => {
  await open('1');

  expect(names('.SelectTagListItem-name')).toEqual(['General', 'Support']);
});

it('counts a child tag as secondary when its parent is hidden from the user', async () => {
  app.store.pushPayload({
    data: [
      {
        type: 'tags',
        id: '4',
        attributes: { name: 'Child', slug: 'child', position: 0, isChild: true, isPrimary: true, canStartDiscussion: true, canAddToDiscussion: true },
        relationships: { parent: { data: null } },
      },
    ],
  });
  app.store.pushPayload({
    data: { type: 'discussions', id: '2', attributes: { title: 'Child' }, relationships: { tags: { data: [{ type: 'tags', id: '4' }] } } },
  });

  await open('2');

  expect(names('.TagsInput-tag')).toEqual(['Child']);
  expect(names('.SelectTagListItem-name')).toContain('General');
});
