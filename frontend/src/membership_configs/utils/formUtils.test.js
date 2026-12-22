/**
 * Form utils of the membership config page.
 *
 * The page used to build its form state, its save payload and its error list inline. The legacy*
 * functions below are a copy of that inline code, from before the page moved onto the shared
 * components. Every test compares the new utils with them, so the move cannot change what the page
 * sends to the REST API.
 */
import {
  addSeason,
  buildMembershipConfigPayload,
  createDefaultForm,
  normalizeMembershipConfigPostToForm,
  removeSeason,
  replaceSeason,
  setProration,
  validateMembershipConfigForm,
} from "./formUtils";
import { normalizeApiErrors } from "../../membership_bundle_configs/utils/formUtils";

const LANGUAGES = ["en", "fr"];

// ---------------------------------------------------------------------------
// Legacy behavior, copied from the inline code of edit.js before the move.
// ---------------------------------------------------------------------------

const legacyDefaultForm = (languageCodesArray) => {
  let default_locales = {};
  languageCodesArray.forEach((code) => {
    default_locales[code] = {
      callout_header: "",
      callout_content: "",
      callout_button_label: "",
    };
  });

  return {
    name: "",
    multi_tier_renewal: false,
    renewal_window_data: { days_count: "1", locales: default_locales },
    late_fee_window_data: {
      days_count: "0",
      product_id: "-1",
      locales: default_locales,
    },
    cycle_data: {
      cycle_type: "calendar",
      anniversary_data: {
        period_count: "1",
        period_type: "year",
        align_end_dates_enabled: false,
        align_end_dates_type: "first-day-of-month",
      },
      calendar_items: [],
      proration: { enabled: false, rate: "" },
    },
  };
};

// What the page did with the record it loaded.
const legacyFormFromPost = (post) => ({
  name: post.title.rendered,
  renewal_window_data: post.renewal_window_data,
  late_fee_window_data: post.late_fee_window_data,
  cycle_data: post.cycle_data,
  multi_tier_renewal: post.multi_tier_renewal,
});

// What handleSubmit() sent.
const legacyPayload = (form) => {
  const proration = {
    enabled: false,
    rate: "",
    ...(form.cycle_data.proration ?? {}),
  };

  return {
    title: form.name,
    status: "publish",
    renewal_window_data: form.renewal_window_data,
    late_fee_window_data: form.late_fee_window_data,
    cycle_data: {
      ...form.cycle_data,
      proration: {
        enabled: form.cycle_data.cycle_type === "calendar" && proration.enabled === true,
        rate: proration.rate,
      },
    },
    multi_tier_renewal: form.multi_tier_renewal,
  };
};

// What validateForm() reported.
const legacyValidate = (form) => {
  const proration = {
    enabled: false,
    rate: "",
    ...(form.cycle_data.proration ?? {}),
  };
  const errors = [];

  if (form.name.length === 0) {
    errors.push("Membership Configuration Name is required");
  }

  if (
    form.cycle_data.cycle_type === "calendar" &&
    proration.enabled === true &&
    proration.rate === ""
  ) {
    errors.push("Proration Rate is required");
  }

  return errors;
};

// What the catch block of handleSubmit() showed.
const legacyErrors = (error) => {
  let newErrors = [];

  Object.keys(error.data.params).forEach((key) => {
    let errors = error.data.params[key].split(/(?<=[.?!])\s+|\.$/);
    newErrors = newErrors
      .concat(errors)
      .filter((sentence) => sentence.trim() !== "");
  });

  return newErrors;
};

// ---------------------------------------------------------------------------
// Fixtures: records as the REST API returns them.
// ---------------------------------------------------------------------------

const locales = (prefix) => ({
  en: {
    callout_header: `${prefix} header`,
    callout_content: `${prefix} content`,
    callout_button_label: `${prefix} button`,
  },
  fr: {
    callout_header: `${prefix} entête`,
    callout_content: `${prefix} contenu`,
    callout_button_label: `${prefix} bouton`,
  },
});

const season = (name, start, end, extra = {}) => ({
  season_name: name,
  active: true,
  start_date: start,
  end_date: end,
  ...extra,
});

