import type { VercelRequest, VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { hashPassword, normaliseEmail, randomToken, sha256, sameOrigin } from "../../lib/auth.js";

export default async function handler(req: VercelRequest, res: VercelResponse) {
  if (req.method !== "POST") { res.setHeader("Allow","POST"); return res.status(405).json({ok:false,error:"method_not_allowed"}); }
  if (!sameOrigin(req)) return res.status(403).json({ok:false,error:"origin_not_allowed"});
  const body = req.body || {};
  const email = normaliseEmail(body.email);
  const firstName = typeof body.first_name === "string" ? body.first_name.trim() : "";
  const lastName = typeof body.last_name === "string" ? body.last_name.trim() : "";
  const password = typeof body.password === "string" ? body.password : "";
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) || !firstName || !lastName || password.length < 12 || password.length > 128) {
    return res.status(400).json({ok:false,error:"invalid_registration_details",message:"Enter a valid email, your name and a password of at least 12 characters."});
  }
  try {
    const sql = db();
    const passwordHash = await hashPassword(password);
    const inserted = await sql`INSERT INTO store_customers (email,password_hash,first_name,last_name,marketing_consent,marketing_consent_at)
      VALUES (${email},${passwordHash},${firstName},${lastName},${body.marketing_consent===true},CASE WHEN ${body.marketing_consent===true} THEN NOW() ELSE NULL END)
      ON CONFLICT (email) DO NOTHING RETURNING id`;
    if (!inserted.length) return res.status(409).json({ok:false,error:"email_already_registered"});
    const customerId = inserted[0].id;
    const token = randomToken(32);
    await sql`INSERT INTO store_email_tokens (customer_id,token_hash,purpose,expires_at)
      VALUES (${customerId},${sha256(token)},'verify_email',NOW()+INTERVAL '24 hours')`;
    const apiKey = process.env.RESEND_API_KEY;
    const from = process.env.STORE_EMAIL_FROM || "Ekhaya Scents <hello@ekhayascents.co.za>";
    const baseUrl = process.env.STORE_PUBLIC_URL;
    if (!apiKey || !baseUrl) {
      console.error("[auth/register] email provider or STORE_PUBLIC_URL is not configured");
      return res.status(503).json({ok:false,error:"email_delivery_not_configured"});
    }
    const verifyUrl = new URL("/account/verify/",baseUrl);
    verifyUrl.searchParams.set("token",token);
    const mail = await fetch("https://api.resend.com/emails",{method:"POST",headers:{"Authorization":`Bearer ${apiKey}`,"Content-Type":"application/json"},body:JSON.stringify({from,to:[email],subject:"Verify your Ekhaya Scents account",html:`<p>Hello ${firstName.replace(/[&<>"]/g,"")},</p><p>Please verify your email address to activate your Ekhaya Scents account.</p><p><a href="${verifyUrl.toString()}">Verify my email address</a></p><p>This link expires in 24 hours.</p>`})});
    if (!mail.ok) {
      console.error("[auth/register] email provider rejected message",mail.status);
      return res.status(502).json({ok:false,error:"verification_email_failed"});
    }
    return res.status(201).json({ok:true,message:"Account created. Check your email to verify your address before signing in."});
  } catch (error) {
    console.error("[auth/register]",error);
    return res.status(503).json({ok:false,error:"registration_unavailable"});
  }
}
