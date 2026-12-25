import { jest } from '@jest/globals';
import mq from 'mithril-query';
import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import { makeUser } from '@flarum/jest-config/factory';
import { app } from '../../../../src/admin';
import type Model from '../../../../src/common/Model';
import { SCHEMA_VERSION } from '../../../../src/common/resource/descriptor';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import type { FieldDescriptor, ResourceDescriptor } from '../../../../src/common/resource/types';
import RequestError from '../../../../src/common/utils/RequestError';

export function fd(name: string, kind: FieldDescriptor['kind'], extra: Partial<FieldDescriptor> = {}): FieldDescriptor {
  return {
    name,
    kind,
    label: name.charAt(0).toUpperCase() + name.slice(1),
    writable: { create: true, update: true },
    nullable: true,
    ...extra,
  };
}

export function descriptor(fields: FieldDescriptor[], extra: Partial<ResourceDescriptor> = {}): ResourceDescriptor {
  return {
    schemaVersion: SCHEMA_VERSION,
    endpoint: '/things',
    capabilities: { list: true, create: true },
    pagination: { defaultLimit: 20, maxLimit: 50 },
    search: true,
    fields,
    ...extra,
  };
}

/** A copy per call: the store merges later pushes into the attributes object it was first given. */
export function schemaDocument(d: ResourceDescriptor, type: string = 'things') {
  return { data: { type: 'resource-schemas', id: type, attributes: JSON.parse(JSON.stringify(d)) } };
}

/** What a request answered with a 500 rejects with. */
export function requestError(): RequestError {
  return new RequestError(500, '', { url: '/api/things' } as any, {} as any);
}

export function bootAdmin(forum: Record<string, unknown> = {}): void {
  bootstrapAdmin({
    resources: [
      { type: 'forums', id: '1', attributes: { apiUrl: 'https://example.test/api', canEditUserCredentials: true, ...forum } },
      makeUser({ id: '1', attributes: { id: 1, username: 'admin', displayName: 'Admin', email: 'admin@machine.local' } }),
    ],
  });
  app.boot();

  // `ResourceTable` observes its element, which jsdom refuses for mithril-query's DOM (domino).
  MutationObserver.prototype.observe = () => {};
}

/** Wait for a list page's async table chunk. Microtasks only, so it works under fake timers too. */
export async function awaitTables(out: { redraw: () => void }): Promise<void> {
  await import('../../../../src/admin/components/resource/tables');

  for (let i = 0; i < 20; i++) await Promise.resolve();

  out.redraw();
}

/** The class passed to `app.modal.show()`, or the default export of an async modal's loader. */
export async function modalClass(modal: unknown): Promise<unknown> {
  if (typeof modal === 'function' && !('prototype' in modal && modal.prototype.view)) {
    return ((await (modal as () => Promise<{ default: unknown }>)()) as { default: unknown }).default;
  }

  return modal;
}

export function modalAttrs(extra: Record<string, unknown>) {
  return { state: {}, animateShow: (cb: () => void) => cb(), animateHide: jest.fn(), ...extra };
}

export async function render<T>(component: any, attrs: Record<string, unknown>): Promise<{ out: any; modal: T }> {
  const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
  const oninit = jest.spyOn(component.prototype, 'oninit');
  const out = mq(component, attrs);
  const modal = oninit.mock.contexts[0] as T;

  oninit.mockRestore();
  await flush();
  await flush();
  out.redraw();

  return { out, modal };
}

export function occurrences(out: any, key: string): number {
  return out.rootEl.textContent.split(app.translator.trans(key, {}, true)).length - 1;
}

export class BulkDeleteDefinition<M extends Model = Model> extends ResourceDefinition<M> {
  resourceActions() {
    const items = super.resourceActions();

    items.setContent('delete', { ...items.get('delete'), scope: 'both' });

    return items;
  }
}
