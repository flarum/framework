import type Mithril from 'mithril';
import Component, { ComponentAttrs } from '../Component';
export interface IColorPreviewInputAttrs extends ComponentAttrs {
    value: string;
    id?: string;
    type?: string;
    onchange?: (event: {
        target: {
            value: string;
        };
    }) => void;
}
export default class ColorPreviewInput<CustomAttributes extends IColorPreviewInputAttrs = IColorPreviewInputAttrs> extends Component<CustomAttributes> {
    protected field?: Mithril.Vnode & {
        dom?: HTMLInputElement;
    };
    protected keydownListener: (event: KeyboardEvent) => void;
    oncreate(vnode: Mithril.VnodeDOM<CustomAttributes, this>): void;
    onupdate(vnode: Mithril.VnodeDOM<CustomAttributes, this>): void;
    view(vnode: Mithril.Vnode<CustomAttributes, this>): JSX.Element;
    protected listenForKeys(): void;
    protected handleKeydown(event: KeyboardEvent): void;
    protected correctsOnKey(event: KeyboardEvent): boolean;
    protected textField(): HTMLInputElement | undefined;
    protected correct(input?: HTMLInputElement | undefined): void;
    protected correctedValue(value: string): string;
}
