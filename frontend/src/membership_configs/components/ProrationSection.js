import { __ } from "@wordpress/i18n";
import { CheckboxControl, FlexBlock, SelectControl } from "@wordpress/components";
import { BorderedBox, CustomDisabled, FormFlex } from "../../shared/styled_elements";

/**
 * The proration settings of a calendar membership config.
 *
 * @param {Object}   props
 * @param {Object}   props.proration { enabled, rate }.
 * @param {boolean}  props.disabled  Whether the fields are locked.
 * @param {Function} props.onChange  Called with the proration keys that changed.
 */
const ProrationSection = ({ proration, disabled, onChange }) => (
  <BorderedBox>
    {/* Stacked, not side by side: the checkbox help text would squeeze the select. */}
    <CheckboxControl
      checked={proration.enabled === true}
      disabled={disabled}
      label={__("Enable Proration", "wicket-memberships")}
      help={__(
        "Members who join mid-season pay only for the rest of the season. Their renewals charge full price.",
        "wicket-memberships",
      )}
      __nextHasNoMarginBottom={true}
      onChange={(value) => onChange({ enabled: value })}
    />
    <FormFlex>
      <FlexBlock>
        <CustomDisabled isDisabled={disabled || proration.enabled !== true}>
          <SelectControl
            label={__("Proration Rate", "wicket-memberships")}
            value={proration.rate}
            help={__(
              "Daily charges for the exact days left (pay for what you use). Weekly, Monthly, Quarterly, and Semi-Annually charge the full period the member joins in. Annually charges full price.",
              "wicket-memberships",
            )}
            __nextHasNoMarginBottom={true}
            onChange={(value) => onChange({ rate: value })}
            options={[
              {
                label: __("Select a rate", "wicket-memberships"),
                value: "",
                disabled: true,
              },
              {
                label: __("Daily (recommended)", "wicket-memberships"),
                value: "daily",
              },
              { label: __("Weekly", "wicket-memberships"), value: "weekly" },
              { label: __("Monthly", "wicket-memberships"), value: "monthly" },
              { label: __("Quarterly", "wicket-memberships"), value: "quarterly" },
              {
                label: __("Semi-Annually", "wicket-memberships"),
                value: "semi_annually",
              },
              { label: __("Annually", "wicket-memberships"), value: "annually" },
            ]}
          />
        </CustomDisabled>
      </FlexBlock>
    </FormFlex>
  </BorderedBox>
);

export default ProrationSection;
