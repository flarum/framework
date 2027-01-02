import { jest } from '@jest/globals';
import mq from 'mithril-query';
import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import { makeUser } from '@flarum/jest-config/factory';
import { app } from '../../../../src/admin';
import type Model from '../../../../src/common/Model';
import { SCHEMA_VERSION } from '../../../../src/common/resource/descriptor';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import type { Field, FieldDescriptor, ResourceDescriptor } from '../../../../src/common/resource/types';
import type ItemList from '../../../../src/common/utils/ItemList';
import RequestError from '../../../../src/common/utils/RequestError';

export const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
/** For a redraw that a component asks for. */
export const nextFrame = () => new Promise((resolve) => setTimeout(resolve, 50));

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

export function requestError(): RequestError {
  return new RequestError(500, '', { url: '/api/things' } as any, {} as any);
}

/** Answers a request with these errors, as `app.request()` does. */
export async function refuse(options: any, status: number, errors: unknown[]): Promise<never> {
  const error = new RequestError(status, JSON.stringify({ errors }), options, {} as XMLHttpRequest);

  await options.errorHandler?.(error);
  throw error;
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
  const oninit = jest.spyOn(component.prototype, 'oninit');
  const out = mq(component, attrs);
  const modal = oninit.mock.contexts[0] as T;

  oninit.mockRestore();
  await flush();
  await flush();
  out.redraw();

  return { out, modal };
}

/** A list page with its rows; its tables are in a chunk of their own. */
export async function renderPage<T>(component: any): Promise<{ out: any; page: T }> {
  await import('../../../../src/admin/components/resource/tables');

  const { out, modal: page } = await render<T>(component, {});

  await flush();
  await flush();
  out.redraw();

  return { out, page };
}

export function occurrences(out: any, key: string): number {
  return out.rootEl.textContent.split(app.translator.trans(key, {}, true)).length - 1;
}

/** `things` with the changes that `patch` makes to its fields. */
export class PatchedDefinition<M extends Model> extends ResourceDefinition<M> {
  constructor(private patch: (fields: ItemList<Field<M>>) => void = () => {}) {
    super('things');
  }

  fields(): ItemList<Field<M>> {
    const fields = super.fields();

    this.patch(fields);

    return fields;
  }
}
