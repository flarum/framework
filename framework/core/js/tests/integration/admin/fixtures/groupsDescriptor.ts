import type { ResourceDescriptor } from '../../../../src/common/resource/types';
import descriptor from '../../../fixtures/descriptors/groups.json';

/** An admin's descriptor without extensions, kept equal to the server's by `GroupsSchemaTest`. */
export function groupsDescriptor(): ResourceDescriptor {
  return JSON.parse(JSON.stringify(descriptor)) as ResourceDescriptor;
}
