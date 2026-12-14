import type { VercelRequest, VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { getSession } from "../../lib/auth.js";
export default async function handler(req:VercelRequest,res:VercelResponse){
 if(req.method!=="GET"){res.setHeader("Allow","GET");return res.status(405).json({ok:false,error:"method_not_allowed"});}
 try{
  const session=await getSession(req);if(!session)return res.status(401).json({ok:false,error:"authentication_required"});
  const sql=db();
  const rows=await sql`SELECT COALESCE(SUM(amount_cents),0)::bigint AS balance_cents,
    COUNT(*)::int AS ledger_entries FROM store_reward_ledger WHERE customer_id=${session.customer_id}`;
  const history=await sql`SELECT entry_type,amount_cents,eligible_merchandise_cents,note,created_at
    FROM store_reward_ledger WHERE customer_id=${session.customer_id} ORDER BY created_at DESC LIMIT 50`;
  return res.status(200).json({ok:true,balance_cents:rows[0].balance_cents,ledger_entries:rows[0].ledger_entries,history});
 }catch(error){console.error("[account/rewards]",error);return res.status(503).json({ok:false,error:"rewards_unavailable"});}
}
