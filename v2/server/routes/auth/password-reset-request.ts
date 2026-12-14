import type { VercelRequest, VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { normaliseEmail, randomToken, sha256, sameOrigin } from "../../lib/auth.js";

function escapeHtml(value: string) {
  return value.replace(/[&<>"']/g, character => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[character] || character);
}

export default async function handler(req: VercelRequest, res: VercelResponse) {
  if (req.method !== "POST") { res.setHeader("Allow", "POST"); return res.status(405).json({ ok: false, error: "method_not_allowed" }); }
  if (!sameOrigin(req)) return res.status(403).json({ ok: false, error: "origin_not_allowed" });
  const email = normaliseEmail(req.body?.email);
  if (!/^[^\\s@]+@[^\\s@]+\\.[^\\s@]+$/.test(email)) return res.status(200).json({ ok: true, message: "If an eligible account exists, password reset instructions will be sent." });

  try {
    const sql = db();
    const customers = await sql`SELECT id, first_name FROM store_customers WHERE email=${email} AND status='active' AND email_verified_at IS NOT NULL LIMIT 1`;
    if (customers.length) {
      const customer = customers[0];
      const token = randomToken(32);
      await sql`UPDATE store_email_tokens SET consumed_at=NOW() WHERE customer_id=${customer.id} AND purpose='reset_password' AND consumed_at IS NULL`;
      await sql`INSERT INTO store_email_tokens (customer_id,token_hash,purpose,expires_at)
        VALUES (${customer.id},${sha256(token)},'reset_password',NOW()+INTERVAL '30 minutes')`;
      const apiKey = process.env.RESEND_API_KEY;
      const baseUrl = process.env.STORE_PUBLIC_URL;
      if (apiKey && baseUrl) {
        const resetUrl = new URL("/account/reset-password", baseUrl);
        resetUrl.searchParams.set("token", token);
        const firstName = escapeHtml(String(customer.first_name || "there"));
        const mail = await fetch("https://api.resend.com/emails", {
          method: "POST",
          headers: { Authorization: `Bearer ${apiKey}`, "Content-Type": "application/json" },
          body: JSON.stringify({ from: process.env.STORE_EMAIL_FROM || "Ekhaya Scents <hello@ekhayascents.co.za>", to: [email], subject: "Reset your Ekhaya Scents password", html: `<p>Hello ${firstName},</p><p>We received a request to reset your Ekhaya Scents account password.</p><p><a href="${resetUrl.toString()}">Choose a new password</a></p><p>This link expires in 30 minutes. If you did not request this, you can ignore this email.</p>` })
        });
        if (!mail.ok) console.error("[auth/password-reset-request] email provider rejected message", mail.status);
      } else {
        console.error("[auth/password-reset-request] email provider or STORE_PUBLIC_URL is not configured");
      }
    }
    return res.status(200).json({ ok: true, message: "If an eligible account exists, password reset instructions will be sent." });
  } catch (error) {
    console.error("[auth/password-reset-request]", error);
    return res.status(200).json({ ok: true, message: "If an eligible account exists, password reset instructions will be sent." });
  }
}
