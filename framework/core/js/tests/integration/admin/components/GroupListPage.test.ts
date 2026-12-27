import { jest } from '@jest/globals';
import { app } from '../../../../src/admin';
import AdminNav from '../../../../src/admin/components/AdminNav';
import GroupListPage from '../../../../src/admin/components/GroupListPage';
import GroupsDefinition from '../../../../src/admin/resource/definitions/GroupsDefinition';
import ResourceActionModal from '../../../../src/admin/components/resource/ResourceActionModal';
import ResourceDeleteModal from '../../../../src/admin/components/resource/ResourceDeleteModal';
import ResourceFormModal from '../../../../src/admin/components/resource/ResourceFormModal';
import type Group from '../../../../src/common/models/Group';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import type { ResourceDescriptor } from '../../../../src/common/resource/types';
import { bootAdmin, flush, modalAttrs, occurrences, refuse, render, renderPage, schemaDocument } from '../../../unit/common/resource/fixtures';
import groupsDescriptor from '../../../fixtures/descriptors/groups.json';

const API = 'https://example.test/api';

function groupDoc(id: string, nameSingular: string, attributes: Record<string, unknown> = {}) {
  return { type: 'groups', id, attributes: { nameSingular, namePlural: `${nameSingular}s`, canEdit: true, canDelete: true, ...attributes } };
}

