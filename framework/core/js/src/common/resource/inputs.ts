/**
 * The inputs of resource forms and filter bars and the default resolvers that pick them, an async
 * chunk that `ResourceDefinition.load()` imports. An extension extends a class in it by its module
 * path, e.g. `extend('flarum/common/resource/inputs/RelationInput', 'view', ...)`.
 */
import InputFactory from './inputs/InputFactory';
import { bareFilterInput, defaultFilterInputs, defaultFormInputs } from './inputs/defaults';
import { defaultFilterResolvers, defaultInputResolvers } from './inputs/resolvers';
import { rangeFilterInput } from './rangeFilterInput';

export { InputFactory, defaultFormInputs, defaultFilterInputs, bareFilterInput, rangeFilterInput, defaultInputResolvers, defaultFilterResolvers };
