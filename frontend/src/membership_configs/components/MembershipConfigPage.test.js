/**
 * The membership config page, rendered in jsdom with the REST API mocked.
 *
 * It checks that the page the admin sees still loads a record, shows its seasons, lets the admin
 * edit a season, and sends the save request the page always sent. It does not check layout.
 */
global.IS_REACT_ACT_ENVIRONMENT = true;
global.wicketMembershipsSettings = {
  WICKET_MSHIP_MDP_TIMEZONE: "America/New_York",
  WICKET_MSHIP_MULTI_TIER_RENEWALS: true,
  adminUrl: "http://localhost/wp/wp-admin/",
  currency: "CAD",
};

jest.mock("@wordpress/api-fetch", () => jest.fn());
jest.mock("../../shared/services/api", () => ({
  fetchWcProducts: jest.fn(),
}));
jest.mock("../tiers", () => jest.fn(() => null));

const React = require("react");
const { act } = require("react");
const { createRoot } = require("react-dom/client");
const apiFetch = require("@wordpress/api-fetch");
const { fetchWcProducts } = require("../../shared/services/api");
const MembershipConfigTiers = require("../tiers");
const MembershipConfigPage = require("./MembershipConfigPage").default;

const locales = (prefix) => ({
  en: {
    callout_header: `${prefix} header`,
    callout_content: `${prefix} content`,
    callout_button_label: `${prefix} button`,
  },
});

const post = () => ({
  id: 77,
  title: { rendered: "Gold &amp; Silver" },
  multi_tier_renewal: true,
  renewal_window_data: { days_count: 30, locales: locales("renewal") },
  late_fee_window_data: { days_count: 7, product_id: 99, locales: locales("late") },
  cycle_data: {
    cycle_type: "calendar",
    anniversary_data: {
      period_count: 1,
      period_type: "year",
      align_end_dates_enabled: false,
      align_end_dates_type: "first-day-of-month",
    },
    calendar_items: [
      { season_name: "Spring", active: true, start_date: "2026-04-01T04:00:00+00:00", end_date: "2026-06-30T03:59:59+00:00", unknown_key: "kept" },
      { season_name: "Summer", active: false, start_date: "2026-07-01T04:00:00+00:00", end_date: "2026-09-30T03:59:59+00:00" },
    ],
    proration: { enabled: true, rate: "monthly" },
  },
});

let container;
let root;

const flush = () => act(async () => { await new Promise((resolve) => setTimeout(resolve, 0)); });

