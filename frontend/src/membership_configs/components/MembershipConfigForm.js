import { useMemo, useState } from "react";
import { __ } from "@wordpress/i18n";
import { Flex, FlexItem } from "@wordpress/components";
import { PLUGIN_SETTINGS } from "../../shared/constants";
import { ActionRow } from "../../shared/styled_elements";
import WicketButton from "../../shared/components/WicketButton";
import CycleSection from "../../shared/components/CycleSection";
import GeneralSettingsSection from "../../shared/components/GeneralSettingsSection";
import GracePeriodSection from "../../shared/components/GracePeriodSection";
import LocalizedCalloutModal from "../../shared/components/LocalizedCalloutModal";
import RenewalWindowSection from "../../shared/components/RenewalWindowSection";
import SeasonConfigModal from "../../shared/components/SeasonConfigModal";
import MembershipConfigTiers from "../tiers";
import {
  addSeason,
  getProration,
  removeSeason,
  replaceSeason,
  setProration,
} from "../utils/formUtils";
import { createEmptySeason, normalizeCycleData } from "../../membership_bundle_configs/utils/formUtils";
import GracePeriodProductSelect from "./GracePeriodProductSelect";
import MultiTierRenewalField from "./MultiTierRenewalField";
import ProrationSection from "./ProrationSection";

/**
 * The form of the membership config page: general settings, the two windows, the cycle with its
 * seasons and proration, and the tiers that use the config.
 *
 * The sections, the season dialog and the callout dialog are the ones the bundle config page uses.
 */
