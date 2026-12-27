import ItemList from '../../common/utils/ItemList';
import type { AlertAttrs } from '../../common/components/Alert';
import type Mithril from 'mithril';
export interface QueueHealthAlert {
    alert: AlertAttrs;
    content: Mithril.Children;
}
/**
 * @param includeSyncInDebug Debug mode usually means a local install, where `sync` is fine.
 */
export declare function queueHealthAlerts(includeSyncInDebug?: boolean): ItemList<QueueHealthAlert>;
