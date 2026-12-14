import type { VercelRequest, VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { createSession, normaliseEmail, setSessionCookie, verifyPassword, sameOrigin } from "../../lib/auth.js";

export default async function handler(req: VercelRequest, res: VercelResponse) {
  if (req.method !== "POST") { res.setHeader("Allow","POST"); return res.status(405).json({ok:false,error:"method_not_allowed"}); }
  if (!sameOrigin(req)) return res.status(403).json({ok:false,error:"origin_not_allowed"});
  const email=normaliseEmail(req.body?.email), password=typeof req.body?.password==="string"?req.body.password:"";
  if (!email || !password) return res.status(400).json({ok:false,error:"email_and_password_required"});
  try {
    const sql=db();
    const rows=await sql`SELECT id,password_hash,email_verified_at,status FROM store_customers WHERE email=${email} LIMIT 1`;
    const customer=rows[0];
    if (!customer || customer.status!=="active" || !(await verifyPassword(password,customer.password_hash))) {
      return res.status(401).json({ok:false,error:"invalid_credentials"});
    }
    if (!customer.email_verified_at) return res.status(403).json({ok:false,error:"email_not_verified"});
    await createSession(Number(customer.id),res);
    return res.status(200).json({ok:true,message:"Signed in successfully."});
  } catch (error) {
    console.error("[auth/login]",error);
    return res.status(503).json({ok:false,error:"login_unavailable"});
  }
}
