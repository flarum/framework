import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import { jest } from '@jest/globals';
import FlagsDropdown from 'ext:flarum/flags/forum/components/FlagsDropdown';
import addMessageFlags from '../../../src/forum/addMessageFlags';

beforeAll(() => {
  bootstrapForum();
  app.boot();
  addMessageFlags();
});

beforeEach(() => {
  app.forum.pushAttributes({ canViewMessageFlags: true });

  // There is no #drawer element here for the drawer's focus trap to hold.
  jest.spyOn(app.drawer.focusTrap, 'activate').mockImplementation(() => {});
  jest.spyOn(app.drawer.focusTrap, 'deactivate').mockImplementation(() => {});
});

afterEach(() => {
  app.drawer.hide();
  jest.restoreAllMocks();
});

/** Taps the Flags control, as in the header (desktop) or in the phone drawer. */
function tap(inDrawer: boolean) {
  const load = jest.spyOn(app.messageFlags, 'load').mockResolvedValue();
  const dropdown = Object.create(FlagsDropdown.prototype);
  dropdown.attrs = { state: { load: () => Promise.resolve() } };
  const goToRoute = jest.spyOn(dropdown, 'goToRoute').mockImplementation(() => {});

  if (inDrawer) app.drawer.show();
  dropdown.onclick();

  return { load, goToRoute };
}

it('loads reported messages when the dropdown opens', () => {
  const { load, goToRoute } = tap(false);

  expect(load).toHaveBeenCalledTimes(1);
  expect(goToRoute).not.toHaveBeenCalled();
});

// The flags page loads them itself. Tapping Flags in the drawer also closes the
// drawer before this extension's code runs, so it must not read the drawer then.
it('leaves reported messages to the flags page when tapped in the phone drawer', () => {
  const { load, goToRoute } = tap(true);

  expect(goToRoute).toHaveBeenCalledTimes(1);
  expect(load).not.toHaveBeenCalled();
});

it('does not load reported messages for those who may not read them', () => {
  app.forum.pushAttributes({ canViewMessageFlags: false });

  expect(tap(false).load).not.toHaveBeenCalled();
});
