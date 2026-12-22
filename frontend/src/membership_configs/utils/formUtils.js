import { __ } from "@wordpress/i18n";
import he from "he";
import {
  createDefaultLocales,
  mergeLocales,
  normalizeCycleData,
} from "../../membership_bundle_configs/utils/formUtils";
import { getDefaultCycleData } from "../../shared/cycleUtils";

/**
 * A new membership config form: the state the page starts from.
 *
 * @param {string[]} languageCodes Language codes of the site.
 *
 * @return {Object} The form.
 */
export const createDefaultForm = (languageCodes = []) => ({
  name: "",
  multi_tier_renewal: false,
  renewal_window_data: {
    days_count: "1",
    locales: createDefaultLocales(languageCodes),
  },
  late_fee_window_data: {
    days_count: "0",
    product_id: "-1",
    locales: createDefaultLocales(languageCodes),
  },
  cycle_data: {
    ...getDefaultCycleData(),
    proration: { enabled: false, rate: "" },
  },
});

/**
 * Turn a membership config record from the REST API into form state.
 *
 * Keys the page does not edit stay in the cycle data, so they are sent back on save.
 *
 * @param {Object}   post          The record.
 * @param {string[]} languageCodes Language codes of the site.
 *
 * @return {Object} The form.
 */
export const normalizeMembershipConfigPostToForm = (post, languageCodes = []) => {
  const defaultForm = createDefaultForm(languageCodes);
  const defaultLocales = createDefaultLocales(languageCodes);

  return {
    ...defaultForm,
    name: he.decode(post?.title?.rendered || ""),
    multi_tier_renewal: post?.multi_tier_renewal ?? false,
    renewal_window_data: {
      ...defaultForm.renewal_window_data,
      ...(post?.renewal_window_data || {}),
      locales: mergeLocales(defaultLocales, post?.renewal_window_data?.locales),
    },
    late_fee_window_data: {
      ...defaultForm.late_fee_window_data,
      ...(post?.late_fee_window_data || {}),
      locales: mergeLocales(defaultLocales, post?.late_fee_window_data?.locales),
    },
    cycle_data: normalizeCycleData(post?.cycle_data),
  };
};

/**
 * Read the proration block of the cycle data. A record saved before proration existed has none: it reads as off.
 *
 * @param {Object} cycleData The cycle data.
 *
 * @return {{enabled: boolean, rate: string}} The proration block.
 */
export const getProration = (cycleData) => ({
  enabled: false,
  rate: "",
  ...(cycleData?.proration ?? {}),
});

/**
 * Merge proration changes into the cycle data.
 *
 * @param {Object} cycleData The cycle data.
 * @param {Object} changes   Proration keys to overwrite.
 *
 * @return {Object} New cycle data.
 */
export const setProration = (cycleData, changes) => ({
  ...cycleData,
  proration: { ...getProration(cycleData), ...changes },
});

/**
 * Add a season to the cycle data.
 *
 * @param {Object} cycleData The cycle data.
 * @param {Object} season    The season.
 *
 * @return {Object} New cycle data.
 */
export const addSeason = (cycleData, season) => ({
  ...cycleData,
  calendar_items: [...(cycleData.calendar_items || []), season],
});

/**
 * Replace the season at an index.
 *
 * @param {Object} cycleData The cycle data.
 * @param {number} index     The season index.
 * @param {Object} season    The new season. It keeps the keys the caller gives it.
 *
 * @return {Object} New cycle data.
 */
export const replaceSeason = (cycleData, index, season) => ({
  ...cycleData,
  calendar_items: (cycleData.calendar_items || []).map((existing, position) =>
    position === index ? season : existing,
  ),
});

/**
 * Remove the season at an index.
 *
 * @param {Object} cycleData The cycle data.
 * @param {number} index     The season index.
 *
 * @return {Object} New cycle data.
 */
export const removeSeason = (cycleData, index) => ({
  ...cycleData,
  calendar_items: (cycleData.calendar_items || []).filter(
    (_, position) => position !== index,
  ),
});

/**
 * The body of the save request.
 *
 * The API rejects proration on anniversary cycles. Switching it off only here keeps the admin's
 * choice if they switch the cycle back before saving.
 *
 * @param {Object} form The form.
 *
 * @return {Object} The request data.
 */
export const buildMembershipConfigPayload = (form) => {
  const proration = getProration(form.cycle_data);

  return {
    title: form.name,
    status: "publish",
    renewal_window_data: form.renewal_window_data,
    late_fee_window_data: form.late_fee_window_data,
    cycle_data: {
      ...form.cycle_data,
      proration: {
        enabled:
          form.cycle_data.cycle_type === "calendar" && proration.enabled === true,
        rate: proration.rate,
      },
    },
    multi_tier_renewal: form.multi_tier_renewal,
  };
};

/**
 * Check the form before it is sent, and name the field of each error.
 *
 * @param {Object} form The form.
 *
 * @return {{field: string, message: string}[]} The errors. Empty when the form is valid.
 */
export const getMembershipConfigFormErrors = (form) => {
  const errors = [];
  const proration = getProration(form.cycle_data);

  if (form.name.length === 0) {
    errors.push({
      field: "name",
      message: __("Membership Configuration Name is required", "wicket-memberships"),
    });
  }

  if (
    form.cycle_data.cycle_type === "calendar" &&
    proration.enabled === true &&
    proration.rate === ""
  ) {
    errors.push({
      field: "proration_rate",
      message: __("Proration Rate is required", "wicket-memberships"),
    });
  }

  return errors;
};

/**
 * Check the form before it is sent.
 *
 * @param {Object} form The form.
 *
 * @return {string[]} The error messages. Empty when the form is valid.
 */
export const validateMembershipConfigForm = (form) =>
  getMembershipConfigFormErrors(form).map((error) => error.message);