describe('GroupListPage', () => {
  let request: jest.Mock<any>;

  function requests(method: string): any[] {
    return request.mock.calls.map(([options]: any) => options).filter((options: any) => (options.method ?? 'GET') === method);
  }

  const listRequests = () => requests('GET').filter((options) => options.url === `${API}/groups`);

  const rendered = async () => (await renderPage(GroupListPage)).out;

  function lastModalAttrs(): any {
    return (app.modal.show as jest.Mock<any>).mock.calls.at(-1)![1];
  }

  async function submit(out: any) {
    out.trigger('form', 'submit', {} as Event);
    await flush();
    await flush();
    await flush();
    out.redraw();
  }

  beforeAll(() => bootAdmin());

  beforeEach(() => {
    clearDescriptorCache();
    window.localStorage.clear();
    window.history.replaceState(null, '', '/admin#/groups');
    app.store.all<Group>('groups').forEach((group) => app.store.remove(group));

    request = jest.fn(async ({ url, method, body }: any) => {
      if (url.includes('/resource-schemas/')) return schemaDocument(groupsDescriptor as ResourceDescriptor, 'groups');

      if (url.endsWith('/icon-image')) {
        const iconImageUrl = method === 'POST' ? 'https://example.test/icons/new.webp' : null;

        return { data: { type: 'groups', id: url.split('/').at(-2), attributes: { iconImageUrl } } };
      }

      if (method === 'POST') return { data: groupDoc('20', 'Tester', body.data.attributes) };
      if (method === 'DELETE') return null;

      return {
        data: [
          groupDoc('1', 'Admin', { canDelete: false }),
          groupDoc('4', 'Mod', { iconImageUrl: 'https://example.test/icons/4.webp' }),
          groupDoc('10', 'Ninja'),
        ],
        links: {},
      };
    });
    app.request = request as any;
    app.modal.show = jest.fn() as any;
    URL.createObjectURL = jest.fn(() => 'blob:preview') as any;
    URL.revokeObjectURL = jest.fn() as any;
  });

  test('it is a core route linked in the nav', () => {
    expect(app.routes.groups).toMatchObject({ path: '/groups', component: GroupListPage });
    expect(new AdminNav().items().has('groups')).toBe(true);
  });

  test('it lists every group in one request, with its badge and without a search or an export', async () => {
    const out = await rendered();

    expect(out.find('th[data-column-name]').map((header: Element) => header.getAttribute('data-column-name'))).toEqual([
      'badge',
      'nameSingular',
      'namePlural',
      'isHidden',
      'actions',
    ]);
    expect(out.find('tbody tr')).toHaveLength(3);
    expect(out).toHaveElement('tbody .Badge.Badge--group--1');
    expect(listRequests()).toHaveLength(1);
    expect(listRequests()[0].params?.page).toBeUndefined();
    expect(out).not.toHaveElement('.ResourceTable-search');
    expect(out).not.toHaveElement('.ResourceTable-export');
  });

  test('deleting on a row and on the selection both say that the members stay', async () => {
    const out = await rendered();

    out.click('tr[data-id="4"] .ResourceTable-delete');
    const { out: row } = await render(ResourceDeleteModal, modalAttrs(lastModalAttrs()));

    out.first('.ResourceTable-selectAll').checked = true;
    out.trigger('.ResourceTable-selectAll', 'change');
    out.click('.ResourceTable-batchBar .ResourceTable-bulkDelete');
    const { out: selection } = await render(ResourceActionModal, modalAttrs(lastModalAttrs()));

    expect(lastModalAttrs().models.map((group: Group) => group.id())).toEqual(['4', '10']);
    [row, selection].forEach((dialog) => {
      expect(occurrences(dialog, 'core.admin.edit_group.delete_confirmation')).toBe(1);
      expect(occurrences(dialog, 'core.lib.resource.bulk.delete_confirmation')).toBe(1);
    });
  });

  test('confirming the deletion of a group deletes it and reloads the list', async () => {
    const out = await rendered();

    out.click('tr[data-id="10"] .ResourceTable-delete');
    const { out: dialog } = await render(ResourceDeleteModal, modalAttrs(lastModalAttrs()));

    expect(dialog.first('.ResourceDeleteModal-confirmation strong').textContent).toBe('Ninja');

    await submit(dialog);

    expect(requests('DELETE').map((options) => options.url)).toEqual([`${API}/groups/10`]);
    expect(listRequests()).toHaveLength(2);
  });

  test("a definition an extension registers replaces the page's own", async () => {
    class CustomGroups extends GroupsDefinition {}

    app.resources.register('groups', CustomGroups);

    try {
      (await rendered()).click('.ResourceTable-create');

      expect(lastModalAttrs().definition).toBeInstanceOf(CustomGroups);
    } finally {
      app.resources.register('groups', GroupsDefinition);
    }
  });

  describe('the form', () => {
    const form = (model: Group | null, onsaved = jest.fn()) =>
      render<ResourceFormModal<Group>>(ResourceFormModal, modalAttrs({ definition: new GroupsDefinition(), model, onsaved }));
    const preview = (out: any) => out.first('.IconImageInput-preview').getAttribute('src');

    test('has the icon image after the icon, and removing the image deletes it alone', async () => {
      await rendered();
      const mod = app.store.getById<Group>('groups', '4')!;
      const { out } = await form(mod);

      expect(out.find('.ResourceForm-field').map((field: Element) => field.className.match(/ResourceForm-field--(\w+)/)![1])).toEqual([
        'nameSingular',
        'namePlural',
        'color',
        'icon',
        'iconImage',
        'isHidden',
      ]);
      expect(preview(out)).toBe('https://example.test/icons/4.webp');
      expect(out.first('.Form-controls .Button--primary').disabled).toBe(true);

      out.click('.ResourceForm-field--iconImage .Button--danger');
      out.redraw();
      await submit(out);

      expect(requests('PATCH')).toEqual([]);
      expect(requests('DELETE').map((options) => options.url)).toEqual([`${API}/groups/4/icon-image`]);
      expect(mod.iconImageUrl()).toBeNull();
    });

    test('uploads the image of a new group once it exists, and again after a rejected upload', async () => {
      const answer = request.getMockImplementation()!;
      const reject = (options: any) =>
        options.url.endsWith('/icon-image')
          ? refuse(options, 422, [{ detail: 'Not an image.', source: { pointer: '/data/attributes/iconImage' } }])
          : answer(options);
      const chosen = new File(['x'], 'crest.png', { type: 'image/png' });
      const onsaved = jest.fn();
      const { out, modal } = await form(null, onsaved);

      modal.formState!.stream('nameSingular')('Tester');
      modal.formState!.stream('namePlural')('Testers');
      Object.defineProperty(out.first('input[type=file]'), 'files', { value: [chosen] });
      out.trigger('input[type=file]', 'change');

      request.mockImplementation(reject);
      await submit(out);

      expect(onsaved).not.toHaveBeenCalled();
      expect(out.first('.ResourceForm-field--iconImage .ResourceForm-error').textContent).toBe('Not an image.');
      expect(preview(out)).toBe('blob:preview');

      request.mockImplementation(answer);
      await submit(out);

      const [create, , upload] = requests('POST');

      expect(requests('POST').map((options) => options.url)).toEqual([`${API}/groups`, `${API}/groups/20/icon-image`, `${API}/groups/20/icon-image`]);
      expect(create.body.data.attributes).toEqual({ nameSingular: 'Tester', namePlural: 'Testers' });
      expect(upload.body.get('iconImage')).toBe(chosen);
      expect(onsaved).toHaveBeenCalledTimes(1);
    });
  });
});
