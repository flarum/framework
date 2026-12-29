import app from 'flarum/forum/app';
import type Post from 'flarum/common/models/Post';

export default function pushPost(contentHtml: string): Post {
  return app.store.pushPayload<Post>({
    data: {
      type: 'posts',
      id: '1',
      attributes: { contentType: 'comment', number: 1, contentHtml, createdAt: '2024-01-01T00:00:00Z' },
      relationships: { discussion: { data: { type: 'discussions', id: '1' } } },
    },
    included: [{ type: 'discussions', id: '1', attributes: { title: 'Mentions', slug: '1-mentions' } }],
  });
}
