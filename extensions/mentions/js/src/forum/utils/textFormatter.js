import app from 'flarum/forum/app';
import username from 'flarum/common/helpers/username';
import extractText from 'flarum/common/utils/extractText';
import tagMentionSlug from './tagMentionSlug';

const findMentionedTag = (tag) => app.store.all('tags').find((model) => tagMentionSlug(model) === tag.getAttribute('slug'));

export function filterUserMentions(tag) {
  let user;

  if (app.forum.attribute('allowUsernameMentionFormat') && tag.hasAttribute('username'))
    user = app.store.getBy('users', 'username', tag.getAttribute('username'));
  else if (tag.hasAttribute('id')) user = app.store.getById('users', tag.getAttribute('id'));

  if (user) {
    tag.setAttribute('id', user.id());
    tag.setAttribute('slug', user.slug());
    tag.setAttribute('displayname', extractText(username(user)));

    return true;
  }

  tag.invalidate();
}

export function postFilterUserMentions(tag) {
  tag.setAttribute('deleted', false);
}

export function filterPostMentions(tag) {
  const post = app.store.getById('posts', tag.getAttribute('id'));

  if (post) {
    tag.setAttribute('discussionid', post.discussion().id());
    tag.setAttribute('number', post.number());
    tag.setAttribute('displayname', extractText(username(post.user())));

    return true;
  }
}

export function postFilterPostMentions(tag) {
  tag.setAttribute('deleted', false);
}

export function filterGroupMentions(tag) {
  if (app.session?.user?.canMentionGroups()) {
    const group = app.store.getById('groups', tag.getAttribute('id'));

    if (group) {
      tag.setAttribute('groupname', extractText(group.namePlural()));

      return true;
    }
  }

  tag.invalidate();
}

export function postFilterGroupMentions(tag) {
  if (app.session?.user?.canMentionGroups()) {
    const group = app.store.getById('groups', tag.getAttribute('id'));

    tag.setAttribute('color', group.color() || '');
    tag.setAttribute('icon', group.attribute('icon') || '');
    tag.setAttribute('iconimage', group.iconImageUrl() || '');
    tag.setAttribute('iconsrcset', group.iconImageSrcset() || '');
    tag.setAttribute('deleted', false);
  }
}

// Mirrors ConfigureMentions::isAfterQuote().
export function rejectTagMentionAfterQuote(tag, text) {
  const before = text.charAt(tag.getPos() - 1);

  if (before === '"' || before === '“' || (before === '”' && /^[a-z]{0,3}[0-9]+$/i.test(tag.getAttribute('slug')))) {
    tag.invalidate();
  }
}

// The pattern's \B only knows about ASCII letters in JavaScript, so it lets é#general through.
export function rejectTagMentionInWord(tag, text) {
  const pos = tag.getPos();
  const [before] = [...text.slice(Math.max(0, pos - 2), pos)].slice(-1);

  // Without the ^, V8 can miss letters above U+FFFF (Chromium 156, Node 26).
  if (/^[\p{L}\p{N}\p{Mn}\p{Pc}]$/u.test(before ?? '')) tag.invalidate();
}

export function filterTagMentions(tag) {
  if ('flarum-tags' in flarum.extensions) {
    const model = findMentionedTag(tag);

    if (model) {
      tag.setAttribute('id', model.id());
      tag.setAttribute('tagname', model.name());

      return true;
    }
  }

  tag.invalidate();
}

export function postFilterTagMentions(tag) {
  if ('flarum-tags' in flarum.extensions) {
    const model = findMentionedTag(tag);

    // The template links to the slug as it is.
    tag.setAttribute('slug', encodeURIComponent(model.slug()));
    tag.setAttribute('icon', model.attribute('icon') || '');
    tag.setAttribute('iconimage', model.iconImageUrl() || '');
    tag.setAttribute('iconsrcset', model.iconImageSrcset() || '');
    tag.setAttribute('color', model.color() || '');
    tag.setAttribute('deleted', false);
  }
}
