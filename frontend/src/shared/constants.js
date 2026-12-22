import moment from "moment-timezone";

export const API_URL = "/wp/v2";
export const WC_API_V3_URL = "/wc/v3";
export const PLUGIN_API_URL = "/wicket_member/v1";
export const BASE_PLUGIN_API_URL = "/wicket-base/v1";
export const TIER_CPT_SLUG = "wicket_mship_tier";
export const DEFAULT_DATE_FORMAT = "yyyy-MM-dd";
export const WC_PRODUCT_TYPES = ["subscription", "variable-subscription"];
export const PLUGIN_SETTINGS = wicketMembershipsSettings;
export const WP_ADMIN_URL = wicketMembershipsSettings.adminUrl;

/**
 * Format a numeric price value as a localized currency string.
 *
 * Uses the given currency code (for example the order's own currency). When
 * none is given, it uses the code from wicketMembershipsSettings, then "CAD".
 * A malformed code makes Intl.NumberFormat throw, so it falls back to "CAD".
 *
 * @param {string|number|null} price
 * @param {string|null} [currency] ISO 4217 code, for example "CAD".
 * @returns {string}
 */
export const formatCurrency = (price, currency) => {
  if (price === undefined || price === null || price === "") return "—";
  const num = parseFloat(price);
  if (isNaN(num)) return price;
  const format = (code) =>
    new Intl.NumberFormat(undefined, { style: "currency", currency: code }).format(num);
  try {
    return format(currency || PLUGIN_SETTINGS.currency || "CAD");
  } catch (error) {
    return format("CAD");
  }
};

/**
 * Format an ISO date string as YYYY-MM-DD with the full ISO 8601 string
 * (in MDP timezone) shown on hover via a title attribute.
 *
 * @param {string} isoString
 * @returns {JSX.Element|string}
 */
export const formatDateWithTooltip = (isoString) => {
  if (!isoString) return "";
  const mdpTimezone = PLUGIN_SETTINGS.WICKET_MSHIP_MDP_TIMEZONE || "UTC";
  const m = moment.tz(isoString, mdpTimezone);
  const dateDisplay = m.format("YYYY-MM-DD");
  const isoFull = m.format(); // ISO 8601 with timezone offset, e.g. 2026-10-05T00:00:00-04:00
  return <span title={isoFull}>{dateDisplay}</span>;
};
