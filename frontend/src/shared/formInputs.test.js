import { clampInteger, requiredFieldProps } from "./formInputs";

describe("clampInteger", () => {
  it.each([
    ["30", 1, "30"],
    ["1", 1, "1"],
    ["0", 1, "1"],
    ["-5", 1, "1"],
    ["-5", 0, "0"],
    ["0", 0, "0"],
    ["12", 0, "12"],
    ["2.7", 1, "2"],
    ["100000", 1, "100000"],
  ])("turns %p with a minimum of %p into %p", (value, min, expected) => {
    expect(clampInteger(value, min)).toBe(expected);
  });

  it.each([[""], [null], [undefined], ["abc"]])("leaves %p empty so the admin can clear the field", (value) => {
    expect(clampInteger(value, 1)).toBe("");
  });

  it("has no maximum", () => {
    expect(clampInteger("99999999", 1)).toBe("99999999");
  });
});

describe("requiredFieldProps", () => {
  it("marks a valid required field", () => {
    expect(requiredFieldProps()).toEqual({ "aria-required": "true", "aria-invalid": "false" });
  });

  it("points an invalid field at its error", () => {
    expect(requiredFieldProps({ invalid: true, errorId: "error-name" })).toEqual({
      "aria-required": "true",
      "aria-invalid": "true",
      "aria-describedby": "error-name",
    });
  });

  it("does not point at an error when the field is valid", () => {
    expect(requiredFieldProps({ invalid: false, errorId: "error-name" })["aria-describedby"]).toBeUndefined();
  });
});
