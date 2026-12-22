import { __ } from "@wordpress/i18n";
import {
  Flex,
  FlexBlock,
  FlexItem,
  TextControl,
} from "@wordpress/components";
import WicketButton from "./WicketButton";
import AdminLoadingSkeleton from "./AdminLoadingSkeleton";
import { RequiredLabel } from "./RequiredMark";
import { clampInteger, requiredFieldProps } from "../formInputs";
import ModalPostSelector from "./ModalPostSelector";
import { BorderedBox } from "../styled_elements";

const GracePeriodSection = ({
  daysCount,
  selectedProductOption,
  disabled,
  isLoading,
  isLoadingValue,
  onDaysCountChange,
  onProductChange,
  onConfigureCallout,
  loadProductOptions,
  showProduct = true,
  productField = null,
}) => {
  if (isLoading) {
    return (
      <AdminLoadingSkeleton
        label={__("Grace Period Window", "wicket-memberships")}
        variant="multiField"
      />
    );
  }

  return (
    <BorderedBox>
      <Flex align="end" direction={["column", "row"]} gap={5}>
        <FlexBlock>
          <TextControl
            {...requiredFieldProps()}
            __nextHasNoMarginBottom={true}
            disabled={disabled}
            label={
              <RequiredLabel>
                {__("Grace Period Window (Days)", "wicket-memberships")}
              </RequiredLabel>
            }
            min="0"
            onChange={(value) => onDaysCountChange(clampInteger(value, 0))}
            step="1"
            type="number"
            value={daysCount}
          />
        </FlexBlock>
        {productField ? <FlexBlock>{productField}</FlexBlock> : null}
        {!productField && showProduct && (
          <FlexBlock>
            <ModalPostSelector
              id="late_fee_product_id"
              label={__("Product", "wicket-memberships")}
              placeholder={__("Select a product…", "wicket-memberships")}
              modalTitle={__("Select a Product", "wicket-memberships")}
              value={selectedProductOption}
              onChange={onProductChange}
              disabled={disabled}
              isLoadingValue={isLoadingValue}
              loadOptions={loadProductOptions}
              columns={[
                { key: "title", label: __("Product Name", "wicket-memberships"), flex: 1,   searchable: true },
                { key: "sku",   label: __("SKU",          "wicket-memberships"), width: 180, searchable: true },
                { key: "price", label: __("Price",        "wicket-memberships"), width: 120, format: "currency" },
              ]}
            />
          </FlexBlock>
        )}
        <FlexItem>
          <WicketButton
            dashicon="screenoptions"
            disabled={disabled}
            onClick={onConfigureCallout}
            variant="secondary"
          >
            {__("Callout Configuration", "wicket-memberships")}
          </WicketButton>
        </FlexItem>
      </Flex>
    </BorderedBox>
  );
};

export default GracePeriodSection;
