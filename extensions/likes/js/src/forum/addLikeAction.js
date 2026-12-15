import { extend } from 'flarum/common/extend';
import app from 'flarum/forum/app';
import Button from 'flarum/common/components/Button';
import CommentPost from 'flarum/forum/components/CommentPost';
import haptic from 'flarum/common/utils/haptic';

const lastSaves = new WeakMap();
const pendingLikes = new WeakMap();

function withActor(likes, user, liked) {
  const data = (likes?.data ?? []).filter((like) => like.id !== user.id());

  if (liked) data.unshift({ type: 'users', id: user.id() });

  return { ...likes, data };
}

function saveLike(post, user, liked) {
  // Model.save snapshots queued changes after the optimistic update.
  // Keep the last confirmed relationship separately for rollback.
  const pending = pendingLikes.get(post) ?? { confirmed: post.data.relationships?.likes };
  pending.liked = liked;
  pendingLikes.set(post, pending);

  // Serialize across posts because the actor's count is shared.
  const previous = lastSaves.get(user);
  const send = () => post.save({ isLiked: liked });
  const save = (previous ? previous.catch(() => {}).then(send) : send())
    .then((response) => {
      pending.confirmed = response.payload?.data?.relationships?.likes ?? withActor(pending.confirmed, user, liked);

      const likeCount = response.payload?.meta?.actorLikeCount;
      if (typeof likeCount === 'number') user.pushAttributes({ likeCount });
    })
    .finally(() => {
      if (lastSaves.get(user) === save) lastSaves.delete(user);

      const latest = pending.save === save;
      if (latest) pendingLikes.delete(post);

      const likes = latest ? (pending.confirmed ?? null) : withActor(pending.confirmed, user, pending.liked);
      post.pushData({ relationships: { likes } });
      m.redraw();
    });

  pending.save = save;
  lastSaves.set(user, save);
  post.pushData({ relationships: { likes: withActor(pending.confirmed, user, liked) } });
  m.redraw();

  return save;
}

export default function () {
  extend(CommentPost.prototype, 'actionItems', function (items) {
    const post = this.attrs.post;
    const user = app.session.user;

    if (!user || post.isHidden() || !post.canLike()) return;

    const likes = post.likes();

    let isLiked = likes && likes.some((liker) => liker === user);

    items.add(
      'like',
      <Button
        className="Button Button--link"
        onclick={() => {
          isLiked = !isLiked;

          if (isLiked) haptic('success');

          return saveLike(post, user, isLiked);
        }}
      >
        {app.translator.trans(isLiked ? 'flarum-likes.forum.post.unlike_link' : 'flarum-likes.forum.post.like_link')}
      </Button>
    );
  });
}
