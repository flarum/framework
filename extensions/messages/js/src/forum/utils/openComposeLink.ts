import app from 'flarum/forum/app';
import type User from 'flarum/common/models/User';
import type Group from 'flarum/common/models/Group';
import recipientUnavailable from './recipientUnavailable';

export interface ComposeLink {
  usernames: string[];
  groupIds: string[];
  content: string;
  /** Recipients that can't be usernames or group IDs: counted, but not repeated back to the member. */
  malformed: number;
}

/** As many groups as a new conversation may be sent to, the server's `RecipientGroups::LIMIT`. */
const MAX_GROUPS = 10;

/** The most names one link looks up, the server's `RecipientLimit::CEILING`. */
const MAX_LOOKUPS = 50;

/** As core's `UserValidator` allows. */
const USERNAME = /^[a-z0-9_-]{3,30}$/i;

/** Within the unsigned integer column `NewRecipients::ids()` accepts. */
const GROUP_ID = /^[1-9][0-9]{0,9}$/;
const isGroupId = (id: string) => GROUP_ID.test(id) && Number(id) <= 4294967295;

/**
 * Read with `URLSearchParams`, not Mithril's route params: those leave `+`
 * undecoded, turn "true" and "false" into booleans, and keep only the last of
 * a repeated key.
 */
export function parseComposeLink(query: string): ComposeLink {
  const params = new URLSearchParams(query);
  let malformed = 0;

  const items = (key: string, valid: (item: string) => boolean) => {
    const kept: string[] = [];

    params
      .getAll(key)
      .flatMap((value) => value.split(','))
      .map((item) => item.trim())
      .filter(Boolean)
      .forEach((item) => {
        if (!valid(item)) malformed++;
        else if (!kept.includes(item)) kept.push(item);
      });

    return kept;
  };

  return {
    usernames: items('to', (name) => USERNAME.test(name)),
    groupIds: items('groups', isGroupId),
    content: params.get('content') ?? '',
    malformed,
  };
}

/** The query of a path as the router hands it over: only its first `?` starts it, and a `?` after that is part of a value. */
export function queryOf(path: string): string {
  const start = path.indexOf('?');

  return start === -1 ? '' : path.slice(start + 1).split('#')[0];
}

let pending: ComposeLink | null = null;
let latest = 0;

/** Opened by the messages page once it is shown, so leaving the page before doesn't minimize the composer. */
export function queueComposeLink(link: ComposeLink): void {
  pending = link;
}

export function openQueuedComposeLink(): void {
  const link = pending;
  pending = null;

  if (link) openComposeLink(link);
}

/**
 * Searched, as an exact lookup by slug only finds usernames under core's
 * default user slug driver. Where the database lets usernames differ only by
 * case, an ambiguous one is left out.
 */
async function findUser(username: string): Promise<User | null> {
  let users: User[];

  try {
    users = await app.store.find<User[]>('users', { filter: { q: username }, page: { total: 0 } }, undefined, { errorHandler: () => {} });
  } catch {
    return null;
  }

  const exact = users.find((user) => user.username() === username);
  if (exact) return exact;

  const loose = users.filter((user) => user.username().toLowerCase() === username.toLowerCase());

  return loose.length === 1 ? loose[0] : null;
}

interface Skipped {
  names: string[];
  /** Those not named, such as everyone past the recipient limit. */
  more: number;
}

async function findUsers(usernames: string[], skipped: Skipped): Promise<User[]> {
  const actor = app.session.user!;
  const max = app.forum.attribute<number>('messagesMaxRecipients') || 1;

  // Members can't look anyone up without the permission to search users, the
  // same that choosing recipients in the composer needs.
  if (!app.forum.attribute<boolean>('canSearchUsers')) {
    skipped.more += usernames.length;
    return [];
  }

  const users: User[] = [];
  let next = 0;

  // Only as many at a time as there are places left: names that can't be
  // added don't take anyone's place, and each wave costs one round trip.
  while (next < Math.min(usernames.length, MAX_LOOKUPS) && users.length < max) {
    const wave = usernames.slice(next, Math.min(next + max - users.length, MAX_LOOKUPS));
    next += wave.length;

    const found = await Promise.all(wave.map(findUser));

    found.forEach((user, i) => {
      if (user && users.includes(user)) return;

      // Accounts nobody can write to, such as those anonymised by flarum/gdpr,
      // and those who won't take new messages.
      if (!user || user === actor || user.canMessage() === false || recipientUnavailable(user)) {
        const name = user?.username() || wave[i];
        if (!skipped.names.includes(name)) skipped.names.push(name);
      } else if (users.length < max) {
        users.push(user);
      } else {
        skipped.more++;
      }
    });
  }

  skipped.more += usernames.length - next;

  return users;
}

/** Groups come with the forum's payload, `canMessage` included, so nothing is fetched. */
function findGroups(ids: string[], skipped: Skipped): Group[] {
  const groups: Group[] = [];

  ids.forEach((id) => {
    const group = app.store.getById<Group>('groups', id);

    if (group && group.attribute<boolean>('canMessage') === true && groups.length < MAX_GROUPS) {
      groups.push(group);
    } else {
      skipped.names.push(group?.namePlural() || id);
    }
  });

  return groups;
}

/** A link only ever fills in the composer, so it can't send anything on the member's behalf. */
export default async function openComposeLink(link: ComposeLink): Promise<void> {
  const run = ++latest;
  const page = app.current;
  // Dropped once the member goes elsewhere, follows another link, or opens the composer themselves.
  const stale = () => run !== latest || app.current !== page || app.composer.isVisible();

  const skipped: Skipped = { names: [], more: link.malformed };
  const users = await findUsers(link.usernames, skipped);
  const groups = findGroups(link.groupIds, skipped);

  if (stale()) return;

  await import('flarum/forum/components/ComposerBody');
  await import('../components/MessageComposer');

  if (stale()) return;

  const attrs = {
    user: app.session.user,
    recipients: users,
    recipientGroups: groups,
    originalContent: link.content,
    onsubmit: () => {
      // The new conversation joins the list without taking it off screen.
      app.dialogs.hasItems() ? app.dialogs.revalidate() : app.dialogs.refresh();
    },
  };

  await app.composer.load(() => import('../components/MessageComposer'), attrs);

  // Turned down: a draft written meanwhile was kept.
  if (app.composer.body.attrs !== attrs) return;

  app.composer.show();

  const names = [...skipped.names];

  if (skipped.more) {
    names.push(app.translator.trans('flarum-messages.forum.compose_link.more_recipients_text', { count: skipped.more }, true));
  }

  if (names.length) {
    app.alerts.show(
      { type: 'error' },
      app.translator.trans('flarum-messages.forum.compose_link.recipients_skipped_text', {
        count: skipped.names.length + skipped.more,
        recipients: names.join(', '),
      })
    );
  }
}
