import FormModal, { type IFormModalAttrs } from 'flarum/common/components/FormModal';
import Stream from 'flarum/common/utils/Stream';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import type DialogMessage from '../../common/models/DialogMessage';
export interface IReportMessageModalAttrs extends IFormModalAttrs {
    message: DialogMessage;
}
/** Moderators get only what the reporter chooses to share here. */
export default class ReportMessageModal<CustomAttrs extends IReportMessageModalAttrs = IReportMessageModalAttrs> extends FormModal<CustomAttrs> {
    protected success: boolean;
    protected reason: Stream<string>;
    protected reasonDetail: Stream<string>;
    protected includeContext: Stream<boolean>;
    className(): string;
    title(): string | any[];
    content(): JSX.Element;
    reasons(): ItemList<Mithril.Children>;
    protected reasonOption(value: string, label: Mithril.Children, text?: Mithril.Children): Mithril.Children;
    onsubmit(e: SubmitEvent): void;
}
