/**
 * The bundle config page, rendered in jsdom with the REST API mocked.
 *
 * The page shares its sections with the membership config page. These tests check the front-end
 * helpers on the bundle page: required marks, input limits and the name error.
 */
global.IS_REACT_ACT_ENVIRONMENT = true;
global.wicketMembershipsSettings = {
  WICKET_MSHIP_MDP_TIMEZONE: "America/New_York",
  adminUrl: "http://localhost/wp/wp-admin/",
  currency: "CAD",
};

jest.mock("@wordpress/api-fetch", () => jest.fn());
jest.mock("../../shared/services/api", () => ({
  fetchWcProducts: jest.fn().mockResolvedValue([]),
}));

const React = require("react");
const { act } = require("react");
const { createRoot } = require("react-dom/client");
const apiFetch = require("@wordpress/api-fetch");
const BundleConfigPage = require("./BundleConfigPage").default;

let container;
let root;

const flush = () => act(async () => { await new Promise((resolve) => setTimeout(resolve, 0)); });

const render = async (props = {}) => {
  container = document.createElement("div");
  document.body.appendChild(container);
  root = createRoot(container);
  await act(async () => {
    root.render(
      React.createElement(BundleConfigPage, {
        bundleConfigCptSlug: "wicket_mship_bcfg",
        bundleConfigListUrl: "http://localhost/wp/wp-admin/edit.php?post_type=wicket_mship_bcfg",
        languageCodes: "en",
        postId: "",
        ...props,
      }),
    );
  });
  await flush();
  await flush();
};

const typeInto = async (input, value) => {
  const setter = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, "value").set;
  await act(async () => {
    setter.call(input, value);
    input.dispatchEvent(new Event("input", { bubbles: true }));
  });
};

const labelText = (el) => el.textContent.replace(/\*$/, "").trim();
const labelOf = (text) => Array.from(document.body.querySelectorAll("label")).find((el) => labelText(el) === text);
const byLabel = (text) => {
  const label = labelOf(text);

  return label ? document.getElementById(label.getAttribute("for")) : null;
};

beforeEach(() => {
  apiFetch.mockReset();
  apiFetch.mockResolvedValue([]);
  jest.spyOn(console, "log").mockImplementation(() => {});
});

afterEach(async () => {
  await act(async () => root.unmount());
  container.remove();
  jest.restoreAllMocks();
});

describe("front-end helpers on the bundle config page", () => {
  it.each([
    "Bundle Configuration Name",
    "Renewal Window (Days)",
    "Grace Period Window (Days)",
  ])("marks %s with a red asterisk and aria-required", async (label) => {
    await render();

    const mark = labelOf(label).querySelector(".wicket-required-mark");

    expect(byLabel(label).getAttribute("aria-required")).toBe("true");
    expect(mark.getAttribute("aria-hidden")).toBe("true");
    expect(mark.style.color).toBe("rgb(214, 54, 56)");
  });

  it("marks the renewal type as required", async () => {
    await render();

    expect(labelOf("Renewal Type").querySelector(".wicket-required-mark")).not.toBeNull();
  });

  it("does not mark the optional eligible tiers", async () => {
    await render();

    expect(labelOf("Eligible Membership Tiers").querySelector(".wicket-required-mark")).toBeNull();
  });

  it.each([
    ["Renewal Window (Days)", "-5", "1"],
    ["Renewal Window (Days)", "0", "1"],
    ["Renewal Window (Days)", "60", "60"],
    ["Grace Period Window (Days)", "-3", "0"],
    ["Grace Period Window (Days)", "0", "0"],
  ])("%s: typing %s gives %s", async (label, typed, expected) => {
    await render();

    await typeInto(byLabel(label), typed);

    expect(byLabel(label).value).toBe(expected);
    expect(byLabel(label).hasAttribute("max")).toBe(false);
  });

  it("points the name field at its error, and clears it once the name is typed", async () => {
    await render();
    expect(byLabel("Bundle Configuration Name").getAttribute("aria-invalid")).toBe("false");

    await act(async () => {
      Array.from(container.querySelectorAll("button")).find((el) => el.type === "submit").click();
    });
    const field = byLabel("Bundle Configuration Name");

    expect(field.getAttribute("aria-invalid")).toBe("true");
    expect(document.getElementById(field.getAttribute("aria-describedby")).textContent).toContain(
      "Bundle Configuration Name is required",
    );

    await typeInto(field, "A bundle config");

    // The error goes away as the name is typed, and does not return when it is emptied again.
    expect(byLabel("Bundle Configuration Name").getAttribute("aria-invalid")).toBe("false");
    expect(container.textContent).not.toContain("Bundle Configuration Name is required");

    await typeInto(field, "");

    expect(byLabel("Bundle Configuration Name").getAttribute("aria-invalid")).toBe("false");
  });

  it("marks the renewal form page as required when the renewal type is the form flow", async () => {
    apiFetch.mockImplementation(({ path }) =>
      String(path).includes("/wicket_mship_bcfg/9")
        ? Promise.resolve({
            id: 9,
            title: { rendered: "Form flow bundle" },
            renewal_window_data: { days_count: 30, locales: { en: { callout_header: "h", callout_content: "c", callout_button_label: "b" } } },
            late_fee_window_data: { days_count: 7, product_id: "-1", locales: { en: { callout_header: "h", callout_content: "c", callout_button_label: "b" } } },
            cycle_data: { cycle_type: "anniversary", anniversary_data: { period_count: 1, period_type: "year" }, calendar_items: [] },
            bundle_config_data: { renewal_type: "form_page", renewal_form_page_id: "", eligible_tier_ids: [] },
          })
        : Promise.resolve([]),
    );
    await render({ postId: "9" });

    expect(labelOf("Renewal Form Page").querySelector(".wicket-required-mark")).not.toBeNull();
  });
});
