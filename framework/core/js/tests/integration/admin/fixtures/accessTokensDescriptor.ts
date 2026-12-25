import type { ResourceDescriptor } from '../../../../src/common/resource/types';
import descriptor from '../../../fixtures/descriptors/access-tokens.json';

/** An admin's descriptor without extensions, kept equal to the server's by `AccessTokensSchemaTest`. */
export function accessTokensDescriptor(): ResourceDescriptor {
  return JSON.parse(JSON.stringify(descriptor)) as ResourceDescriptor;
}
