import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { app } from '../../../../src/forum';
import SignUpModal from '../../../../src/forum/components/SignUpModal';
import { ColorScheme } from '../../../../src/common/components/ThemeMode';
import Stream from '../../../../src/common/utils/Stream';

beforeAll(() => bootstrapForum());

function submitData(): Record<string, unknown> {
  const modal = new SignUpModal();

  (modal as any).attrs = {};
  modal.username = Stream('ada');
  modal.email = Stream('ada@machine.local');
  modal.password = Stream('too-obscure');

  return modal.submitData();
}

describe('SignUpModal', () => {
  beforeAll(() => app.boot());

  beforeEach(() => {
    app.allowUserColorScheme = true;
    app.colorScheme = ColorScheme.Auto;
    app.forum.pushAttributes({ colorScheme: ColorScheme.Auto });
  });

  test('carries the colour scheme a guest chose into the new account', () => {
    app.colorScheme = ColorScheme.LightHighContrast;

    expect(submitData()).toEqual({
      username: 'ada',
      email: 'ada@machine.local',
      password: 'too-obscure',
      colorScheme: ColorScheme.LightHighContrast,
    });
  });

  test('sends no colour scheme when the guest is on the default', () => {
    expect(submitData()).not.toHaveProperty('colorScheme');
  });

  test('sends no colour scheme when the guest is on a default other than the system', () => {
    app.forum.pushAttributes({ colorScheme: ColorScheme.Light });
    app.colorScheme = ColorScheme.Light;

    expect(submitData()).not.toHaveProperty('colorScheme');
  });

  test('tells a choice to follow the system apart from no choice', () => {
    app.forum.pushAttributes({ colorScheme: ColorScheme.Light });

    expect(submitData()).toHaveProperty('colorScheme', 'system');
  });

  test('sends no colour scheme when the forum does not let users choose', () => {
    app.allowUserColorScheme = false;
    app.colorScheme = ColorScheme.Dark;

    expect(submitData()).not.toHaveProperty('colorScheme');
  });
});
