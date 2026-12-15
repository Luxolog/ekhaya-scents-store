import type { VercelRequest, VercelResponse } from "@vercel/node";
import account_addresses from "../../server/routes/account/addresses.js";
import account_orders from "../../server/routes/account/orders.js";
import account_password from "../../server/routes/account/password.js";
import account_profile from "../../server/routes/account/profile.js";
import account_referrals from "../../server/routes/account/referrals.js";
import account_reseller from "../../server/routes/account/reseller.js";
import account_wholesale_orders from "../../server/routes/account/wholesale-orders.js";
import account_rewards from "../../server/routes/account/rewards.js";

const routes: Record<string, (req: VercelRequest, res: VercelResponse) => unknown> = {
  "addresses": account_addresses,
  "orders": account_orders,
  "password": account_password,
  "profile": account_profile,
  "referrals": account_referrals,
  "reseller": account_reseller,
  "wholesale-orders": account_wholesale_orders,
  "rewards": account_rewards,
};

export default async function handler(req: VercelRequest, res: VercelResponse) {
  const raw = req.query.path;
  const parts = Array.isArray(raw) ? raw : typeof raw === "string" ? [raw] : [];
  const route = parts.join("/");
  const target = routes[route];
  if (!target) return res.status(404).json({ ok: false, error: "not_found" });
  return target(req, res);
}
