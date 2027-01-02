/** An async chunk that `ResourceDefinition.load()` imports; `extend()` a class in it by its module path. */
import InputFactory from './inputs/InputFactory';
import { bareFilterInput, defaultFilterInputs, defaultFormInputs } from './inputs/defaults';
import { fieldsFromDescriptor } from './inputs/fieldsFromDescriptor';
import { filtersFromDescriptor } from './inputs/filtersFromDescriptor';
import { defaultFilterResolvers, defaultInputResolvers } from './inputs/resolvers';
import { rangeFilterInput } from './rangeFilterInput';

export {
  InputFactory,
  defaultFormInputs,
  defaultFilterInputs,
  bareFilterInput,
  rangeFilterInput,
  defaultInputResolvers,
  defaultFilterResolvers,
  fieldsFromDescriptor,
  filtersFromDescriptor,
};
