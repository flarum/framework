import RelationInput from '../../../../src/common/resource/inputs/RelationInput';

/** In a module of its own, as an extension ships it. */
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
