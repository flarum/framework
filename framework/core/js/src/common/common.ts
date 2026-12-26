import './extend';
import './extenders';

import './states/PaginatedListState';
import './states/AlertManagerState';
import './states/ModalManagerState';
import './states/PageState';
import './states/SearchState';

import './utils/AutocompleteReader';
import './utils/GambitsAutocomplete';
import './utils/isObject';
import './utils/mixin';
import './utils/insertText';
import './utils/withIconImage';
import './utils/styleSelectedText';
import './utils/Drawer';
import './utils/anchorScroll';
import './utils/RequestError';
import './utils/abbreviateNumber';
import './utils/escapeRegExp';
import './utils/parseSearchText';
import './utils/string';
import './utils/throttleDebounce';
import './utils/sortGroups';
import './utils/Stream';
import './utils/SubtreeRetainer';
import './utils/setRouteWithForcedRefresh';
import './utils/extract';
import './utils/ScrollListener';
import './utils/stringToColor';
import './utils/subclassOf';
import './utils/patchMithril';
import './utils/classList';
import './utils/extractText';
import './utils/formatNumber';
import './utils/formatAmount';
import './utils/mapRoutes';
import './utils/withAttr';
import './utils/focusTrap';
import './utils/isDark';
import './utils/KeyboardNavigatable';
import './utils/generateElementId';
import './utils/haptic';

import './models/Notification';
import './models/User';
import './models/Post';
import './models/Discussion';
import './models/Group';
import './models/Forum';

import './components/AlertManager';
import './components/Page';
import './components/Switch';
import './components/Badge';
import './components/Icon';
import './components/LoadingIndicator';
import './components/Placeholder';
import './components/Separator';
import './components/Dropdown';
import './components/InfoTile';
import './components/DetailedDropdownItem';
import './components/SplitDropdown';
import './components/RequestErrorModal';
import './components/FieldSet';
import './components/Select';
import './components/Navigation';
import './components/Alert';
import './components/LabelValue';
import './components/Link';
import './components/LinkButton';
import './components/Checkbox';
import './components/Input';
import './components/ColorPreviewInput';
import './components/IconImageInput';
import './states/IconImageState';
import './components/IconInput';
import './components/SelectDropdown';
import './components/ModalManager';
import './components/Button';
import './components/Modal';
import './components/FormModal';
import './components/GroupBadge';
import './components/GroupSelector';
import './components/UserSelectionModal';
import './components/TextEditor';
import './components/TextEditorButton';
import './components/Tooltip';
import './components/AutocompleteDropdown';
import './components/GambitsAutocompleteDropdown';
import './components/UploadImageButton';
import './components/FormGroup';
import './components/IPAddress';

import './helpers/fullTime';
import './components/Avatar';
import './helpers/humanTime';
import './helpers/punctuateSeries';
import './helpers/highlight';
import './helpers/username';
import './helpers/userOnline';
import './helpers/listItems';
import './helpers/textContrastClass';

import './query/IGambit';

import './resolvers/DefaultResolver';

import './Component';
import './Translator';
import './Model';
import './Application';
import './ExternalAssetManager';
import './Fragment';

// Split into chunks of their own, in both the forum and the admin, and loaded
// when first imported, by core or an extension:
//
//     const { default: readEventStream } = await import('flarum/common/utils/readEventStream');
export const lazyModules = [() => import('./utils/readEventStream')];
