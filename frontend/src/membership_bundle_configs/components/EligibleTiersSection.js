import { __ } from "@wordpress/i18n";
import { CheckboxControl } from "@wordpress/components";
import MultiSelectField from "../../shared/components/MultiSelectField";
import { BorderedBox, SectionTitle } from "../../shared/styled_elements";

const EligibleTiersSection = ({
  eligibleTierIds,
  allowGracePeriodMembers = false,
  tierOptions,
  isDisabled,
  isLoading,
  isLoadingOptions,
  onChange,
  onAllowGracePeriodMembersChange,
}) => (
  <BorderedBox>
    <SectionTitle>{__("Eligibility", "wicket-memberships")}</SectionTitle>
    <MultiSelectField
      helpText={__(
        "If no tiers are selected, all membership tiers are eligible for this configuration.",
        "wicket-memberships",
      )}
      id="eligible_tier_ids"
      isDisabled={isDisabled}
      isLoading={isLoading}
      isLoadingOptions={isLoadingOptions}
      label={__("Eligible Membership Tiers", "wicket-memberships")}
      onChange={onChange}
      options={tierOptions}
      placeholder={__("All membership tiers eligible…", "wicket-memberships")}
      selectedValues={eligibleTierIds}
    />
    <div style={{ marginTop: "16px" }}>
      <CheckboxControl
        __nextHasNoMarginBottom={true}
        checked={!!allowGracePeriodMembers}
        disabled={isDisabled || isLoading}
        help={__(
          "Applies only to memberships added to a bundle going forward. Memberships already in a bundle are not affected.",
          "wicket-memberships",
        )}
        label={__(
          "Allow members that are in grace period to join?",
          "wicket-memberships",
        )}
        onChange={onAllowGracePeriodMembersChange}
      />
    </div>
  </BorderedBox>
);

export default EligibleTiersSection;
