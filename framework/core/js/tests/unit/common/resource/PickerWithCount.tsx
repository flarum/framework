import RelationInput from '../../../../src/common/resource/inputs/RelationInput';

/** A picker as an extension ships it: in a module of its own that subclasses `RelationInput`. */
export default class PickerWithCount extends RelationInput {
  view() {
    return (
      <div>
        {super.view()}
        <output className="PickerWithCount">{this.items.length}</output>
      </div>
    );
  }
}
