import { __ } from "@wordpress/i18n";
import { CheckboxControl, FlexItem } from "@wordpress/components";
import { Tooltip } from "react-tooltip";

/**
 * The Multi-Tier Renewal checkbox of a membership config, with its help tooltip.
 *
 * @param {Object}   props
 * @param {boolean}  props.checked  Whether the option is on.
 * @param {boolean}  props.disabled Whether the field is locked.
 * @param {Function} props.onChange Called with the new value.
 */
const MultiTierRenewalField = ({ checked, disabled, onChange }) => (
  <FlexItem>
    <div
      style={{
        display: "flex",
        alignItems: "center",
        gap: "6px",
      }}
    >
      <CheckboxControl
        label={__("Multi-Tier Renewal", "wicket-memberships")}
        checked={checked}
        disabled={disabled}
        onChange={onChange}
        __nextHasNoMarginBottom={true}
      />
      <span
        tabIndex={0}
        style={{
          display: "inline-flex",
          justifyContent: "center",
          alignItems: "center",
          width: "16px",
          height: "16px",
          borderRadius: "50%",
          backgroundColor: "#007bff", // Bootstrap blue
          color: "#fff",
          fontSize: "12px",
          fontWeight: "bold",
          cursor: "pointer",
          lineHeight: 1,
        }}
        aria-label={__("What is Multi-Tier Renewal?", "wicket-memberships")}
        data-tooltip-id="membership-multi-tier-tooltip"
        data-tooltip-html={[
          __(
            "All the Membership Tiers attached to this or any other Membership Config set to use",
            "wicket-memberships",
          ),
          __(
            "a Multi-Tier Renewal where they all have similar options selected for Renewal Flow,",
            "wicket-memberships",
          ),
          __(
            "will be combined into a single callout in the Account Centre.",
            "wicket-memberships",
          ),
        ].join("<br />")}
      >
        ?
      </span>
      <Tooltip
        id="membership-multi-tier-tooltip"
        place="right"
        effect="solid"
        multiline={true}
      />
    </div>
  </FlexItem>
);

export default MultiTierRenewalField;
