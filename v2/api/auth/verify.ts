import type { VercelRequest, VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { sha256 } from "../../lib/auth.js";

export default async function handler(req: VercelRequest, res: VercelResponse) {
  if (req.method !== "GET") { res.setHeader("Allow","GET"); return res.status(405).json({ok:false,error:"method_not_allowed"}); }
  const token=typeof req.query.token==="string"?req.query.token:"";
  if(!token || token.length>200) return res.status(400).json({ok:false,error:"invalid_verification_link"});
  try {
    const sql=db();
    const rows=await sql`UPDATE store_email_tokens SET consumed_at=NOW()
      WHERE token_hash=${sha256(token)} AND purpose='verify_email' AND consumed_at IS NULL AND expires_at>NOW()
      RETURNING customer_id`;
    if(!rows.length) return res.status(400).json({ok:false,error:"verification_link_expired_or_used"});
    await sql`UPDATE store_customers SET email_verified_at=COALESCE(email_verified_at,NOW()),updated_at=NOW() WHERE id=${rows[0].customer_id}`;
    return res.status(200).json({ok:true,message:"Your email address is verified. You can now sign in."});
  } catch(error) {
    console.error("[auth/verify]",error);
    return res.status(503).json({ok:false,error:"verification_unavailable"});
  }
}
