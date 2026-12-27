import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import { jest } from '@jest/globals';
import FlagList from 'ext:flarum/flags/forum/components/FlagList';
import FlagsDropdown from 'ext:flarum/flags/forum/components/FlagsDropdown';
import addMessageFlags from '../../../src/forum/addMessageFlags';

beforeAll(() => {
  bootstrapForum();
  app.boot();
  addMessageFlags();

  // Jest imports Flags' source directly, so nothing registers its list as the
  // forum bundle would; registering it applies the hooks Messages queued for it.
  flarum.reg.add('flarum-flags', 'forum/components/FlagList', FlagList);
});

let load: jest.SpiedFunction<typeof app.messageFlags.load>;

beforeEach(() => {
  app.forum.pushAttributes({ canViewMessageFlags: true });
  load = jest.spyOn(app.messageFlags, 'load').mockResolvedValue();

  // There is no #drawer element here for the drawer's focus trap to hold.
  jest.spyOn(app.drawer.focusTrap, 'activate').mockImplementation(() => {});
  jest.spyOn(app.drawer.focusTrap, 'deactivate').mockImplementation(() => {});
});

afterEach(() => {
  app.drawer.hide();
  jest.restoreAllMocks();
});

/** Creates the flags list, as the open dropdown and the flags page do. */
function showList() {
  const list = new (FlagList as any)();
  list.oninit({ attrs: { state: app.flags } });
}

/** Taps the Flags control in the phone drawer, which opens the flags page. */
function tapInDrawer() {
  const dropdown = Object.create(FlagsDropdown.prototype);
  dropdown.attrs = { state: { load: () => Promise.resolve() } };
  const goToRoute = jest.spyOn(dropdown, 'goToRoute').mockImplementation(() => {});

  app.drawer.show();
  dropdown.onclick();

  return goToRoute;
}

it('loads reported messages when the flags list is shown', () => {
  showList();

  expect(load).toHaveBeenCalledTimes(1);
});

it('loads reported messages once when Flags is tapped in the phone drawer', () => {
  const goToRoute = tapInDrawer();

  expect(goToRoute).toHaveBeenCalledTimes(1);
  expect(load).not.toHaveBeenCalled();

  // The flags page the tap opens shows the list.
  showList();

  expect(load).toHaveBeenCalledTimes(1);
});

it('does not load reported messages for those who may not read them', () => {
  app.forum.pushAttributes({ canViewMessageFlags: false });

  showList();

  expect(load).not.toHaveBeenCalled();
});
