import app from '../../forum/app';
import Button from '../../common/components/Button';
import Separator from '../../common/components/Separator';
import ItemList from '../../common/utils/ItemList';
import haptic from '../../common/utils/haptic';

/**
 * The `PostControls` utility constructs a list of buttons for a post which
 * perform actions on it.
 */
const PostControls = {
  /**
   * Get a list of controls for a post.
   *
   * @param {import('../../common/models/Post').default} post
   * @param {import('../../common/Component').default<any, any>}  context The parent component under which the controls menu will be displayed.
   *
   * @return {ItemList<import('mithril').Children>}')}
   */
  controls(post, context) {
    const items = new ItemList();

    Object.entries(this.sections()).forEach(([section, method]) => {
      const controls = method.call(this, post, context).toArray();

      if (controls.length) {
        controls.forEach((item) => items.add(item.itemName, item));
        items.add(section + 'Separator', <Separator />);
      }
    });

    return items;
  },

  sections() {
    return {
      user: this.userControls,
      moderation: this.moderationControls,
      destructive: this.destructiveControls,
    };
  },

  /**
   * Get controls for a post pertaining to the current user (e.g. report).
   *
   * @param {import('../../common/models/Post').default} post
   * @param {import('../../common/Component').default<any, any>}  context The parent component under which the controls menu will be displayed.
   *
   * @return {ItemList<import('mithril').Children>}')}
   * @protected
   */
  userControls(post, context) {
    return new ItemList();
  },

  /**
   * Get controls for a post pertaining to moderation (e.g. edit).
   *
   * @param {import('../../common/models/Post').default} post
   * @param {import('../../common/Component').default<any, any>}  context The parent component under which the controls menu will be displayed.
   *
   * @return {ItemList<import('mithril').Children>}')}
   * @protected
   */
  moderationControls(post, context) {
    const items = new ItemList();

    if (post.contentType() === 'comment' && post.canEdit()) {
      if (!post.isHidden()) {
        items.add(
          'edit',
          <Button icon="fas fa-pencil-alt" onclick={this.editAction.bind(post)}>
            {app.translator.trans('core.forum.post_controls.edit_button')}
          </Button>
        );
      }
    }

    return items;
  },

  /**
   * Get controls for a post that are destructive (e.g. delete).
   *
   * @param {import('../../common/models/Post').default} post
   * @param {import('../../common/Component').default<any, any>}  context The parent component under which the controls menu will be displayed.
   *
   * @return {ItemList<import('mithril').Children>}')}
   * @protected
   */
  destructiveControls(post, context) {
    const items = new ItemList();

    if (post.contentType() === 'comment' && !post.isHidden()) {
      if (post.canHide()) {
        items.add(
          'hide',
          <Button icon="far fa-trash-alt" onclick={this.hideAction.bind(post)}>
            {app.translator.trans('core.forum.post_controls.delete_button')}
          </Button>
        );
      }
    } else {
      if (post.contentType() === 'comment' && post.canHide()) {
        items.add(
          'restore',
          <Button icon="fas fa-reply" onclick={this.restoreAction.bind(post)}>
            {app.translator.trans('core.forum.post_controls.restore_button')}
          </Button>
        );
      }
      if (post.canDelete()) {
        items.add(
          'delete',
          <Button icon="fas fa-times" onclick={this.deleteAction.bind(post, context)}>
            {app.translator.trans('core.forum.post_controls.delete_forever_button')}
          </Button>
        );
      }
    }

    return items;
  },

  /**
   * Open the composer to edit a post.
   *
   * @return {Promise<void>}
   */
  editAction() {
    return new Promise((resolve) => {
      app.composer.load(() => import('../components/EditPostComposer'), { post: this }).then(() => app.composer.show());

      return resolve();
    });
  },

  /**
   * Hide a post.
   *
   * @return {Promise<void | false>} Resolves `false` if it wasn't confirmed, and rejects if it failed.
   */
  async hideAction() {
    const confirmed = await app.confirm({
      message: app.translator.trans('core.forum.post_controls.hide_confirmation'),
      confirmText: app.translator.trans('core.forum.post_controls.delete_button'),
      danger: true,
    });

    if (!confirmed) return false;
    haptic('heavy');

    return saveHidden(this, true, { attributes: { hiddenAt: new Date() }, relationships: { hiddenUser: app.session.user } });
  },

  /**
   * Restore a post.
   *
   * @return {Promise<void>}
   */
  restoreAction() {
    return saveHidden(this, false, { attributes: { hiddenAt: null }, relationships: { hiddenUser: null } });
  },

  /**
   * Delete a post.
   *
   * @return {Promise<void | false>} Resolves `false` if it wasn't confirmed or if it failed.
   */
  async deleteAction(context) {
    const confirmed = await app.confirm({
      title: app.translator.trans('core.forum.post_controls.delete_confirmation_title'),
      message: app.translator.trans('core.forum.post_controls.delete_confirmation'),
      confirmText: app.translator.trans('core.forum.post_controls.delete_forever_button'),
      danger: true,
    });

    if (!confirmed) return false;
    haptic('heavy');
    if (context) context.loading = true;

    return this.delete()
      .then(() => {
        const discussion = this.discussion();

        discussion.removePost(this.id());

        // If this was the last post in the discussion, then we will assume that
        // the whole discussion was deleted too.
        if (!discussion.postIds().length) {
          app.discussions.removeDiscussion(discussion);

          if (app.viewingDiscussion(discussion)) {
            app.history.back();
          }
        }
      })
      .catch(() => false)
      .then((result) => {
        if (context) context.loading = false;
        m.redraw();

        return result;
      });
  },
};

/**
 * Hides or restores a post, showing it that way while the request runs. If it fails, the post goes
 * back to how it was: `save()` only undoes its own changes, not the ones shown before it.
 */
function saveHidden(post, isHidden, shown) {
  const before = {
    attributes: { hiddenAt: post.attribute('hiddenAt') },
    relationships: { hiddenUser: post.data.relationships?.hiddenUser ?? null },
  };

  post.pushData(shown);

  return post.save({ isHidden }).then(
    () => m.redraw(),
    (error) => {
      post.pushData(before);
      m.redraw();
      throw error;
    }
  );
}

export default PostControls;
