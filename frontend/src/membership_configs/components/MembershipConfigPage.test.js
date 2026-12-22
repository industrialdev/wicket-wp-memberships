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

const byLabel = (text) => {
  const label = Array.from(document.body.querySelectorAll("label")).find((el) => el.textContent.trim() === text);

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

    const input = container.querySelector("#late_fee_product_id input");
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

    const clear = container.querySelector("#late_fee_product_id [class*='clear-indicator']");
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
