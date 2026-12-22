import { createRoot } from "react-dom/client";
import MembershipConfigPage from "./components/MembershipConfigPage";

const app = document.getElementById("create_membership_config");

if (app) {
  createRoot(app).render(<MembershipConfigPage {...app.dataset} />);
}