const MembershipConfigForm = ({
  form,
  setForm,
  onSubmit,
  fieldErrors = {},
  isSubmitting,
  isEditing,
  isRecordReady,
  languageCodes,
  postId,
  tierCptSlug,
  tierMdpUuids,
  tierListUrl,
  wcProductOptions,
}) => {
  const [activeCalloutModal, setActiveCalloutModal] = useState(null);
  const [seasonModalState, setSeasonModalState] = useState({
    isOpen: false,
    seasonIndex: null,
  });

  const isInteractionLocked = isSubmitting || !isRecordReady;
  const isLoading = isEditing && !isRecordReady;
  const cycleData = normalizeCycleData(form.cycle_data);
  const seasonIndex = seasonModalState.seasonIndex;
  const selectedSeason =
    seasonIndex === null
      ? createEmptySeason()
      : cycleData.calendar_items[seasonIndex] || createEmptySeason();

  const updateCycleData = (change) =>
    setForm((currentForm) => ({
      ...currentForm,
      cycle_data: change(currentForm.cycle_data),
    }));

  const activeCalloutConfig = useMemo(() => {
    if (activeCalloutModal === "renewal_window_data") {
      return {
        title: __(
          "Renewal Window - Callout Configuration",
          "wicket-memberships",
        ),
        value: form.renewal_window_data,
        onSave: (calloutData) =>
          setForm((currentForm) => ({
            ...currentForm,
            renewal_window_data: {
              ...currentForm.renewal_window_data,
              locales: calloutData.locales,
            },
          })),
      };
    }

    if (activeCalloutModal === "late_fee_window_data") {
      return {
        title: __(
          "Grace Period Window - Callout Configuration",
          "wicket-memberships",
        ),
        value: form.late_fee_window_data,
        onSave: (calloutData) =>
          setForm((currentForm) => ({
            ...currentForm,
            late_fee_window_data: {
              ...currentForm.late_fee_window_data,
              locales: calloutData.locales,
            },
          })),
      };
    }

    return null;
  }, [activeCalloutModal, form, setForm]);

  return (
    <>
      <form onSubmit={onSubmit}>
        <GeneralSettingsSection
          disabled={isInteractionLocked}
          errorId="wicket-notice-error-name"
          isInvalid={Boolean(fieldErrors.name)}
          isLoading={isLoading}
          loadingLabel={__("Membership Configuration Name", "wicket-memberships")}
          name={form.name}
          onNameChange={(value) =>
            setForm((currentForm) => ({ ...currentForm, name: value }))
          }
        >
          {PLUGIN_SETTINGS.WICKET_MSHIP_MULTI_TIER_RENEWALS && (
            <MultiTierRenewalField
              checked={form.multi_tier_renewal}
              disabled={isInteractionLocked}
              onChange={(value) =>
                setForm((currentForm) => ({
                  ...currentForm,
                  multi_tier_renewal: value,
                }))
              }
            />
          )}
        </GeneralSettingsSection>

        <RenewalWindowSection
          daysCount={form.renewal_window_data.days_count}
          disabled={isInteractionLocked}
          isLoading={isLoading}
          onConfigureCallout={() => setActiveCalloutModal("renewal_window_data")}
          onDaysCountChange={(value) =>
            setForm((currentForm) => ({
              ...currentForm,
              renewal_window_data: {
                ...currentForm.renewal_window_data,
                days_count: value,
              },
            }))
          }
        />

        <GracePeriodSection
          daysCount={form.late_fee_window_data.days_count}
          disabled={isInteractionLocked}
          isLoading={isLoading}
          onConfigureCallout={() => setActiveCalloutModal("late_fee_window_data")}
          onDaysCountChange={(value) =>
            setForm((currentForm) => ({
              ...currentForm,
              late_fee_window_data: {
                ...currentForm.late_fee_window_data,
                days_count: value,
              },
            }))
          }
          productField={
            <GracePeriodProductSelect
              disabled={isInteractionLocked}
              isLoading={wcProductOptions.length === 0}
              onChange={(productId) =>
                setForm((currentForm) => ({
                  ...currentForm,
                  late_fee_window_data: {
                    ...currentForm.late_fee_window_data,
                    product_id: productId,
                  },
                }))
              }
              options={wcProductOptions}
              productId={form.late_fee_window_data.product_id}
            />
          }
        />

        <CycleSection
          anniversaryData={cycleData.anniversary_data}
          calendarItems={cycleData.calendar_items}
          cycleType={cycleData.cycle_type}
          disabled={isInteractionLocked}
          isLoading={isLoading}
          onAddSeason={() => setSeasonModalState({ isOpen: true, seasonIndex: null })}
          onAnniversaryDataChange={(anniversaryData) =>
            updateCycleData((currentCycle) => ({
              ...currentCycle,
              anniversary_data: anniversaryData,
            }))
          }
          onCycleTypeChange={(cycleType) =>
            updateCycleData((currentCycle) => ({
              ...currentCycle,
              cycle_type: cycleType,
            }))
          }
          onEditSeason={(index) =>
            setSeasonModalState({ isOpen: true, seasonIndex: index })
          }
        >
          {cycleData.cycle_type === "calendar" && (
            <ProrationSection
              disabled={isInteractionLocked}
              onChange={(changes) =>
                updateCycleData((currentCycle) => setProration(currentCycle, changes))
              }
              proration={getProration(form.cycle_data)}
              rateError={fieldErrors.proration_rate}
            />
          )}
        </CycleSection>

        {tierMdpUuids.length > 0 && (
          <MembershipConfigTiers
            configPostId={postId}
            tierCptSlug={tierCptSlug}
            tierMdpUuids={tierMdpUuids}
            tierListUrl={tierListUrl}
          />
        )}

        <ActionRow>
          <Flex align="end" direction={["column", "row"]} gap={5} justify="end">
            <FlexItem>
              <WicketButton
                disabled={isInteractionLocked}
                isBusy={isSubmitting}
                type="submit"
                variant="primary"
              >
                {isSubmitting && __("Saving now...", "wicket-memberships")}
                {!isSubmitting &&
                  __("Save Membership Configuration", "wicket-memberships")}
              </WicketButton>
            </FlexItem>
          </Flex>
        </ActionRow>
      </form>

      {activeCalloutConfig ? (
        <LocalizedCalloutModal
          isOpen={Boolean(activeCalloutConfig)}
          languageCodes={languageCodes}
          onClose={() => setActiveCalloutModal(null)}
          onSave={activeCalloutConfig.onSave}
          title={activeCalloutConfig.title}
          value={activeCalloutConfig.value}
        />
      ) : null}

      <SeasonConfigModal
        initialSeason={selectedSeason}
        isOpen={seasonModalState.isOpen}
        onClose={() => setSeasonModalState({ isOpen: false, seasonIndex: null })}
        onDelete={() =>
          updateCycleData((currentCycle) => removeSeason(currentCycle, seasonIndex))
        }
        onSave={(season) =>
          updateCycleData((currentCycle) =>
            seasonIndex === null
              ? addSeason(currentCycle, season)
              : replaceSeason(currentCycle, seasonIndex, season),
          )
        }
        seasonIndex={seasonIndex}
      />
    </>
  );
};

export default MembershipConfigForm;
