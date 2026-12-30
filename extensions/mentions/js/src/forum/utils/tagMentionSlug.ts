import type Tag from 'ext:flarum/tags/common/models/Tag';

/**
 * The slug a mention of the tag is written with. The server looks it up as
 * it is stored, whatever the slug driver makes of it in URLs.
 */
export default function tagMentionSlug(tag: Tag): string {
  // flarum/tags 2.1.0 and earlier only send the stored slug to users who can edit the tag.
  return tag.storedSlug() ?? tag.slug();
}
