import type { VercelRequest, VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { getSession } from "../../lib/auth.js";

export default async function handler(req: VercelRequest, res: VercelResponse) {
  if (req.method !== "GET") { res.setHeader("Allow", "GET"); return res.status(405).json({ ok: false, error: "method_not_allowed" }); }
  try {
    const session = await getSession(req);
    if (!session) return res.status(401).json({ ok: false, error: "authentication_required" });
    const sql = db();
    const access = await sql`SELECT role FROM store_admin_users WHERE customer_id=${session.customer_id} AND status='active' LIMIT 1`;
    if (!access.length || !["owner", "admin"].includes(String(access[0].role))) {
      return res.status(403).json({ ok: false, error: "owner_access_required" });
    }
    const rows = await sql`SELECT
      (SELECT COUNT(*)::int FROM store_customers WHERE status='active') AS active_customers,
      (SELECT COUNT(*)::int FROM store_customers WHERE email_verified_at IS NOT NULL) AS verified_customers,
      (SELECT COUNT(*)::int FROM store_customers WHERE email_verified_at IS NULL) AS unverified_customers,
      (SELECT COUNT(*)::int FROM store_products WHERE is_active=TRUE) AS active_products,
      (SELECT COUNT(*)::int FROM store_orders) AS total_orders,
      (SELECT COUNT(*)::int FROM store_orders WHERE status='pending_payment') AS pending_payment_orders,
      (SELECT COUNT(*)::int FROM store_orders WHERE status='paid') AS paid_orders,
      (SELECT COUNT(*)::int FROM store_orders WHERE status='fulfilled') AS fulfilled_orders,
      (SELECT COUNT(*)::int FROM store_orders WHERE status='cancelled') AS cancelled_orders,
      (SELECT COALESCE(SUM(total_cents),0)::bigint FROM store_orders WHERE status IN ('paid','processing','fulfilled')) AS paid_order_value_cents,
      (SELECT COUNT(*)::int FROM store_referral_partners WHERE status='pending') AS pending_referral_applications,
      (SELECT COUNT(*)::int FROM store_referral_partners WHERE status='approved') AS approved_referral_partners,
      (SELECT COUNT(*)::int FROM store_commission_ledger WHERE status='pending' AND entry_type='commission') AS pending_commissions,
      (SELECT COALESCE(SUM(amount_cents),0)::bigint FROM store_commission_ledger WHERE status='pending' AND entry_type='commission') AS pending_commission_value_cents,
      (SELECT COUNT(*)::int FROM store_wholesale_resellers WHERE status='pending') AS pending_wholesale_applications,
      (SELECT COUNT(*)::int FROM store_wholesale_resellers WHERE status='approved') AS approved_wholesale_resellers
    `;
    return res.status(200).json({ ok: true, role: access[0].role, overview: rows[0] });
  } catch (error) {
    console.error("[owner/overview]", error);
    return res.status(503).json({ ok: false, error: "owner_dashboard_unavailable" });
  }
}
