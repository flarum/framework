import AdminPage from './AdminPage';
import type { IPageAttrs } from '../../common/components/Page';
import type { AlertIdentifier } from '../../common/states/AlertManagerState';
import type Mithril from 'mithril';
import type { SettingsTabConfig } from '../utils/AdminRegistry';
import ItemList from '../../common/utils/ItemList';
export interface MailSettings {
    data: {
        attributes: {
            fields: Record<string, any>;
            sending: boolean;
            errors: any[];
            canReceiveWebhooks: boolean;
            canProvisionWebhooks: boolean;
            webhookUrl: string | null;
        };
    };
}
export default class MailPage<CustomAttrs extends IPageAttrs = IPageAttrs> extends AdminPage<CustomAttrs> {
    sendingTest: boolean;
    status?: {
        sending: boolean;
        errors: any;
        canReceiveWebhooks: boolean;
        canProvisionWebhooks: boolean;
        webhookUrl: string | null;
    };
    driverFields?: Record<string, any>;
    testEmailSuccessAlert?: AlertIdentifier;
    provisioningWebhook: boolean;
    oninit(vnode: Mithril.Vnode<CustomAttrs, this>): void;
    headerInfo(): {
        className: string;
        icon: string;
        title: string | any[];
        description: string | any[];
    };
    refresh(): void;
    content(vnode: Mithril.Vnode<CustomAttrs, this>): Mithril.Children | JSX.Element;
    settingsTabs(): SettingsTabConfig[];
    pageItems(): ItemList<Mithril.Children>;
    sectionItems(): ItemList<Mithril.Children>;
    notSendingAlert(): Mithril.Children;
    testMailSection(): Mithril.Children;
    /**
     * The description of a driver's settings, if it has one.
     */
    driverDescription(driver: string): Mithril.Children;
    bounceHandlingForm(): Mithril.Children;
    mailSettingItems(): ItemList<Mithril.Children>;
    sendTestEmail(): void;
    provisionWebhook(unregister: boolean): void;
    onsaved(): void;
    static register(): void;
}
