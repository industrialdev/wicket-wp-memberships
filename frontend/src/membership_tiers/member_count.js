import { createRoot } from "react-dom/client";
import apiFetch from "@wordpress/api-fetch";
import { useState, useEffect } from "react";
import { addQueryArgs } from "@wordpress/url";
import { Spinner } from "@wordpress/components";
import { PLUGIN_API_URL } from "../shared/constants";

// The endpoint returns counts for every tier in one response, so all
// "# Members" cells share a single request instead of one per row.
let tierCountsPromise = null;
const getTierCounts = () => {
  if (tierCountsPromise === null) {
    tierCountsPromise = apiFetch({
      path: addQueryArgs(`${PLUGIN_API_URL}/membership_tier_info`, {
        "properties[]": "count",
      }),
    }).then((tiersInfo) => tiersInfo.tier_data);
  }
  return tierCountsPromise;
};

const MembershipTierCount = ({ tierUuid }) => {
  const [memberCount, setMemberCount] = useState(null);

  useEffect(() => {
    getTierCounts()
      .then((tierData) => {
        setMemberCount(tierData[tierUuid]?.count ?? 0);
      })
      .catch((error) => {
        console.log("Tier Info Error:");
        console.log(error);
      });
  }, []);

  return (
    <>
      {memberCount === null && <Spinner />}
      {memberCount !== null && memberCount}
    </>
  );
};

// init multiple instances
const app = document.querySelectorAll(
  ".wicket_memberships_tier_cell_member_count",
);
if (app) {
  app.forEach((el) => {
    createRoot(el).render(<MembershipTierCount {...el.dataset} />);
  });
}
