/**
 * The resource tables and their list states, as one async chunk: import this module on demand. An
 * extension can extend a table by its path before it has loaded, e.g.
 * `extend('flarum/admin/components/resource/ResourceTable', 'columns', ...)`.
 */
import ResourceTable from './ResourceTable';
import UserListTable from '../UserListTable';
import AccessTokenTable from '../AccessTokenTable';
import ResourceListState from '../../../common/resource/ResourceListState';
import AccessTokenListState from '../../states/AccessTokenListState';

export { ResourceTable, UserListTable, AccessTokenTable, ResourceListState, AccessTokenListState };
