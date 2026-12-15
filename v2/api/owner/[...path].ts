import type { VercelRequest, VercelResponse } from "@vercel/node";
import owner_overview from "../../server/routes/owner/overview.js";
import owner_shipping_methods from "../../server/routes/owner/shipping-methods.js";
import owner_orders from "../../server/routes/owner/orders/index.js";
import owner_orders_fulfil from "../../server/routes/owner/orders/fulfil.js";
import owner_orders_refund from "../../server/routes/owner/orders/refund.js";
import owner_resellers from "../../server/routes/owner/resellers/index.js";
import owner_resellers_decision from "../../server/routes/owner/resellers/decision.js";
import owner_reseller_applications from "../../server/routes/owner/resellers/applications.js";
import owner_referral_payouts from "../../server/routes/owner/referral-payouts.js";
import owner_wholesale_orders from "../../server/routes/owner/wholesale-orders.js";

const routes: Record<string, (req: VercelRequest, res: VercelResponse) => unknown> = {
  "overview": owner_overview,
  "shipping-methods": owner_shipping_methods,
  "orders": owner_orders,
  "orders/fulfil": owner_orders_fulfil,
  "orders/refund": owner_orders_refund,
  "resellers": owner_resellers,
  "resellers/decision": owner_resellers_decision,
  "resellers/applications": owner_reseller_applications,
  "referral-payouts": owner_referral_payouts,
  "wholesale-orders": owner_wholesale_orders,
};

export default async function handler(req: VercelRequest, res: VercelResponse) {
  const raw = req.query.path;
  const parts = Array.isArray(raw) ? raw : typeof raw === "string" ? [raw] : [];
  const route = parts.join("/");
  const target = routes[route];
  if (!target) return res.status(404).json({ ok: false, error: "not_found" });
  return target(req, res);
}
