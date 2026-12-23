/**
 * A small red asterisk for the label of a required field.
 *
 * It is hidden from screen readers. The field carries aria-required instead.
 */
const RequiredMark = () => (
  <span
    aria-hidden="true"
    className="wicket-required-mark"
    style={{ color: "#d63638", marginLeft: "2px" }}
  >
    *
  </span>
);

/**
 * A field label with the required mark after it.
 *
 * @param {Object}          props
 * @param {React.ReactNode} props.children The label text.
 */
export const RequiredLabel = ({ children }) => (
  <>
    {children}
    <RequiredMark />
  </>
);

export default RequiredMark;
