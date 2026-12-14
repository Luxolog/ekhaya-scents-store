import type { VercelRequest, VercelResponse } from "@vercel/node";
import { randomBytes } from "node:crypto";
import { db } from "../../lib/db.js";
import { getSession, sameOrigin } from "../../lib/auth.js";
export default async function handler(req:VercelRequest,res:VercelResponse){
 if(req.method!=="GET"&&req.method!=="POST"){res.setHeader("Allow","GET, POST");return res.status(405).json({ok:false,error:"method_not_allowed"});}
 if(req.method==="POST"&&!sameOrigin(req))return res.status(403).json({ok:false,error:"origin_not_allowed"});
 try{
  const session=await getSession(req);if(!session)return res.status(401).json({ok:false,error:"authentication_required"});
  const sql=db();
  if(req.method==="POST"){
   const existing=await sql`SELECT id,status,referral_code FROM store_referral_partners WHERE customer_id=${session.customer_id} LIMIT 1`;
   if(existing.length)return res.status(200).json({ok:true,partner:existing[0]});
   const code="EKH"+randomBytes(5).toString("hex").toUpperCase();
   const rows=await sql`INSERT INTO store_referral_partners(customer_id,referral_code,status)
     SELECT ${session.customer_id},${code},'pending' WHERE EXISTS(
       SELECT 1 FROM store_customers WHERE id=${session.customer_id} AND email_verified_at IS NOT NULL
     ) RETURNING id,status,referral_code`;
   if(!rows.length)return res.status(403).json({ok:false,error:"verified_email_required"});
   return res.status(201).json({ok:true,partner:rows[0]});
  }
  const rows=await sql`SELECT id,status,referral_code,approved_at,created_at FROM store_referral_partners WHERE customer_id=${session.customer_id} LIMIT 1`;
  if(!rows.length)return res.status(404).json({ok:false,error:"partner_application_not_found"});
  const stats=await sql`SELECT COUNT(*)::int AS referred_customers,
    COALESCE(SUM(CASE WHEN entry_type='commission' AND status IN ('pending','approved','paid') THEN amount_cents ELSE 0 END),0)::bigint AS commission_cents
    FROM store_commission_ledger WHERE partner_id=${rows[0].id}`;
  return res.status(200).json({ok:true,partner:rows[0],stats:stats[0]});
 }catch(error){console.error("[account/referrals]",error);return res.status(503).json({ok:false,error:"referral_account_unavailable"});}
}