const anniversary = {
  period_count: 3,
  period_type: "month",
  align_end_dates_enabled: true,
  align_end_dates_type: "last-day-of-month",
};

const posts = {
  "calendar with proration": {
    title: { rendered: "Calendar config" },
    multi_tier_renewal: true,
    renewal_window_data: { days_count: 30, locales: locales("renewal") },
    late_fee_window_data: { days_count: 7, product_id: 99, locales: locales("late") },
    cycle_data: {
      cycle_type: "calendar",
      anniversary_data: anniversary,
      calendar_items: [
        season("Spring", "2026-04-01T04:00:00+00:00", "2026-06-30T03:59:59+00:00"),
        season("Summer", "2026-07-01T04:00:00+00:00", "2026-09-30T03:59:59+00:00", { unknown_key: "kept" }),
      ],
      proration: { enabled: true, rate: "monthly" },
    },
  },
  "calendar saved before proration existed": {
    title: { rendered: "Older config" },
    multi_tier_renewal: false,
    renewal_window_data: { days_count: 10, locales: locales("renewal") },
    late_fee_window_data: { days_count: 0, product_id: "-1", locales: locales("late") },
    cycle_data: {
      cycle_type: "calendar",
      anniversary_data: anniversary,
      calendar_items: [season("Year", "2026-01-01T05:00:00+00:00", "2027-01-01T04:59:59+00:00")],
    },
  },
  "anniversary with a leftover proration block": {
    title: { rendered: "Anniversary config" },
    multi_tier_renewal: false,
    renewal_window_data: { days_count: 14, locales: locales("renewal") },
    late_fee_window_data: { days_count: 3, product_id: 12, locales: locales("late") },
    cycle_data: {
      cycle_type: "anniversary",
      anniversary_data: anniversary,
      calendar_items: [],
      proration: { enabled: true, rate: "daily" },
    },
  },
};

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

describe("createDefaultForm", () => {
  it("matches the initial state the page used to build inline", () => {
    expect(createDefaultForm(LANGUAGES)).toEqual(legacyDefaultForm(LANGUAGES));
  });

  it("gives each callout one empty locale per language", () => {
    const form = createDefaultForm(["en"]);

    expect(form.renewal_window_data.locales).toEqual({
      en: { callout_header: "", callout_content: "", callout_button_label: "" },
    });
  });
});

describe("buildMembershipConfigPayload", () => {
  it.each(Object.keys(posts))("sends what the page sent for a loaded record: %s", (label) => {
    const post = posts[label];

    const payload = buildMembershipConfigPayload(
      normalizeMembershipConfigPostToForm(post, LANGUAGES),
    );

    expect(payload).toEqual(legacyPayload(legacyFormFromPost(post)));
  });

  it("sends what the page sent for a new config", () => {
    const form = { ...createDefaultForm(LANGUAGES), name: "New config" };

    expect(buildMembershipConfigPayload(form)).toEqual(legacyPayload(form));
  });

  it("turns proration off for an anniversary cycle and keeps the rate", () => {
    const payload = buildMembershipConfigPayload(
      normalizeMembershipConfigPostToForm(posts["anniversary with a leftover proration block"], LANGUAGES),
    );

    expect(payload.cycle_data.proration).toEqual({ enabled: false, rate: "daily" });
  });

  it("reads a record saved before proration existed as proration off", () => {
    const payload = buildMembershipConfigPayload(
      normalizeMembershipConfigPostToForm(posts["calendar saved before proration existed"], LANGUAGES),
    );

    expect(payload.cycle_data.proration).toEqual({ enabled: false, rate: "" });
  });

  it("keeps unknown keys of a season and of the cycle data", () => {
    const post = JSON.parse(JSON.stringify(posts["calendar with proration"]));
    post.cycle_data.recurring_season = { month: 4 };

    const payload = buildMembershipConfigPayload(normalizeMembershipConfigPostToForm(post, LANGUAGES));

    expect(payload.cycle_data.calendar_items[1].unknown_key).toBe("kept");
    expect(payload.cycle_data.recurring_season).toEqual({ month: 4 });
  });
});

