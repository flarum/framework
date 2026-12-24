import app from 'flarum/admin/app';
import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import Placeholder from 'flarum/common/components/Placeholder';
import withAttr from 'flarum/common/utils/withAttr';
import Form from 'flarum/common/components/Form';
import FormSectionGroup from 'flarum/admin/components/FormSectionGroup';
import FormSection from 'flarum/admin/components/FormSection';
import SettingsSection from 'flarum/admin/components/SettingsSection';
import ItemList from 'flarum/common/utils/ItemList';
import extractText from 'flarum/common/utils/extractText';

import EditTagModal from './EditTagModal';
import tagIcon from '../../common/helpers/tagIcon';
import sortTags from '../../common/utils/sortTags';

function tagItem(tag) {
  return (
    <li data-id={tag.id()} style={{ color: tag.color() }}>
      <div className="TagListItem-info">
        {tagIcon(tag)}
        <span className="TagListItem-name">{tag.name()}</span>
        <Button
          className="Button Button--link"
          icon="fas fa-pencil-alt"
          aria-label={app.translator.trans('flarum-tags.admin.tags.edit_tag_label', { tag: tag.name() })}
          onclick={() => app.modal.show(EditTagModal, { model: tag })}
        />
      </div>
      {tag.isPrimaryParent() && (
        <ol className="TagListItem-children TagList">
          {sortTags(app.store.all('tags'))
            .filter((child) => child.parent() === tag)
            .map(tagItem)}
        </ol>
      )}
    </li>
  );
}

export default class TagsPage extends ExtensionPage {
  oninit(vnode) {
    super.oninit(vnode);

    // A regular redraw won't work here, because sortable has mucked around
    // with the DOM which will confuse Mithril's diffing algorithm. Instead
    // we force a full reconstruction of the DOM by changing the key, which
    // makes mithril completely re-render the component on redraw.
    this.forcedRefreshKey = 0;

    this.loading = true;
    this.loadFailed = false;

    // Lazy-load sortablejs (~120KB) so it only ships when this page is opened, but
    // resolve it up front (alongside the tag load) so onListOnCreate can attach it
    // synchronously once the list renders — keeping the original drag behaviour.
    // We reuse core's loadSortable chunk rather than bundling our own copy.
    Promise.all([app.tagList.load(['parent']), import('flarum/admin/utils/loadSortable')]).then(
      ([, sortableModule]) => {
        this.sortable = sortableModule.default;
        this.loading = false;

        m.redraw();
      },
      () => {
        this.loading = false;
        this.loadFailed = true;

        m.redraw();
      }
    );
  }

  /**
   * The Tags tab (the tag tree) first, then the tag settings, then core's Permissions tab.
   */
  pageTabItems() {
    const items = super.pageTabItems();
    const unsaved = this.isChanged() > 0;

    items.add('tags', { id: 'tags', label: app.translator.trans('flarum-tags.admin.tabs.tags'), icon: 'fas fa-tags' }, 100);
    items.add(
      'settings',
      {
        id: 'settings',
        label: app.translator.trans('flarum-tags.admin.tabs.settings'),
        icon: 'fas fa-sliders-h',
        indicator: unsaved,
        indicatorLabel: unsaved ? extractText(app.translator.trans('core.admin.extension.unsaved_changes')) : undefined,
      },
      50
    );

    return items;
  }

  pageTabContent(tab, vnode) {
    if (tab === 'tags') return this.content(vnode);
    if (tab === 'settings') return this.settingsContent();

    return super.pageTabContent(tab, vnode);
  }

  /**
   * The tag tree: primary and secondary tags, each with a create button.
   */
  content() {
    if (this.loading) {
      return <LoadingIndicator />;
    }

    if (this.loadFailed) {
      return <Placeholder text={app.translator.trans('core.lib.error.generic_message')} />;
    }

    const tags = sortTags(app.store.all('tags').filter((tag) => !tag.parent()));

    return (
      <div className="TagsContent">
        <div className="TagsContent-list" key={this.forcedRefreshKey} oncreate={this.onListOnCreate.bind(this)}>
          <FormSectionGroup>
            <FormSection className="TagGroup" label={app.translator.trans('flarum-tags.admin.tags.primary_heading')}>
              <ol className="TagList TagList--primary">{tags.filter((tag) => tag.isPrimaryParent()).map(tagItem)}</ol>
              <Button className="Button TagList-button" icon="fas fa-plus" onclick={() => app.modal.show(EditTagModal, { primary: true })}>
                {app.translator.trans('flarum-tags.admin.tags.create_primary_tag_button')}
              </Button>
            </FormSection>

            <FormSection className="TagGroup TagGroup--secondary" label={app.translator.trans('flarum-tags.admin.tags.secondary_heading')}>
              <ul className="TagList TagList--secondary">
                {tags
                  .filter((tag) => tag.isSecondary())
                  .sort((a, b) => a.name().localeCompare(b.name()))
                  .map(tagItem)}
              </ul>
              <Button className="Button TagList-button" icon="fas fa-plus" onclick={() => app.modal.show(EditTagModal, { primary: false })}>
                {app.translator.trans('flarum-tags.admin.tags.create_secondary_tag_button')}
              </Button>
            </FormSection>
          </FormSectionGroup>
          <div className="TagsContent-footer">
            <p>{app.translator.trans('flarum-tags.admin.tags.about_tags_text')}</p>
          </div>
        </div>
      </div>
    );
  }

