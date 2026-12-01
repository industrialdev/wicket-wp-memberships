import { createRoot } from "react-dom/client";
import { useState, useEffect } from "react";
import { Spinner } from "@wordpress/components";
import { fetchMembershipTiers } from "../shared/services/api";
import { __ } from "@wordpress/i18n";

// Every Status and Category cell on the page reads from one request. Fetching
// per cell sent two MDP round trips per tier row, which is what made the tier
// list page slow.
let tiersByUuidPromise = null;
const getTiersByUuid = () => {
  if (tiersByUuidPromise === null) {
    tiersByUuidPromise = fetchMembershipTiers().then((tiers) =>
      Object.fromEntries(tiers.map((tier) => [tier.uuid, tier])),
    );
  }
  return tiersByUuidPromise;
};

const MembershipTierCellInfo = ({ tierUuid, tierField }) => {
  const [status, setStatus] = useState(null);

  useEffect(() => {
    getTiersByUuid()
      .then((tiersByUuid) => {
        const value = tiersByUuid[tierUuid]?.[tierField] ?? null;
        setStatus(value === null ? __("N/A", "wicket-memberships") : value);
      })
      .catch((error) => {
        console.log("Tier Info Error:");
        console.log(error);
      });
  }, []);

  return (
    <>
      {status === null && <Spinner />}
      {status !== null && status}
    </>
  );
};

// init multiple instances
const app = document.querySelectorAll(".wicket_memberships_tier_cell_info");
if (app) {
  app.forEach((el) => {
    createRoot(el).render(<MembershipTierCellInfo {...el.dataset} />);
  });
}
