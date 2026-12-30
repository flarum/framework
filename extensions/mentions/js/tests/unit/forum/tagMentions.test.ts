import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import Tag from 'ext:flarum/tags/common/models/Tag';
import TagMention from '../../../src/forum/mentionables/TagMention';
import HashMentionFormat from '../../../src/forum/mentionables/formats/HashMentionFormat';
import { filterTagMentions, postFilterTagMentions, rejectTagMentionAfterQuote, rejectTagMentionInWord } from '../../../src/forum/utils/textFormatter';

// The part of TextFormatter's JavaScript tag that the filters use.
class ParsedTag {
  invalid = false;

  constructor(public attributes: Record<string, unknown>) {}

  getAttribute(name: string) {
    return this.attributes[name];
  }

  setAttribute(name: string, value: unknown) {
    this.attributes[name] = value;
  }

  invalidate() {
    this.invalid = true;
  }
}

beforeAll(() => {
  bootstrapForum();
  app.boot();
  app.store.models.tags = Tag;
  (window as any).flarum.extensions['flarum-tags'] = {};
});

afterAll(() => {
  delete (window as any).flarum.extensions['flarum-tags'];
});

const pushTag = (id: string, attributes: Record<string, unknown>) =>
  app.store.pushObject<Tag>({ type: 'tags', id, attributes: { name: 'Tag', ...attributes } })!;

function preview(slug: string) {
  const tag = new ParsedTag({ slug });

  filterTagMentions(tag);
  if (!tag.invalid) postFilterTagMentions(tag);

  return tag;
}

describe('tag mentions when the slug driver changes the slug', () => {
  beforeAll(() => {
    pushTag('6', { slug: '6-paged', storedSlug: 'paged' });
    pushTag('7', { slug: '7-c#?100%', storedSlug: 'encoded' });
  });

  test('autocomplete writes the stored slug, which the server reads', () => {
    expect(new TagMention(new HashMentionFormat()).replacement(app.store.getById<Tag>('tags', '6')!)).toBe('#paged');
  });

  test('the preview finds the tag by its stored slug and links to its own', () => {
    expect(preview('paged').attributes).toMatchObject({ id: '6', slug: '6-paged', deleted: false });
  });

  test('the preview encodes the slug it links to', () => {
    expect(preview('encoded').attributes.slug).toBe('7-c%23%3F100%25');
  });

  test('the preview does not show a mention the server would not make', () => {
    expect(preview('6-paged').invalid).toBe(true);
  });
});

test('tags without a stored slug are mentioned by their slug', () => {
  const tag = pushTag('8', { slug: 'plain' });

  expect(new TagMention(new HashMentionFormat()).replacement(tag)).toBe('#plain');
  expect(preview('plain').attributes).toMatchObject({ id: '8', slug: 'plain' });
});

describe('a # after a quote, as at the end of a mention by display name', () => {
  function parse(text: string) {
    const pos = text.lastIndexOf('#');
    const tag = {
      invalid: false,
      getPos: () => pos,
      getAttribute: () => text.slice(pos + 1),
      invalidate: () => (tag.invalid = true),
    };

    rejectTagMentionAfterQuote(tag, text);

    return tag.invalid ? 'rejected' : 'kept';
  }

  test.each([
    ['#flarum', 'kept'],
    ['About #flarum', 'kept'],
    ['See (#flarum)', 'kept'],
    ["Say '#flarum'", 'kept'],
    ['@"Ghost"#p999', 'rejected'],
    ['@“Ghost”#p999', 'rejected'],
    ['Say “#flarum', 'rejected'],
    ['Say "#flarum', 'rejected'],
    ['Se ”#flarum', 'kept'],
    ['@“Ghost”#g12', 'rejected'],
    ['@“Ghost”#12', 'rejected'],
  ])('%s is %s', (text, expected) => {
    expect(parse(text)).toBe(expected);
  });
});

test.each([
  ['é#general', true],
  ['日本語#general', true],
  ['𝒳#general', true],
  ['😀#general', false],
  ['é #general', false],
  ['#general', false],
])('the preview treats the # in %s as part of a word when the server does', (text, invalid) => {
  const tag = { invalid: false, getPos: () => text.indexOf('#'), invalidate: () => (tag.invalid = true) };

  rejectTagMentionInWord(tag, text);

  expect(tag.invalid).toBe(invalid);
});
