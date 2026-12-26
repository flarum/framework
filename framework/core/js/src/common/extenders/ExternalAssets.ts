import type IExtender from './IExtender';
import type { IExtensionModule } from './IExtender';
import type Application from '../Application';
import type { ExternalAssetLoader } from '../ExternalAssetManager';

export default class ExternalAssets implements IExtender {
  private readonly loaders: Array<{ type: string; loader: ExternalAssetLoader<any> }> = [];

  /**
   * Register a custom external asset loader mode (e.g. 'wasm', 'font', 'esm')
   * for use with `Extend\ExternalAssets::register(...)` and `app.externalAssets.load()`.
   */
  loader<T = unknown>(type: string, loader: ExternalAssetLoader<T>): this {
    this.loaders.push({ type, loader });

    return this;
  }

  extend(app: Application, _extension: IExtensionModule): void {
    for (const { type, loader } of this.loaders) {
      app.externalAssets.registerLoader(type, loader);
    }
  }
}
