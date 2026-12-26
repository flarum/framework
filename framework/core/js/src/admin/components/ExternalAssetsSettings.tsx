import app from '../../admin/app';
import Component, { type ComponentAttrs } from '../../common/Component';
import Button from '../../common/components/Button';
import InfoTile from '../../common/components/InfoTile';
import FormSection from './FormSection';
import extractText from '../../common/utils/extractText';
import type Stream from '../../common/utils/Stream';
import type { ExternalAssetAdminItem } from '../AdminApplication';
import type { ExternalAssetSource } from '../../common/ExternalAssetManager';

export interface IExternalAssetsSettingsAttrs extends ComponentAttrs {
  setting: (key: string, fallback?: string) => Stream<string>;
}

/**
 * Renders the External Assets tab inside `AdvancedPage`, allowing admins to
 * inspect and override registered third-party scripts, stylesheets, JSON
 * resources, and generic assets.
 */
export default class ExternalAssetsSettings<
  CustomAttrs extends IExternalAssetsSettingsAttrs = IExternalAssetsSettingsAttrs,
> extends Component<CustomAttrs> {
  overrides(): Record<string, ExternalAssetSource[]> {
    const raw = this.attrs.setting('external_assets_overrides', '{}')();
    if (!raw) return {};

    try {
      const parsed = JSON.parse(raw);
      return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? (parsed as Record<string, ExternalAssetSource[]>) : {};
    } catch {
      return {};
    }
  }

  setOverrides(overrides: Record<string, ExternalAssetSource[]>) {
    this.attrs.setting('external_assets_overrides', '{}')(JSON.stringify(overrides));
  }

  view() {
    const data = app.data.externalAssetsAdmin;

    if (data?.byConfig) {
      return (
        <FormSection className="ExternalAssets-section">
          <div className="Form-group">
            <label>{app.translator.trans('core.admin.advanced.external_assets.config_override.label')}</label>
            <p className="helpText">{app.translator.trans('core.admin.advanced.external_assets.config_override.help')}</p>
            {data.config?.timeout != null && (
              <p className="helpText">
                {app.translator.trans('core.admin.advanced.external_assets.config_override.timeout_label', { timeout: data.config.timeout })}
              </p>
            )}
            {data.config?.overrides && Object.keys(data.config.overrides).length > 0 ? (
              <div className="Form-group">
                <label>{app.translator.trans('core.admin.advanced.external_assets.config_override.overrides_label')}</label>
                <ul className="ExternalAssets-summary">
                  {Object.entries(data.config.overrides).map(([id, sources]) => (
                    <li>
                      <code>{id}</code>: {sources.map((s) => s.url).join(', ')}
                    </li>
                  ))}
                </ul>
              </div>
            ) : null}
          </div>
        </FormSection>
      );
    }

    const assets = data?.assets ?? [];
    const overrides = this.overrides();

    return (
      <FormSection className="ExternalAssets-section">
        <div className="Form-group">
          <label>{app.translator.trans('core.admin.advanced.external_assets.assets_heading')}</label>
          <p className="helpText">{app.translator.trans('core.admin.advanced.external_assets.assets_help')}</p>

          {assets.length === 0 ? (
            <InfoTile className="ExternalAssets-empty" icon="fas fa-globe">
              {app.translator.trans('core.admin.advanced.external_assets.empty_text')}
            </InfoTile>
          ) : (
            this.groups(assets).map(({ key, title, items }) => (
              <div className="ExternalAssets-group" data-extension={key || 'core'} key={key || 'core'}>
                <div className="ExternalAssets-groupHeader">{title}</div>
                <div className="ExternalAssets-list">{items.map((asset) => this.assetCard(asset, overrides))}</div>
              </div>
            ))
          )}
        </div>
      </FormSection>
    );
  }

  groups(assets: ExternalAssetAdminItem[]): Array<{ key: string; title: string; items: ExternalAssetAdminItem[] }> {
    const groups = new Map<string, ExternalAssetAdminItem[]>();

    for (const asset of assets) {
      const key = asset.extension ?? '';
      const list = groups.get(key) ?? [];
      list.push(asset);
      groups.set(key, list);
    }

    return Array.from(groups.entries()).map(([key, items]) => ({
      key,
      title: key
        ? app.data.extensions?.[key]?.extra?.['flarum-extension']?.title || key
        : extractText(app.translator.trans('core.admin.advanced.external_assets.core_group_label')),
      items,
    }));
  }

  assetCard(asset: ExternalAssetAdminItem, overrides: Record<string, ExternalAssetSource[]>) {
    const customSources = overrides[asset.id];
    const isCustomized = Array.isArray(customSources);

    const updateSources = (sources: ExternalAssetSource[]) => {
      const latest = this.overrides();
      this.setOverrides({ ...latest, [asset.id]: sources });
    };

    const currentSources = () => this.overrides()[asset.id] ?? [];
    const fallbackCount = Math.max(0, asset.defaultSources.length - 1);

    return (
      <div className="ExternalAssets-card" data-asset-id={asset.id} key={asset.id}>
        <div className="ExternalAssets-cardHeader">
          <div className="ExternalAssets-meta">
            <strong>{asset.label || asset.id}</strong>
            {asset.label && <code>{asset.id}</code>}
            <code className="ExternalAssets-type">{asset.type}</code>
          </div>

          <div className="ExternalAssets-actions">
            {isCustomized ? (
              <Button
                className="Button ExternalAssets-reset"
                icon="fas fa-undo"
                onclick={() => {
                  const next = { ...this.overrides() };
                  delete next[asset.id];
                  this.setOverrides(next);
                }}
              >
                {app.translator.trans('core.admin.advanced.external_assets.reset_button')}
              </Button>
            ) : (
              <Button
                className="Button ExternalAssets-customize"
                icon="fas fa-pen"
                onclick={() => updateSources(asset.defaultSources.map((source) => ({ ...source })))}
              >
                {app.translator.trans('core.admin.advanced.external_assets.customize_button')}
              </Button>
            )}
          </div>
        </div>

        {isCustomized ? (
          <>
            <ul className="ExternalAssets-defaultList">
              {asset.defaultSources.map((source) => (
                <li>{source.url}</li>
              ))}
            </ul>
            {customSources.map((source, index) => {
              const safeId = asset.id.replace(/[^a-zA-Z0-9_-]/g, '-');
              const urlId = `external-assets-url-${safeId}-${index}`;
              const sriId = `external-assets-sri-${safeId}-${index}`;

              return (
                <div className="ExternalAssets-sourceRow" key={index}>
                  <div className="ExternalAssets-field">
                    <label className="ExternalAssets-fieldLabel" for={urlId}>
                      {app.translator.trans('core.admin.advanced.external_assets.url_label')}
                    </label>
                    <input
                      id={urlId}
                      className="FormControl ExternalAssets-url"
                      type="text"
                      autocorrect="off"
                      autocapitalize="none"
                      spellcheck={false}
                      value={source.url}
                      placeholder={app.translator.trans('core.admin.advanced.external_assets.url_placeholder', {}, true)}
                      oninput={(e: InputEvent) => {
                        const next = currentSources().map((item, i) => (i === index ? { ...item, url: (e.target as HTMLInputElement).value } : item));
                        updateSources(next);
                      }}
                    />
                  </div>
                  <div className="ExternalAssets-field">
                    <label className="ExternalAssets-fieldLabel" for={sriId}>
                      {app.translator.trans('core.admin.advanced.external_assets.sri_label')}
                    </label>
                    <input
                      id={sriId}
                      className="FormControl ExternalAssets-sri"
                      type="text"
                      autocorrect="off"
                      autocapitalize="none"
                      spellcheck={false}
                      value={source.integrity || ''}
                      placeholder={app.translator.trans('core.admin.advanced.external_assets.sri_placeholder', {}, true)}
                      oninput={(e: InputEvent) => {
                        const integrity = (e.target as HTMLInputElement).value.trim();
                        const next = currentSources().map((item, i) => {
                          if (i !== index) return item;
                          const updated: ExternalAssetSource = { url: item.url };
                          if (integrity) updated.integrity = integrity;
                          return updated;
                        });
                        updateSources(next);
                      }}
                    />
                  </div>
                  <div className="ExternalAssets-rowActions">
                    <Button
                      className="Button Button--icon ExternalAssets-moveUp"
                      icon="fas fa-arrow-up"
                      disabled={index === 0}
                      aria-label={app.translator.trans('core.admin.advanced.external_assets.move_up_label', {}, true)}
                      onclick={() => {
                        const next = [...currentSources()];
                        [next[index - 1], next[index]] = [next[index], next[index - 1]];
                        updateSources(next);
                      }}
                    />
                    <Button
                      className="Button Button--icon ExternalAssets-moveDown"
                      icon="fas fa-arrow-down"
                      disabled={index === customSources.length - 1}
                      aria-label={app.translator.trans('core.admin.advanced.external_assets.move_down_label', {}, true)}
                      onclick={() => {
                        const next = [...currentSources()];
                        [next[index], next[index + 1]] = [next[index + 1], next[index]];
                        updateSources(next);
                      }}
                    />
                    <Button
                      className="Button Button--icon ExternalAssets-removeSource"
                      icon="fas fa-trash"
                      disabled={customSources.length <= 1}
                      aria-label={app.translator.trans('core.admin.advanced.external_assets.remove_source_label', {}, true)}
                      onclick={() => updateSources(currentSources().filter((_, i) => i !== index))}
                    />
                  </div>
                </div>
              );
            })}

            <div>
              <Button
                className="Button ExternalAssets-addFallback"
                icon="fas fa-plus"
                onclick={() => updateSources([...currentSources(), { url: '' }])}
              >
                {app.translator.trans('core.admin.advanced.external_assets.add_fallback_button')}
              </Button>
            </div>
          </>
        ) : (
          <div className="ExternalAssets-defaultPreview">
            <span>{asset.defaultSources[0]?.url}</span>
            {fallbackCount > 0 && (
              <span className="helpText">{app.translator.trans('core.admin.advanced.external_assets.fallback_count', { count: fallbackCount })}</span>
            )}
          </div>
        )}
      </div>
    );
  }
}
