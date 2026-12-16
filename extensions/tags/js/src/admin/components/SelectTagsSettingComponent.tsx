import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import tagsLabel from '../../common/helpers/tagsLabel';

import type { CommonFieldOptions } from 'flarum/common/components/FormGroup';
import type Stream from 'flarum/common/utils/Stream';
import type { ITagSelectionModalAttrs } from '../../common/components/TagSelectionModal';
import type Mithril from 'mithril';
import type Tag from '../../common/models/Tag';

export interface SelectTagsSettingComponentOptions extends CommonFieldOptions {
  type: 'flarum-tags.select-tags';
  options?: ITagSelectionModalAttrs;
}

export interface SelectTagsSettingComponentAttrs extends SelectTagsSettingComponentOptions {
  settingValue: Stream<string>;
}

export default class SelectTagsSettingComponent<
  CustomAttrs extends SelectTagsSettingComponentAttrs = SelectTagsSettingComponentAttrs,
> extends Component<CustomAttrs> {
  protected tags: Tag[] = [];
  protected loaded = false;
  protected loadFailed = false;

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    app.tagList.load(['parent']).then(
      (tags) => {
        const value = JSON.parse(this.attrs.settingValue() || '[]');

        this.tags = tags.filter((tag) => value.includes(tag.id()));
        this.loaded = true;
        m.redraw();
      },
      () => {
        this.loadFailed = true;
        m.redraw();
      }
    );
  }

  view() {
    return (
      <div className="Form-group SelectTagsSettingComponent">
        <label>{this.attrs.label}</label>
        {this.attrs.help && <p className="helpText">{this.attrs.help}</p>}
        {this.loadFailed ? (
          <p className="helpText SelectTagsSettingComponent-error">{app.translator.trans('core.lib.error.generic_message')}</p>
        ) : !this.loaded ? (
          <LoadingIndicator size="small" display="inline" />
        ) : (
          <Button
            className="Button Button--text"
            onclick={() =>
              app.modal.show(() => import('../../common/components/TagSelectionModal'), {
                selectedTags: this.tags,
                onsubmit: (tags: Tag[]) => {
                  this.tags = tags;
                  this.attrs.settingValue(JSON.stringify(tags.map((tag) => tag.id())));
                },
                ...this.attrs.options,
              })
            }
          >
            {!!this.tags.length ? (
              tagsLabel(this.tags)
            ) : (
              <span className="TagLabel untagged">{app.translator.trans('flarum-tags.admin.settings.button_text')}</span>
            )}
          </Button>
        )}
      </div>
    );
  }
}
