import type { IInternalModalAttrs } from 'flarum/common/components/Modal';
import ItemList from 'flarum/common/utils/ItemList';
import Stream from 'flarum/common/utils/Stream';
import type Mithril from 'mithril';
import ErasureRequest from 'src/common/models/ErasureRequest';
import FormModal from 'flarum/common/components/FormModal';
export interface IProcessErasureRequestModalAttrs extends IInternalModalAttrs {
    request: ErasureRequest;
}
export default class ProcessErasureRequestModal<CustomAttrs extends IProcessErasureRequestModalAttrs = IProcessErasureRequestModalAttrs> extends FormModal<CustomAttrs> {
    comments: Stream<string>;
    loadingAnonymization: boolean;
    loadingDeletion: boolean;
    request: ErasureRequest;
    /**
     * Whether a failed attempt may have changed whose choice is kept.
     */
    protected outdated: boolean;
    oninit(vnode: Mithril.Vnode<CustomAttrs, this>): void;
    className(): string;
    title(): string | any[];
    content(): JSX.Element;
    fields(): ItemList<Mithril.Children>;
    /**
     * The method the scheduled task will use instead of the default one.
     */
    keptMode(request: ErasureRequest): Mithril.Children;
    protected sending(): boolean;
    process(mode: string): Promise<void>;
    protected refreshRequest(): void;
}
