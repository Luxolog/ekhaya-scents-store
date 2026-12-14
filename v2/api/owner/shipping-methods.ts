import type { VercelRequest, VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { getSession, sameOrigin } from "../../lib/auth.js";

export default async function handler(req: VercelRequest, res: VercelResponse) {
  if (req.method !== "GET" && req.method !== "POST") { res.setHeader("Allow", "GET, POST"); return res.status(405).json({ ok: false, error: "method_not_allowed" }); }
  if (req.method === "POST" && !sameOrigin(req)) return res.status(403).json({ ok: false, error: "origin_not_allowed" });
  try {
    const sql = db();
    if (req.method === "GET") {
      const rows = await sql`SELECT code,label,service_type,amount_cents,estimated_min_days,estimated_max_days
        FROM store_shipping_methods WHERE is_active=TRUE ORDER BY sort_order,label`;
      return res.status(200).json({ ok: true, methods: rows });
    }
    const session = await getSession(req);
    if (!session) return res.status(401).json({ ok: false, error: "authentication_required" });
    const access = await sql`SELECT role FROM store_admin_users WHERE customer_id=${session.customer_id} AND status='active' LIMIT 1`;
    if (!access.length || access[0].role !== "owner") return res.status(403).json({ ok: false, error: "owner_access_required" });
    const body = req.body || {};
    const code = typeof body.code === "string" ? body.code.trim().toLowerCase() : "";
    const label = typeof body.label === "string" ? body.label.trim() : "";
    const serviceType = body.service_type;
    const amount = Number(body.amount_zar);
    const minDays = body.estimated_min_days == null ? null : Number(body.estimated_min_days);
    const maxDays = body.estimated_max_days == null ? null : Number(body.estimated_max_days);
    if (!/^[a-z0-9][a-z0-9_-]{1,49}$/.test(code) || !label || label.length > 120 ||
        !["delivery", "collection"].includes(serviceType) || !Number.isFinite(amount) || amount < 0 || amount > 100000 ||
        (minDays !== null && (!Number.isInteger(minDays) || minDays < 0 || minDays > 90)) ||
        (maxDays !== null && (!Number.isInteger(maxDays) || maxDays < 0 || maxDays > 90)) ||
        (minDays !== null && maxDays !== null && maxDays < minDays)) {
      return res.status(400).json({ ok: false, error: "invalid_shipping_method" });
    }
    const cents = Math.round(amount * 100);
    const active = body.is_active === true;
    const sortOrder = Number.isInteger(body.sort_order) ? Math.max(0, Math.min(10000, body.sort_order)) : 100;
    const rows = await sql`INSERT INTO store_shipping_methods
        (code,label,service_type,amount_cents,estimated_min_days,estimated_max_days,is_active,sort_order)
      VALUES (${code},${label},${serviceType},${cents},${minDays},${maxDays},${active},${sortOrder})
      ON CONFLICT (code) DO UPDATE SET label=EXCLUDED.label,service_type=EXCLUDED.service_type,
        amount_cents=EXCLUDED.amount_cents,estimated_min_days=EXCLUDED.estimated_min_days,
        estimated_max_days=EXCLUDED.estimated_max_days,is_active=EXCLUDED.is_active,
        sort_order=EXCLUDED.sort_order,updated_at=NOW()
      RETURNING code,label,service_type,amount_cents,estimated_min_days,estimated_max_days,is_active`;
    return res.status(200).json({ ok: true, method: rows[0] });
  } catch (error) {
    console.error("[owner/shipping-methods]", error);
    return res.status(503).json({ ok: false, error: "shipping_settings_unavailable" });
  }
}
