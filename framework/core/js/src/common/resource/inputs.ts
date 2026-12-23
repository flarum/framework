/**
 * The inputs resource forms and filter bars render with, one async chunk that
 * `ResourceDefinition.load()` imports. An extension registers its own inputs at boot by extending
 * `ResourceDefinition.formInputs()` or `filterInputs()`, and extends a class by its module path, e.g.
 * `extend('flarum/common/resource/inputs/RelationInput', 'view', ...)`. To subclass one, see
 * `ResourceDefinition.load()`.
 */
import InputFactory from './inputs/InputFactory';
import RelationInput from './inputs/RelationInput';
import { bareFilterInput, defaultFilterInputs, defaultFormInputs } from './inputs/defaults';
import { rangeFilterInput } from './rangeFilterInput';

export { InputFactory, RelationInput, defaultFormInputs, defaultFilterInputs, bareFilterInput, rangeFilterInput };
