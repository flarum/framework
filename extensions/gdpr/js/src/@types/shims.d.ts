import type ErasureRequest from '../common/models/ErasureRequest';
import type ErasureRequestsListState from '../forum/states/ErasureRequestsListState';
import type ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';

declare module 'flarum/forum/ForumApplication' {
  export default interface ForumApplication {
    erasureRequests: ErasureRequestsListState;
  }
}

declare module 'flarum/common/models/User' {
  export default interface User {
    canModerateExports(): boolean;
    anonymized(): boolean;
    erasureRequest(): ErasureRequest | false | undefined;
  }
}

declare module 'flarum/forum/components/SettingsPage' {
  export default interface SettingsPage {
    dataItems(): ItemList<Mithril.Children>;
  }
}