const render = async (props) => {
  container = document.createElement("div");
  document.body.appendChild(container);
  root = createRoot(container);
  await act(async () => {
    root.render(
      React.createElement(MembershipConfigPage, {
        configCptSlug: "wicket_mship_config",
        configListUrl: "http://localhost/wp/wp-admin/edit.php?post_type=wicket_mship_config",
        tierListUrl: "",
        tierCptSlug: "wicket_mship_tier",
        tierMdpUuids: "",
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

const selectValue = async (select, value) => {
  const setter = Object.getOwnPropertyDescriptor(window.HTMLSelectElement.prototype, "value").set;
  await act(async () => {
    setter.call(select, value);
    select.dispatchEvent(new Event("change", { bubbles: true }));
  });
};

const byText = (selector, text) =>
  Array.from(container.querySelectorAll(selector)).find((el) => el.textContent.trim() === text);

// The text of a label without its required mark.
const labelText = (el) => el.textContent.replace(/\*$/, "").trim();

const labelOf = (text) =>
  Array.from(document.body.querySelectorAll("label")).find((el) => labelText(el) === text);

const byLabel = (text) => {
  const label = labelOf(text);

  return label ? document.getElementById(label.getAttribute("for")) : null;
};

beforeEach(() => {
  MembershipConfigTiers.mockClear();
  apiFetch.mockReset();
  fetchWcProducts.mockReset();
  fetchWcProducts.mockResolvedValue([{ id: 99, name: "Grace Product" }]);
  jest.spyOn(console, "log").mockImplementation(() => {});
});

afterEach(async () => {
  await act(async () => root.unmount());
  container.remove();
  jest.restoreAllMocks();
});

describe("a new membership config", () => {
  it("shows the same sections the page always showed", async () => {
    await render({});

    expect(container.querySelector("h1").textContent).toBe("Add New Membership Configuration");
    expect(byLabel("Membership Configuration Name")).not.toBeNull();
    expect(container.textContent).toContain("Multi-Tier Renewal");
    expect(byLabel("Renewal Window (Days)").value).toBe("1");
    expect(byLabel("Grace Period Window (Days)").value).toBe("0");
    expect(container.textContent).toContain("Cycle");
    expect(container.textContent).toContain("Seasons");
    expect(container.textContent).toContain("Enable Proration");
    expect(byText("button", "Save Membership Configuration")).toBeDefined();
  });

  it("does not send a save with no name, and reports it", async () => {
    await render({});

    await act(async () => {
      byText("button", "Save Membership Configuration").click();
    });

    expect(apiFetch).not.toHaveBeenCalled();
    expect(container.textContent).toContain("Membership Configuration Name is required");
  });

  it("creates the config with a POST to the post type route", async () => {
    apiFetch.mockResolvedValue({ id: 0 });
    await render({});

    await typeInto(byLabel("Membership Configuration Name"), "Fresh config");
    await act(async () => {
      byText("button", "Save Membership Configuration").click();
    });

    expect(apiFetch).toHaveBeenCalledTimes(1);
    const request = apiFetch.mock.calls[0][0];
    expect(request.path).toBe("/wp/v2/wicket_mship_config");
    expect(request.method).toBe("POST");
    expect(request.data.title).toBe("Fresh config");
    expect(request.data.status).toBe("publish");
    expect(request.data.cycle_data.proration).toEqual({ enabled: false, rate: "" });
  });
});

describe("an existing membership config", () => {
  beforeEach(() => {
    apiFetch.mockImplementation(({ method }) =>
      method === "POST" ? Promise.resolve({ id: 0 }) : Promise.resolve(post()),
    );
  });

  it("loads the record into the form", async () => {
    await render({ postId: "77" });

    expect(container.querySelector("h1").textContent).toBe("Edit Membership Configuration");
    expect(byLabel("Membership Configuration Name").value).toBe("Gold & Silver");
    expect(byLabel("Renewal Window (Days)").value).toBe("30");
    expect(byLabel("Grace Period Window (Days)").value).toBe("7");
    expect(container.textContent).toContain("Spring");
    expect(container.textContent).toContain("Summer");
    expect(container.textContent).toContain("Grace Product | ID: 99");
    expect(apiFetch.mock.calls[0][0].path).toBe("/wp/v2/wicket_mship_config/77");
  });

  it("saves the record with the payload the page always sent", async () => {
    await render({ postId: "77" });

    await act(async () => {
      byText("button", "Save Membership Configuration").click();
    });

    const request = apiFetch.mock.calls.find(([args]) => args.method === "POST")[0];
    const record = post();
    expect(request.path).toBe("/wp/v2/wicket_mship_config/77");
    expect(request.data).toEqual({
      title: "Gold & Silver",
      status: "publish",
      renewal_window_data: record.renewal_window_data,
      late_fee_window_data: record.late_fee_window_data,
      cycle_data: record.cycle_data,
      multi_tier_renewal: true,
    });
  });

  it("selects another grace period product and sends its ID", async () => {
    fetchWcProducts.mockResolvedValue([
      { id: 99, name: "Grace Product" },
      { id: 5, name: "Other Product" },
    ]);
    await render({ postId: "77" });

    const input = container.querySelector("#late_fee_product_id");
    await act(async () => {
      input.focus();
      input.dispatchEvent(new KeyboardEvent("keydown", { key: "ArrowDown", keyCode: 40, bubbles: true }));
    });
    // The menu renders in a portal on the body.
    const option = Array.from(document.body.querySelectorAll("[class*='select__option']")).find((el) => el.textContent.includes("Other Product"));
    await act(async () => {
      option.dispatchEvent(new MouseEvent("click", { bubbles: true }));
    });
    await act(async () => {
      byText("button", "Save Membership Configuration").click();
    });

    const request = apiFetch.mock.calls.find(([args]) => args.method === "POST")[0];
    expect(request.data.late_fee_window_data.product_id).toBe(5);
  });

  it("clears the grace period product to -1", async () => {
    await render({ postId: "77" });

    const clear = container.querySelector("#late_fee_product_select [class*='clear-indicator']");
    await act(async () => {
      clear.dispatchEvent(new MouseEvent("mousedown", { bubbles: true, button: 0 }));
    });
    await act(async () => {
      byText("button", "Save Membership Configuration").click();
    });

    const request = apiFetch.mock.calls.find(([args]) => args.method === "POST")[0];
    expect(request.data.late_fee_window_data.product_id).toBe("-1");
  });

  it("changes the renewal window and sends the new value", async () => {
    await render({ postId: "77" });

    await typeInto(byLabel("Renewal Window (Days)"), "45");
    await act(async () => {
      byText("button", "Save Membership Configuration").click();
    });

    const request = apiFetch.mock.calls.find(([args]) => args.method === "POST")[0];
    expect(request.data.renewal_window_data.days_count).toBe("45");
    expect(request.data.renewal_window_data.locales).toEqual(post().renewal_window_data.locales);
  });

  it("keeps the unknown keys of a season when the admin edits it", async () => {
    await render({ postId: "77" });

    // The first row's edit button.
    await act(async () => {
      container.querySelector("tbody tr button").click();
    });
    await typeInto(byLabel("Season Name"), "Spring renamed");
    await act(async () => {
      // The dialog renders in a portal on the body, not in the page container.
      Array.from(document.body.querySelectorAll("button")).find((el) => el.textContent.trim() === "Update Season").click();
    });
    await act(async () => {
      byText("button", "Save Membership Configuration").click();
    });

    const request = apiFetch.mock.calls.find(([args]) => args.method === "POST")[0];
    expect(request.data.cycle_data.calendar_items[0]).toEqual({
      ...post().cycle_data.calendar_items[0],
      season_name: "Spring renamed",
    });
    expect(request.data.cycle_data.calendar_items[0].unknown_key).toBe("kept");
    expect(request.data.cycle_data.calendar_items[1].season_name).toBe("Summer");
  });

  it("archives a season from its dialog", async () => {
    await render({ postId: "77" });

    await act(async () => {
      container.querySelectorAll("tbody tr button")[1].click();
    });
    await act(async () => {
      Array.from(document.body.querySelectorAll("button")).find((el) => el.textContent.includes("Archive")).click();
    });
    await act(async () => {
      byText("button", "Save Membership Configuration").click();
    });

    const request = apiFetch.mock.calls.find(([args]) => args.method === "POST")[0];
    expect(request.data.cycle_data.calendar_items.map((item) => item.season_name)).toEqual(["Spring"]);
  });

  it("sends proration off for an anniversary cycle, and keeps the rate", async () => {
    await render({ postId: "77" });

    const cycle = byLabel("Cycle");
    await act(async () => {
      const setter = Object.getOwnPropertyDescriptor(window.HTMLSelectElement.prototype, "value").set;
      setter.call(cycle, "anniversary");
      cycle.dispatchEvent(new Event("change", { bubbles: true }));
    });
    await act(async () => {
      byText("button", "Save Membership Configuration").click();
    });

    const request = apiFetch.mock.calls.find(([args]) => args.method === "POST")[0];
    expect(request.data.cycle_data.cycle_type).toBe("anniversary");
    expect(request.data.cycle_data.proration).toEqual({ enabled: false, rate: "monthly" });
  });

  it("shows the messages of a failed save, sentence by sentence", async () => {
    apiFetch.mockImplementation(({ method }) =>
      method === "POST"
        ? Promise.reject({ data: { params: { renewal_window_data: "The renewal window days count must be greater than 0. The renewal window callout data must not be empty." } } })
        : Promise.resolve(post()),
    );
    await render({ postId: "77" });

    await act(async () => {
      byText("button", "Save Membership Configuration").click();
    });
    await flush();

    expect(container.textContent).toContain("The renewal window days count must be greater than 0");
    expect(container.textContent).toContain("The renewal window callout data must not be empty");
  });
});

describe("the parts only the membership config page has", () => {
  beforeEach(() => {
    apiFetch.mockImplementation(({ method }) =>
      method === "POST" ? Promise.resolve({ id: 0 }) : Promise.resolve(post()),
    );
  });

  const savedRequest = () => apiFetch.mock.calls.find(([args]) => args.method === "POST")[0];

  it("toggles Multi-Tier Renewal and sends the new value", async () => {
    await render({ postId: "77" });

    const checkbox = byLabel("Multi-Tier Renewal");
    expect(checkbox.checked).toBe(true);
    await act(async () => {
      checkbox.click();
    });
    await act(async () => {
      byText("button", "Save Membership Configuration").click();
    });

    expect(savedRequest().data.multi_tier_renewal).toBe(false);
  });

  it("turns proration on with a rate and sends both", async () => {
    const record = post();
    record.cycle_data.proration = { enabled: false, rate: "" };
    apiFetch.mockImplementation(({ method }) =>
      method === "POST" ? Promise.resolve({ id: 0 }) : Promise.resolve(record),
    );
    await render({ postId: "77" });

    await act(async () => {
      byLabel("Enable Proration").click();
    });
    await selectValue(byLabel("Proration Rate"), "weekly");
    await act(async () => {
      byText("button", "Save Membership Configuration").click();
    });

    expect(savedRequest().data.cycle_data.proration).toEqual({ enabled: true, rate: "weekly" });
  });

  it("asks for a rate when proration is on and none is chosen", async () => {
    const record = post();
    record.cycle_data.proration = { enabled: false, rate: "" };
    apiFetch.mockImplementation(({ method }) => Promise.resolve(method === "POST" ? { id: 0 } : record));
    await render({ postId: "77" });

    await act(async () => {
      byLabel("Enable Proration").click();
    });
    await act(async () => {
      byText("button", "Save Membership Configuration").click();
    });

    expect(apiFetch.mock.calls.some(([args]) => args.method === "POST")).toBe(false);
    expect(container.textContent).toContain("Proration Rate is required");
  });

  it("hides proration on an anniversary cycle", async () => {
    await render({ postId: "77" });
    expect(container.textContent).toContain("Enable Proration");

    await selectValue(byLabel("Cycle"), "anniversary");

    expect(container.textContent).not.toContain("Enable Proration");
  });

  it("shows the connected tiers of a saved config", async () => {
    await render({ postId: "77", tierMdpUuids: "uuid-1,uuid-2", tierListUrl: "http://localhost/tiers" });

    expect(MembershipConfigTiers).toHaveBeenCalled();
    const props = MembershipConfigTiers.mock.calls[MembershipConfigTiers.mock.calls.length - 1][0];
    expect(props).toEqual({
      configPostId: "77",
      tierCptSlug: "wicket_mship_tier",
      tierMdpUuids: "uuid-1,uuid-2",
      tierListUrl: "http://localhost/tiers",
    });
  });

  it("does not show the connected tiers when no tier uses the config", async () => {
    await render({ postId: "77", tierMdpUuids: "" });

    expect(MembershipConfigTiers).not.toHaveBeenCalled();
  });
});

describe("front-end helpers", () => {
  beforeEach(() => {
    apiFetch.mockImplementation(({ method }) =>
      method === "POST" ? Promise.resolve({ id: 0 }) : Promise.resolve(post()),
    );
  });

  const clickSave = () =>
    act(async () => {
      byText("button", "Save Membership Configuration").click();
    });

  const describedBy = (field) => document.getElementById(field.getAttribute("aria-describedby"));

  describe("required fields", () => {
    it.each([
      "Membership Configuration Name",
      "Renewal Window (Days)",
      "Grace Period Window (Days)",
    ])("marks %s with a red asterisk and aria-required", async (label) => {
      await render({ postId: "77" });

      const mark = labelOf(label).querySelector(".wicket-required-mark");

      expect(byLabel(label).getAttribute("aria-required")).toBe("true");
      expect(mark).not.toBeNull();
      expect(mark.getAttribute("aria-hidden")).toBe("true");
      expect(mark.style.color).toBe("rgb(214, 54, 56)");
    });

    it("does not mark fields that are optional", async () => {
      await render({ postId: "77" });

      expect(byLabel("Cycle").getAttribute("aria-required")).toBeNull();
      expect(labelOf("Cycle").querySelector(".wicket-required-mark")).toBeNull();
      expect(labelOf("Product").querySelector(".wicket-required-mark")).toBeNull();
      expect(labelOf("Multi-Tier Renewal").querySelector(".wicket-required-mark")).toBeNull();
    });

    it("marks the membership period of an anniversary cycle, and labels its unit", async () => {
      await render({ postId: "77" });
      await selectValue(byLabel("Cycle"), "anniversary");

      expect(byLabel("Membership Period").getAttribute("aria-required")).toBe("true");
      expect(labelOf("Membership Period").querySelector(".wicket-required-mark")).not.toBeNull();
      expect(container.querySelector("select[aria-label='Membership period unit']")).not.toBeNull();
    });

    it("marks the three callout fields of each dialog as required", async () => {
      await render({ postId: "77" });

      await act(async () => {
        byText("button", "Callout Configuration").click();
      });

      ["Callout Header", "Callout Content", "Button Label"].forEach((label) => {
        expect(byLabel(label).getAttribute("aria-required")).toBe("true");
        expect(labelOf(label).querySelector(".wicket-required-mark")).not.toBeNull();
      });
    });

    it("marks the proration rate as required once proration is on", async () => {
      await render({ postId: "77" });

      expect(byLabel("Proration Rate").getAttribute("aria-required")).toBe("true");
      expect(labelOf("Proration Rate").querySelector(".wicket-required-mark")).not.toBeNull();
    });
  });

  describe("input limits", () => {
    it.each([
      ["Renewal Window (Days)", "-5", "1"],
      ["Renewal Window (Days)", "0", "1"],
      ["Renewal Window (Days)", "45", "45"],
      ["Renewal Window (Days)", "100000", "100000"],
      ["Grace Period Window (Days)", "-3", "0"],
      ["Grace Period Window (Days)", "0", "0"],
      ["Grace Period Window (Days)", "12", "12"],
    ])("%s: typing %s gives %s", async (label, typed, expected) => {
      await render({ postId: "77" });

      await typeInto(byLabel(label), typed);

      expect(byLabel(label).value).toBe(expected);
    });

    it("keeps the membership period at 1 or more", async () => {
      await render({ postId: "77" });
      await selectValue(byLabel("Cycle"), "anniversary");

      await typeInto(byLabel("Membership Period"), "0");
      expect(byLabel("Membership Period").value).toBe("1");

      await typeInto(byLabel("Membership Period"), "-2");
      expect(byLabel("Membership Period").value).toBe("1");

      await typeInto(byLabel("Membership Period"), "6");
      expect(byLabel("Membership Period").value).toBe("6");
    });

    it("sets the minimum and a step of 1, and no maximum", async () => {
      await render({ postId: "77" });

      expect(byLabel("Renewal Window (Days)").getAttribute("min")).toBe("1");
      expect(byLabel("Grace Period Window (Days)").getAttribute("min")).toBe("0");
      ["Renewal Window (Days)", "Grace Period Window (Days)"].forEach((label) => {
        expect(byLabel(label).getAttribute("step")).toBe("1");
        expect(byLabel(label).hasAttribute("max")).toBe(false);
      });
    });

    it("sends the limited value, not the typed one", async () => {
      await render({ postId: "77" });

      await typeInto(byLabel("Renewal Window (Days)"), "-9");
      await clickSave();

      const request = apiFetch.mock.calls.find(([args]) => args.method === "POST")[0];
      expect(request.data.renewal_window_data.days_count).toBe("1");
    });
  });

  describe("errors", () => {
    it("points the name field at its error, and clears it once the name is typed", async () => {
      await render({});
      expect(byLabel("Membership Configuration Name").getAttribute("aria-invalid")).toBe("false");

      await clickSave();
      const field = byLabel("Membership Configuration Name");

      expect(field.getAttribute("aria-invalid")).toBe("true");
      expect(describedBy(field).textContent).toContain("Membership Configuration Name is required");

      await typeInto(field, "Named");

      // The error goes away as the name is typed, before any new save.
      expect(byLabel("Membership Configuration Name").getAttribute("aria-invalid")).toBe("false");
      expect(byLabel("Membership Configuration Name").hasAttribute("aria-describedby")).toBe(false);
      expect(container.textContent).not.toContain("Membership Configuration Name is required");

      await typeInto(field, "");

      // The error does not come back until the next save.
      expect(byLabel("Membership Configuration Name").getAttribute("aria-invalid")).toBe("false");
    });

    it("points the proration rate at its error", async () => {
      const record = post();
      record.cycle_data.proration = { enabled: true, rate: "" };
      apiFetch.mockImplementation(({ method }) => Promise.resolve(method === "POST" ? { id: 0 } : record));
      await render({ postId: "77" });

      await clickSave();
      const field = byLabel("Proration Rate");

      expect(field.getAttribute("aria-invalid")).toBe("true");
      expect(describedBy(field).textContent).toContain("Proration Rate is required");
    });

    it("points each season field at its error in the season dialog", async () => {
      await render({ postId: "77" });

      await act(async () => {
        byText("button", "Add Season").click();
      });
      await act(async () => {
        Array.from(document.body.querySelectorAll("button")).find((el) => el.textContent.trim() === "Add Season" && el.type === "submit").click();
      });

      const name = byLabel("Season Name");
      const start = document.getElementById("season-start-date");
      const end = document.getElementById("season-end-date");

      [[name, "Season Name is required"], [start, "Season Start Date is required"], [end, "Season End Date is required"]].forEach(([field, message]) => {
        expect(field.getAttribute("aria-invalid")).toBe("true");
        expect(field.getAttribute("aria-required")).toBe("true");
        expect(describedBy(field).textContent).toContain(message);
      });
    });
  });

  describe("labels", () => {
    it("names the edit button of each season", async () => {
      await render({ postId: "77" });

      const buttons = Array.from(container.querySelectorAll("tbody tr button"));

      expect(buttons.map((button) => button.getAttribute("aria-label"))).toEqual(["Edit season Spring", "Edit season Summer"]);
    });

    it("names the grace period product select, and points its label at the input", async () => {
      await render({ postId: "77" });

      const input = byLabel("Product");

      expect(input.tagName).toBe("INPUT");
      expect(input.getAttribute("role")).toBe("combobox");
      expect(document.querySelectorAll("#late_fee_product_id")).toHaveLength(1);
    });

    it("labels the date pickers of the season dialog", async () => {
      await render({ postId: "77" });
      await act(async () => {
        container.querySelector("tbody tr button").click();
      });

      expect(byLabel("Start Date")).toBe(document.getElementById("season-start-date"));
      expect(byLabel("End Date")).toBe(document.getElementById("season-end-date"));
    });
  });
});

describe("loading problems", () => {
  const getRequests = () => apiFetch.mock.calls.filter(([args]) => args.method !== "POST");

  it("shows a load error for the record, keeps the form locked, and loads it on retry", async () => {
    let attempt = 0;
    apiFetch.mockImplementation(() => (++attempt === 1 ? Promise.reject(new Error("Boom")) : Promise.resolve(post())));
    await render({ postId: "77" });

    expect(container.textContent).toContain("Boom");
    expect(byText("button", "Save Membership Configuration").disabled).toBe(true);

    await act(async () => {
      byText("button", "Retry loading").click();
    });
    await flush();

    expect(getRequests()).toHaveLength(2);
    expect(container.textContent).not.toContain("Boom");
    expect(byLabel("Membership Configuration Name").value).toBe("Gold & Silver");
    expect(byText("button", "Save Membership Configuration").disabled).toBe(false);
  });

  it("shows a load error for the products and loads them on retry", async () => {
    apiFetch.mockResolvedValue(post());
    fetchWcProducts.mockRejectedValueOnce(new Error("No products"));
    await render({ postId: "77" });

    expect(container.textContent).toContain("No products");

    await act(async () => {
      byText("button", "Retry loading").click();
    });
    await flush();

    expect(fetchWcProducts).toHaveBeenCalledTimes(2);
    expect(container.textContent).not.toContain("No products");
  });
});

describe("saving", () => {
  let originalLocation;

  beforeEach(() => {
    originalLocation = window.location;
    delete window.location;
    window.location = { href: "http://localhost/wp/wp-admin/post.php" };
  });

  afterEach(() => {
    window.location = originalLocation;
  });

  const save = () =>
    act(async () => {
      byText("button", "Save Membership Configuration").click();
    });

  it("goes back to the list of configs once the save returns an ID", async () => {
    apiFetch.mockImplementation(({ method }) => Promise.resolve(method === "POST" ? { id: 77 } : post()));
    await render({ postId: "77" });

    await save();

    expect(window.location.href).toBe("http://localhost/wp/wp-admin/edit.php?post_type=wicket_mship_config");
  });

  it("stays on the page when the save returns no ID, and can be saved again", async () => {
    apiFetch.mockImplementation(({ method }) => Promise.resolve(method === "POST" ? {} : post()));
    await render({ postId: "77" });

    await save();

    expect(window.location.href).toBe("http://localhost/wp/wp-admin/post.php");
    expect(byText("button", "Save Membership Configuration").disabled).toBe(false);
  });
});

describe("callouts in several languages", () => {
  const frPost = () => {
    const record = post();
    record.renewal_window_data.locales.fr = {
      callout_header: "renewal fr header",
      callout_content: "renewal fr content",
      callout_button_label: "renewal fr button",
    };
    record.late_fee_window_data.locales.fr = {
      callout_header: "late fr header",
      callout_content: "late fr content",
      callout_button_label: "late fr button",
    };

    return record;
  };

  const saveDialog = () =>
    act(async () => {
      Array.from(document.body.querySelectorAll("button")).find((el) => el.type === "submit" && el.textContent.trim() === "Save").click();
    });

  it("edits the French callout of the renewal window and keeps the English one", async () => {
    apiFetch.mockImplementation(({ method }) => Promise.resolve(method === "POST" ? { id: 0 } : frPost()));
    await render({ postId: "77", languageCodes: "en,fr" });

    await act(async () => {
      container.querySelectorAll("button")[0];
      byText("button", "Callout Configuration").click();
    });
    expect(byLabel("Callout Header").value).toBe("renewal header");

    await selectValue(byLabel("Language"), "fr");
    expect(byLabel("Callout Header").value).toBe("renewal fr header");

    await typeInto(byLabel("Callout Header"), "nouvel en-tete");
    await saveDialog();
    await act(async () => {
      byText("button", "Save Membership Configuration").click();
    });

    const { renewal_window_data, late_fee_window_data } = apiFetch.mock.calls.find(([args]) => args.method === "POST")[0].data;

    expect(renewal_window_data.locales.fr.callout_header).toBe("nouvel en-tete");
    expect(renewal_window_data.locales.fr.callout_content).toBe("renewal fr content");
    expect(renewal_window_data.locales.en.callout_header).toBe("renewal header");
    expect(late_fee_window_data.locales.fr.callout_header).toBe("late fr header");
  });

  it("adds empty callouts for a language the saved record does not have yet", async () => {
    apiFetch.mockImplementation(({ method }) => Promise.resolve(method === "POST" ? { id: 0 } : post()));
    await render({ postId: "77", languageCodes: "en,fr" });

    await act(async () => {
      byText("button", "Callout Configuration").click();
    });
    await selectValue(byLabel("Language"), "fr");

    expect(byLabel("Callout Header").value).toBe("");
    expect(byLabel("Callout Content").value).toBe("");
    expect(byLabel("Button Label").value).toBe("");
  });
});

describe("a record saved before the current fields existed", () => {
  it("loads, shows safe defaults and saves a complete payload", async () => {
    const legacy = {
      id: 77,
      title: { rendered: "Old config" },
      renewal_window_data: { days_count: 30 },
      late_fee_window_data: { days_count: 7 },
      cycle_data: { cycle_type: "calendar" },
    };
    apiFetch.mockImplementation(({ method }) => Promise.resolve(method === "POST" ? { id: 0 } : legacy));
    await render({ postId: "77" });

    expect(byLabel("Membership Configuration Name").value).toBe("Old config");
    expect(container.textContent).not.toContain("could not be loaded");

    await act(async () => {
      byText("button", "Save Membership Configuration").click();
    });

    const data = apiFetch.mock.calls.find(([args]) => args.method === "POST")[0].data;

    expect(data.cycle_data.calendar_items).toEqual([]);
    expect(data.cycle_data.anniversary_data).toEqual(expect.objectContaining({ period_count: expect.anything(), period_type: expect.any(String) }));
    expect(data.multi_tier_renewal).toBe(false);
    expect(data.renewal_window_data.locales.en).toEqual({ callout_header: "", callout_content: "", callout_button_label: "" });
    expect(data.late_fee_window_data.product_id).toBeDefined();
  });
});
