import { __ } from "@wordpress/i18n";
import { LabelWpStyled, SelectWpStyled } from "../../shared/styled_elements";

/**
 * The product select of the grace period of a membership config.
 *
 * "-1" is the stored value for no product.
 *
 * @param {Object}   props
 * @param {string|number} props.productId  The selected product ID.
 * @param {Object[]} props.options         Product options: { label, value }.
 * @param {boolean}  props.isLoading       Whether the options are loading.
 * @param {boolean}  props.disabled        Whether the field is locked.
 * @param {Function} props.onChange        Called with the new product ID.
 */
const GracePeriodProductSelect = ({
  productId,
  options,
  isLoading,
  disabled,
  onChange,
}) => (
  <>
    <LabelWpStyled htmlFor="late_fee_product_id">
      {__("Product", "wicket-memberships")}
    </LabelWpStyled>
    <SelectWpStyled
      id="late_fee_product_select"
      inputId="late_fee_product_id"
      classNamePrefix="select"
      value={options.find((option) => option.value === productId)}
      isClearable={true}
      isSearchable={true}
      isDisabled={disabled}
      isLoading={isLoading}
      options={options}
      onChange={(selected) => onChange(selected === null ? "-1" : selected.value)}
    />
  </>
);

export default GracePeriodProductSelect;
