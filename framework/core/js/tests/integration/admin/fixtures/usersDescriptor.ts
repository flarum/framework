import type { ResourceDescriptor } from '../../../../src/common/resource/types';
import descriptor from '../../../fixtures/descriptors/users.json';

/** An admin's descriptor without extensions, kept equal to the server's by `UsersSchemaTest`. */
export function usersDescriptor(): ResourceDescriptor {
  return JSON.parse(JSON.stringify(descriptor)) as ResourceDescriptor;
}
