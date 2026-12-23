import { __ } from "@wordpress/i18n";
import { Flex, FlexBlock, TextControl } from "@wordpress/components";
import AdminLoadingSkeleton from "./AdminLoadingSkeleton";
import { RequiredLabel } from "./RequiredMark";
import { requiredFieldProps } from "../formInputs";

const GeneralSettingsSection = ({
  name,
  disabled,
  isLoading,
  loadingLabel,
  onNameChange,
  isInvalid = false,
  errorId,
  children,
}) => {
  if (isLoading) {
    return (
      <AdminLoadingSkeleton
        boxed={false}
        label={loadingLabel || __("Name", "wicket-memberships")}
        variant="singleField"
      />
    );
  }

  return (
    <Flex align="end" direction={["column", "row"]} gap={5} justify="start">
      <FlexBlock>
        <TextControl
          {...requiredFieldProps({ invalid: isInvalid, errorId })}
          disabled={disabled}
          label={
            <RequiredLabel>
              {loadingLabel || __("Name", "wicket-memberships")}
            </RequiredLabel>
          }
          onChange={onNameChange}
          value={name}
        />
        {/* Extra fields a page adds under the name. */}
        {children}
      </FlexBlock>
    </Flex>
  );
};

export default GeneralSettingsSection;
