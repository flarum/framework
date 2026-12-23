/**
 * The inputs resource forms and filter bars render with, loaded together as one async chunk:
 * `ResourceDefinition.load()` imports this module dynamically, alongside the descriptor. An extension
 * registers its own inputs at boot without it, by extending `ResourceDefinition.formInputs()` or
 * `filterInputs()`, and extends a class by its module path, e.g.
 * `extend('flarum/common/resource/inputs/RelationInput', 'view', ...)`. To subclass one, load the
 * subclass's own module from a definition's `load()`, after `await super.load()`.
 */
import InputFactory from './inputs/InputFactory';
import RelationInput from './inputs/RelationInput';
import { bareFilterInput, defaultFilterInputs, defaultFormInputs } from './inputs/defaults';
import { rangeFilterInput } from './rangeFilterInput';

export { InputFactory, RelationInput, defaultFormInputs, defaultFilterInputs, bareFilterInput, rangeFilterInput };
