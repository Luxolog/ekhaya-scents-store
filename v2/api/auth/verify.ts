import type { VercelRequest,VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { sha256,sameOrigin } from "../../lib/auth.js";
export default async function handler(req:VercelRequest,res:VercelResponse){
 if(req.method!=="POST"){res.setHeader("Allow","POST");return res.status(405).json({ok:false,error:"method_not_allowed"});}
 if(!sameOrigin(req))return res.status(403).json({ok:false,error:"origin_not_allowed"});
 const token=typeof req.body?.token==="string"?req.body.token:"";
 if(!token||token.length>200)return res.status(400).json({ok:false,error:"invalid_verification_link"});
 try{
  const sql=db();
  const rows=await sql`WITH consumed AS (
    UPDATE store_email_tokens SET consumed_at=NOW()
    WHERE token_hash=${sha256(token)} AND purpose='verify_email' AND consumed_at IS NULL AND expires_at>NOW()
    RETURNING customer_id
   )
   UPDATE store_customers SET email_verified_at=COALESCE(email_verified_at,NOW()),updated_at=NOW()
   WHERE id=(SELECT customer_id FROM consumed) RETURNING id`;
  if(!rows.length)return res.status(400).json({ok:false,error:"verification_link_expired_or_used"});
  return res.status(200).json({ok:true,message:"Your email address is verified. You can now sign in."});
 }catch(error){console.error("[auth/verify]",error);return res.status(503).json({ok:false,error:"verification_unavailable"});}
}
