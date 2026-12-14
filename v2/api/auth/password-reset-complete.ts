import type { VercelRequest, VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { hashPassword, sha256, sameOrigin } from "../../lib/auth.js";

export default async function handler(req: VercelRequest, res: VercelResponse) {
  if (req.method !== "POST") { res.setHeader("Allow", "POST"); return res.status(405).json({ ok: false, error: "method_not_allowed" }); }
  if (!sameOrigin(req)) return res.status(403).json({ ok: false, error: "origin_not_allowed" });
  const token = typeof req.body?.token === "string" ? req.body.token : "";
  const password = typeof req.body?.password === "string" ? req.body.password : "";
  if (!token || token.length > 200 || password.length < 12 || password.length > 128) {
    return res.status(400).json({ ok: false, error: "invalid_reset_details", message: "Use a valid reset link and a password between 12 and 128 characters." });
  }

  try {
    const passwordHash = await hashPassword(password);
    const sql = db();
    const rows = await sql`WITH consumed AS (
        UPDATE store_email_tokens SET consumed_at=NOW()
        WHERE token_hash=${sha256(token)} AND purpose='reset_password'
          AND consumed_at IS NULL AND expires_at>NOW()
        RETURNING customer_id
      ), updated AS (
        UPDATE store_customers SET password_hash=${passwordHash},updated_at=NOW()
        WHERE id=(SELECT customer_id FROM consumed) AND status='active'
        RETURNING id
      ), removed AS (
        DELETE FROM store_customer_sessions WHERE customer_id IN (SELECT id FROM updated)
        RETURNING id
      )
      SELECT id FROM updated`;
    if (!rows.length) return res.status(400).json({ ok: false, error: "reset_link_expired_or_used", message: "This password reset link is invalid, expired or already used. Request a new link." });
    return res.status(200).json({ ok: true, message: "Your password has been updated. Please sign in again." });
  } catch (error) {
    console.error("[auth/password-reset-complete]", error);
    return res.status(503).json({ ok: false, error: "password_reset_unavailable" });
  }
}
