import type { VercelRequest, VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { getSession, sameOrigin } from "../../lib/auth.js";

export default async function handler(req: VercelRequest, res: VercelResponse) {
  if (req.method !== "GET" && req.method !== "PATCH") { res.setHeader("Allow", "GET, PATCH"); return res.status(405).json({ ok: false, error: "method_not_allowed" }); }
  if (req.method === "PATCH" && !sameOrigin(req)) return res.status(403).json({ ok: false, error: "origin_not_allowed" });
  try {
    const session = await getSession(req);
    if (!session) return res.status(401).json({ ok: false, error: "authentication_required" });
    const sql = db();
    if (req.method === "GET") {
      const rows = await sql`SELECT id,email,first_name,last_name,phone,email_verified_at,marketing_consent,created_at
        FROM store_customers WHERE id=${session.customer_id} LIMIT 1`;
      if (!rows.length) return res.status(404).json({ ok: false, error: "account_not_found" });
      return res.status(200).json({ ok: true, customer: rows[0] });
    }
    const firstName = typeof req.body?.first_name === "string" ? req.body.first_name.trim() : "";
    const lastName = typeof req.body?.last_name === "string" ? req.body.last_name.trim() : "";
    const phone = typeof req.body?.phone === "string" ? req.body.phone.trim() : null;
    if (!firstName || firstName.length > 100 || !lastName || lastName.length > 100 || (phone && phone.length > 30)) {
      return res.status(400).json({ ok: false, error: "invalid_profile_details" });
    }
    const rows = await sql`UPDATE store_customers SET first_name=${firstName},last_name=${lastName},phone=${phone},updated_at=NOW()
      WHERE id=${session.customer_id} RETURNING id,email,first_name,last_name,phone,email_verified_at`;
    return res.status(200).json({ ok: true, customer: rows[0] });
  } catch (error) {
    console.error("[account/profile]", error);
    return res.status(503).json({ ok: false, error: "account_unavailable" });
  }
}
