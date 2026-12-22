import app from 'flarum/forum/app';
import { extend, override } from 'flarum/common/extend';
import IndexSidebar from 'flarum/forum/components/IndexSidebar';
import classList from 'flarum/common/utils/classList';
import Button from 'flarum/common/components/Button';

import tagsLabel from '../common/helpers/tagsLabel';
import getSelectableTags from './utils/getSelectableTags';

/**
 * Add the discussion's tags, or a prompt to choose them, to a discussion
 * composer's header.
 */
export function addTagsHeaderItem(items) {
  const tags = this.composer.fields.tags || [];

  // The composer disables its body while minimized, when the whole of it is one
  // button that restores it: it shows the chosen tags then, but not the prompt
  // or the button to choose them.
  if (this.attrs.disabled) {
    if (tags.length) items.add('tags', <span className="DiscussionComposer-changeTags">{tagsLabel(tags)}</span>, 10);

    return;
  }

  const selectableTags = getSelectableTags();

  items.add(
    'tags',
    <Button
      className={classList(['DiscussionComposer-changeTags', 'Button Button--ua-reset', !selectableTags.length && 'disabled'])}
      onclick={this.chooseTags.bind(this)}
    >
      {tags.length ? (
        tagsLabel(tags)
      ) : (
        <span className="TagLabel untagged">{app.translator.trans('flarum-tags.forum.composer_discussion.choose_tags_link')}</span>
      )}
    </Button>,
    10
  );
}

export default function addTagComposer() {
  extend(IndexSidebar.prototype, 'newDiscussionAction', function (promise) {
    // From `addTagFilter
    const tag = app.currentTag();

    if (tag) {
      const parent = tag.parent();
      const tags = parent ? [parent, tag] : [tag];
      // A guest is asked to log in instead, which rejects the promise. Whoever
      // started the discussion handles that; this chain must handle it too.
      promise.then(
        (composer) => (composer.fields.tags = tags),
        () => {}
      );
    } else {
      app.composer.fields.tags = [];
    }
  });

  extend('flarum/forum/components/DiscussionComposer', 'oninit', function () {
    app.tagList.load(['parent']).then(
      () => m.redraw(),
      () => {} // The request has shown its own error.
    );

    // Add tag-selection abilities to the discussion composer.
    this.constructor.prototype.chooseTags = function () {
      const selectableTags = getSelectableTags();

      if (!selectableTags.length) return;

      app.modal.show(() => import('./components/TagDiscussionModal'), {
        selectedTags: (this.composer.fields.tags || []).slice(0),
        onsubmit: (tags) => {
          this.composer.fields.tags = tags;
          this.$('textarea').focus();
        },
      });
    };
  });

  // Add a tag-selection menu to the discussion composer's header, after the
  // title.
  extend('flarum/forum/components/DiscussionComposer', 'headerItems', addTagsHeaderItem);

  override('flarum/forum/components/DiscussionComposer', 'onsubmit', function (original) {
    const chosenTags = this.composer.fields.tags || [];
    const chosenPrimaryTags = chosenTags.filter((tag) => tag.position() !== null && !tag.isChild());
    const chosenSecondaryTags = chosenTags.filter((tag) => tag.position() === null);
    const selectableTags = getSelectableTags();

    const minPrimaryTags = parseInt(app.forum.attribute('minPrimaryTags'));
    const minSecondaryTags = parseInt(app.forum.attribute('minSecondaryTags'));
    const maxPrimaryTags = parseInt(app.forum.attribute('maxPrimaryTags'));
    const maxSecondaryTags = parseInt(app.forum.attribute('maxSecondaryTags'));

    if (
      ((!chosenTags.length && maxPrimaryTags !== 0 && maxSecondaryTags !== 0) ||
        chosenPrimaryTags.length < minPrimaryTags ||
        chosenSecondaryTags.length < minSecondaryTags) &&
      selectableTags.length
    ) {
      app.modal.show(() => import('./components/TagDiscussionModal'), {
        selectedTags: chosenTags,
        onsubmit: (tags) => {
          this.composer.fields.tags = tags;
          original();
        },
      });
    } else {
      original();
    }
  });

  // Add the selected tags as data to submit to the server.
  extend('flarum/forum/components/DiscussionComposer', 'data', function (data) {
    data.relationships = data.relationships || {};
    data.relationships.tags = this.composer.fields.tags;
  });
}
