import { __ } from "@wordpress/i18n";
import { CheckboxControl, FlexBlock, SelectControl } from "@wordpress/components";
import { BorderedBox, CustomDisabled, FormFlex } from "../../shared/styled_elements";
import { RequiredLabel } from "../../shared/components/RequiredMark";
import { requiredFieldProps } from "../../shared/formInputs";

/**
 * The proration settings of a calendar membership config.
 *
 * @param {Object}   props
 * @param {Object}   props.proration { enabled, rate }.
 * @param {boolean}  props.disabled  Whether the fields are locked.
 * @param {Function} props.onChange  Called with the proration keys that changed.
 * @param {string}   props.rateError The error of the rate field, or an empty value when it has none.
 */
const ProrationSection = ({
  proration,
  disabled,
  onChange,
  rateError = "",
}) => (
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
            {...(proration.enabled === true
              ? requiredFieldProps({ invalid: Boolean(rateError) })
              : {})}
            label={
              proration.enabled === true ? (
                <RequiredLabel>{__("Proration Rate", "wicket-memberships")}</RequiredLabel>
              ) : (
                __("Proration Rate", "wicket-memberships")
              )
            }
            value={proration.rate}
            help={
              <>
                {/* The select points its description at its help text, so the error rides in the help for screen readers. */}
                {rateError ? <span className="screen-reader-text">{rateError} </span> : null}
                {__(
                  "Daily charges for the exact days left (pay for what you use). Weekly, Monthly, Quarterly, and Semi-Annually charge the full period the member joins in. Annually charges full price.",
                  "wicket-memberships",
                )}
              </>
            }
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
