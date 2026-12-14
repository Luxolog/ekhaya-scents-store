import type { VercelRequest, VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { getSession, sameOrigin } from "../../lib/auth.js";

export default async function handler(req: VercelRequest, res: VercelResponse) {
  if (!["GET", "POST", "DELETE"].includes(req.method || "")) { res.setHeader("Allow", "GET, POST, DELETE"); return res.status(405).json({ ok: false, error: "method_not_allowed" }); }
  if (req.method !== "GET" && !sameOrigin(req)) return res.status(403).json({ ok: false, error: "origin_not_allowed" });
  try {
    const session = await getSession(req);
    if (!session) return res.status(401).json({ ok: false, error: "authentication_required" });
    const sql = db();
    if (req.method === "GET") {
      const rows = await sql`SELECT id,recipient_name,phone,address_line1,address_line2,suburb,city,province,postal_code,country_code,is_default,created_at
        FROM store_customer_addresses WHERE customer_id=${session.customer_id} ORDER BY is_default DESC,created_at DESC`;
      return res.status(200).json({ ok: true, addresses: rows });
    }
    if (req.method === "DELETE") {
      const id = Number(req.query.id);
      if (!Number.isSafeInteger(id) || id <= 0) return res.status(400).json({ ok: false, error: "valid_address_id_required" });
      const rows = await sql`DELETE FROM store_customer_addresses WHERE id=${id} AND customer_id=${session.customer_id} RETURNING id`;
      return rows.length ? res.status(200).json({ ok: true }) : res.status(404).json({ ok: false, error: "address_not_found" });
    }
    const body = req.body || {};
    const recipient = typeof body.recipient_name === "string" ? body.recipient_name.trim() : "";
    const phone = typeof body.phone === "string" ? body.phone.trim() : null;
    const line1 = typeof body.address_line1 === "string" ? body.address_line1.trim() : "";
    const line2 = typeof body.address_line2 === "string" ? body.address_line2.trim() : null;
    const suburb = typeof body.suburb === "string" ? body.suburb.trim() : null;
    const city = typeof body.city === "string" ? body.city.trim() : "";
    const province = typeof body.province === "string" ? body.province.trim() : null;
    const postal = typeof body.postal_code === "string" ? body.postal_code.trim() : "";
    const country = typeof body.country_code === "string" ? body.country_code.trim().toUpperCase() : "ZA";
    if (!recipient || !line1 || !city || !postal || !/^[A-Z]{2}$/.test(country) ||
        recipient.length > 150 || line1.length > 200 || city.length > 100 || postal.length > 20 ||
        (phone && phone.length > 30) || (line2 && line2.length > 200) || (suburb && suburb.length > 100) || (province && province.length > 100)) {
      return res.status(400).json({ ok: false, error: "invalid_address_details" });
    }
    const makeDefault = body.is_default === true;
    const rows = await sql`WITH existing AS (
        SELECT COUNT(*)::int AS total FROM store_customer_addresses WHERE customer_id=${session.customer_id}
      ), cleared AS (
        UPDATE store_customer_addresses SET is_default=FALSE
        WHERE customer_id=${session.customer_id} AND (${makeDefault} OR (SELECT total FROM existing)=0)
      )
      INSERT INTO store_customer_addresses
        (customer_id,recipient_name,phone,address_line1,address_line2,suburb,city,province,postal_code,country_code,is_default)
      VALUES (${session.customer_id},${recipient},${phone},${line1},${line2},${suburb},${city},${province},${postal},${country},${makeDefault} OR (SELECT total FROM existing)=0)
      RETURNING id,recipient_name,phone,address_line1,address_line2,suburb,city,province,postal_code,country_code,is_default`;
    return res.status(201).json({ ok: true, address: rows[0] });
  } catch (error) {
    console.error("[account/addresses]", error);
    return res.status(503).json({ ok: false, error: "addresses_unavailable" });
  }
}
