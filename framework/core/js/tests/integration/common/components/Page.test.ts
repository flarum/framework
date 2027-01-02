import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import m from 'mithril';
import { app } from '../../../../src/forum';
import Modal from '../../../../src/common/components/Modal';
import Page from '../../../../src/common/components/Page';
import mapRoutes from '../../../../src/common/utils/mapRoutes';

class FirstPage extends Page {
  view() {
    return 'First page';
  }
}

class OtherPage extends Page {
  view() {
    return 'Other page';
  }
}

class BootModal extends Modal {
  className() {
    return '';
  }

  title() {
    return 'Opened at boot';
  }

  content() {
    return null;
  }
}

beforeAll(() => {
  bootstrapForum();
  app.boot();

  // There is no #drawer element for the trap to hold.
  jest.spyOn(app.drawer.focusTrap, 'activate').mockImplementation(() => app.drawer.focusTrap);
  jest.spyOn(app.drawer.focusTrap, 'deactivate').mockImplementation(() => app.drawer.focusTrap);
});

const settle = () => new Promise((resolve) => setTimeout(resolve, 50));

test('a modal and the drawer opened while the first page loads stay open until the next page', async () => {
  let loadFirstPage!: () => void;
  const chunk = new Promise<{ default: typeof FirstPage }>((resolve) => {
    loadFirstPage = () => resolve({ default: FirstPage });
  });

  const root = document.body.appendChild(document.createElement('div'));
  m.route.prefix = '';
  m.route(
    root,
    '/',
    mapRoutes({
      first: { path: '/', component: () => chunk },
      other: { path: '/other', component: OtherPage },
    } as Parameters<typeof mapRoutes>[0])
  );

  app.drawer.show();
  await app.modal.show(BootModal);

  loadFirstPage();
  await settle();

  expect(root.textContent).toBe('First page');
  expect(app.modal.isModalOpen()).toBe(true);
  expect(app.drawer.isOpen()).toBe(true);

  m.route.set('/other');
  await settle();

  expect(root.textContent).toBe('Other page');
  expect(app.modal.isModalOpen()).toBe(false);
  expect(app.drawer.isOpen()).toBe(false);
});