  /**
   * The tag settings, saved with the page's own settings streams.
   */
  settingsContent() {
    return (
      <div className="ExtensionPage-settings TagSettings">
        <Form className="AdminPage-settingsForm AdminPage-settingsForm--sectioned">
          {this.settingsItems().toArray()}
          <div className="Form-group Form-controls">
            {this.submitButton()}
            {this.resetButton()}
          </div>
        </Form>
      </div>
    );
  }

  /**
   * The sections on the Settings tab.
   */
  settingsItems() {
    const items = new ItemList();

    const primaryLabel = app.translator.trans('flarum-tags.admin.tag_settings.required_primary_heading');
    const secondaryLabel = app.translator.trans('flarum-tags.admin.tag_settings.required_secondary_heading');

    const minPrimaryTags = this.setting('flarum-tags.min_primary_tags', 0, primaryLabel);
    const maxPrimaryTags = this.setting('flarum-tags.max_primary_tags', 0, primaryLabel);

    const minSecondaryTags = this.setting('flarum-tags.min_secondary_tags', 0, secondaryLabel);
    const maxSecondaryTags = this.setting('flarum-tags.max_secondary_tags', 0, secondaryLabel);

    items.add(
      'requirements',
      <SettingsSection
        id="flarum-tags-section-requirements"
        icon="fas fa-tasks"
        label={app.translator.trans('flarum-tags.admin.sections.requirements.label')}
        description={app.translator.trans('flarum-tags.admin.sections.requirements.description')}
      >
        <div className="Form-group">
          <label>{primaryLabel}</label>
          <div className="helpText">{app.translator.trans('flarum-tags.admin.tag_settings.required_primary_text')}</div>
          <div className="TagSettings-rangeInput">
            <input
              className="FormControl"
              type="number"
              min="0"
              value={minPrimaryTags()}
              oninput={withAttr('value', this.setMinTags.bind(this, minPrimaryTags, maxPrimaryTags))}
            />
            {app.translator.trans('flarum-tags.admin.tag_settings.range_separator_text')}
            <input className="FormControl" type="number" min={minPrimaryTags()} bidi={maxPrimaryTags} />
          </div>
        </div>
        <div className="Form-group">
          <label>{secondaryLabel}</label>
          <div className="helpText">{app.translator.trans('flarum-tags.admin.tag_settings.required_secondary_text')}</div>
          <div className="TagSettings-rangeInput">
            <input
              className="FormControl"
              type="number"
              min="0"
              value={minSecondaryTags()}
              oninput={withAttr('value', this.setMinTags.bind(this, minSecondaryTags, maxSecondaryTags))}
            />
            {app.translator.trans('flarum-tags.admin.tag_settings.range_separator_text')}
            <input className="FormControl" type="number" min={minSecondaryTags()} bidi={maxSecondaryTags} />
          </div>
        </div>
      </SettingsSection>,
      100
    );

    return items;
  }

  onListOnCreate(vnode) {
    this.$('.TagList')
      .get()
      .map((e) => {
        this.sortable.create(e, {
          group: 'tags',
          // Secondary tags have no stored order: they are always listed by
          // name. They can still be dragged to and from the other lists.
          sort: !e.classList.contains('TagList--secondary'),
          delay: 50,
          delayOnTouchOnly: true,
          touchStartThreshold: 5,
          animation: 150,
          swapThreshold: 0.65,
          dragClass: 'sortable-dragging',
          ghostClass: 'sortable-placeholder',
          onSort: (e) => this.onSortUpdate(e),
        });
      });
  }

  setMinTags(minTags, maxTags, value) {
    minTags(value);
    maxTags(Math.max(value, maxTags()));
  }

  onSortUpdate(e) {
    // If we've moved a tag from 'primary' to 'secondary', then we'll update
    // its attributes in our local store so that when we redraw the change
    // will be made.
    if (e.from instanceof HTMLOListElement && e.to instanceof HTMLUListElement) {
      app.store.getById('tags', e.item.getAttribute('data-id')).pushData({
        attributes: {
          position: null,
          isPrimary: false,
          isChild: false,
        },
        relationships: { parent: null },
      });
    }

    // Construct an array of primary tag IDs and their children, in the same
    // order that they have been arranged in.
    const order = this.$('.TagList--primary > li')
      .map(function () {
        return {
          id: $(this).data('id'),
          children: $(this)
            .find('li')
            .map(function () {
              return $(this).data('id');
            })
            .get(),
        };
      })
      .get();

    // Now that we have an accurate representation of the order which the
    // primary tags are in, we will update the tag attributes in our local
    // store to reflect this order.
    order.forEach((tag, i) => {
      const parent = app.store.getById('tags', tag.id);
      parent.pushData({
        attributes: {
          position: i,
          isPrimary: true,
          isChild: false,
        },
        relationships: { parent: null },
      });

      tag.children.forEach((child, j) => {
        app.store.getById('tags', child).pushData({
          attributes: {
            position: j,
            isPrimary: true,
            isChild: true,
          },
          relationships: { parent },
        });
      });
    });

    app.request({
      url: app.forum.attribute('apiUrl') + '/tags/order',
      method: 'POST',
      body: { order },
    });

    this.forcedRefreshKey++;
    m.redraw();
  }
}