describe("normalizeMembershipConfigPostToForm", () => {
  it("decodes HTML entities in the title", () => {
    const post = { ...posts["calendar with proration"], title: { rendered: "Fish &amp; Chips &#8211; Gold" } };

    expect(normalizeMembershipConfigPostToForm(post, LANGUAGES).name).toBe("Fish & Chips – Gold");
  });

  it("fills a language the saved callouts do not have", () => {
    const post = JSON.parse(JSON.stringify(posts["calendar with proration"]));
    delete post.renewal_window_data.locales.fr;

    const form = normalizeMembershipConfigPostToForm(post, LANGUAGES);

    expect(form.renewal_window_data.locales.fr).toEqual({
      callout_header: "",
      callout_content: "",
      callout_button_label: "",
    });
    expect(form.renewal_window_data.locales.en.callout_header).toBe("renewal header");
  });
});

describe("validateMembershipConfigForm", () => {
  const base = () => ({ ...createDefaultForm(LANGUAGES), name: "Config" });

  it.each([
    ["a name", { name: "" }],
    ["a proration rate", { cycle_data: { ...createDefaultForm(LANGUAGES).cycle_data, proration: { enabled: true, rate: "" } } }],
    ["both", { name: "", cycle_data: { ...createDefaultForm(LANGUAGES).cycle_data, proration: { enabled: true, rate: "" } } }],
    ["nothing when valid", {}],
    ["no rate needed on an anniversary cycle", { cycle_data: { ...createDefaultForm(LANGUAGES).cycle_data, cycle_type: "anniversary", proration: { enabled: true, rate: "" } } }],
  ])("reports the same errors as before: %s", (_label, changes) => {
    const form = { ...base(), ...changes };

    expect(validateMembershipConfigForm(form)).toEqual(legacyValidate(form));
  });
});

describe("season helpers", () => {
  const cycle = () => ({
    cycle_type: "calendar",
    calendar_items: [season("A", "2026-01-01", "2026-03-31", { extra: 1 }), season("B", "2026-04-01", "2026-06-30")],
  });

  it("appends a new season", () => {
    const result = addSeason(cycle(), season("C", "2026-07-01", "2026-09-30"));

    expect(result.calendar_items.map((item) => item.season_name)).toEqual(["A", "B", "C"]);
  });

  it("replaces one season and keeps the keys it had", () => {
    const original = cycle().calendar_items[0];

    const result = replaceSeason(cycle(), 0, { ...original, season_name: "A renamed" });

    expect(result.calendar_items[0]).toEqual({ ...original, season_name: "A renamed" });
    expect(result.calendar_items[0].extra).toBe(1);
    expect(result.calendar_items[1].season_name).toBe("B");
  });

  it("removes only the season at the index", () => {
    const result = removeSeason(cycle(), 0);

    expect(result.calendar_items.map((item) => item.season_name)).toEqual(["B"]);
  });

  it("does not change the cycle data it was given", () => {
    const original = cycle();
    const copy = JSON.parse(JSON.stringify(original));

    addSeason(original, season("C", "2026-07-01", "2026-09-30"));
    replaceSeason(original, 1, season("B2", "2026-04-01", "2026-06-30"));
    removeSeason(original, 0);

    expect(original).toEqual(copy);
  });
});

describe("setProration", () => {
  it("merges changes into the proration block and keeps the rest of the cycle data", () => {
    const cycle = { cycle_type: "calendar", calendar_items: [], proration: { enabled: false, rate: "daily" } };

    expect(setProration(cycle, { enabled: true })).toEqual({
      cycle_type: "calendar",
      calendar_items: [],
      proration: { enabled: true, rate: "daily" },
    });
  });

  it("starts from proration off when the cycle data has no block", () => {
    expect(setProration({ cycle_type: "calendar" }, { rate: "weekly" }).proration).toEqual({
      enabled: false,
      rate: "weekly",
    });
  });
});

describe("error messages of a failed save", () => {
  it("splits server messages into sentences, as the page did", () => {
    const error = {
      data: {
        params: {
          renewal_window_data: "The renewal window days count must be greater than 0. The renewal window callout data must not be empty.",
          cycle_data: "The season dates must not overlap.",
        },
      },
    };

    expect(normalizeApiErrors(error)).toEqual(legacyErrors(error));
  });
});
