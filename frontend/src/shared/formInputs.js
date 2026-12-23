/**
 * Keep a typed whole number at or above a minimum.
 *
 * The number fields of the config pages have a minimum but no maximum. An empty value stays empty,
 * so the admin can clear a field and type a new number.
 *
 * @param {string|number|null|undefined} value The typed value.
 * @param {number}                       min   The lowest allowed number.
 *
 * @return {string} The value as a string, at or above the minimum, or "" when it is empty or not a number.
 */
export const clampInteger = (value, min) => {
  if (value === "" || value === null || value === undefined) {
    return "";
  }

  const number = parseInt(value, 10);

  if (Number.isNaN(number)) {
    return "";
  }

  return String(Math.max(min, number));
};

/**
 * ARIA props of a required field.
 *
 * @param {Object}  options
 * @param {boolean} options.invalid Whether the field has an error now.
 * @param {string}  options.errorId The DOM ID of the element that shows the error.
 *
 * @return {Object} Props to spread on the field.
 */
export const requiredFieldProps = ({ invalid = false, errorId } = {}) => ({
  "aria-required": "true",
  "aria-invalid": invalid ? "true" : "false",
  ...(invalid && errorId ? { "aria-describedby": errorId } : {}),
});
