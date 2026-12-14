import type { VercelRequest,VercelResponse } from "@vercel/node";
import { db } from "../../../lib/db.js";
import { getSession,sameOrigin } from "../../../lib/auth.js";
export default async function handler(req:VercelRequest,res:VercelResponse){
 if(req.method!=="POST"){res.setHeader("Allow","POST");return res.status(405).json({ok:false,error:"method_not_allowed"});}
 if(!sameOrigin(req))return res.status(403).json({ok:false,error:"origin_not_allowed"});
 const resellerId=Number(req.body?.reseller_id),status=req.body?.status;
 if(!Number.isSafeInteger(resellerId)||resellerId<=0||!["approved","rejected","suspended"].includes(status))return res.status(400).json({ok:false,error:"invalid_reseller_decision"});
 try{
  const session=await getSession(req);if(!session)return res.status(401).json({ok:false,error:"authentication_required"});
  const sql=db();const owner=await sql`SELECT 1 FROM store_admin_users WHERE customer_id=${session.customer_id} AND role='owner' AND status='active' LIMIT 1`;
  if(!owner.length)return res.status(403).json({ok:false,error:"owner_access_required"});
  const rows=await sql`UPDATE store_wholesale_resellers SET status=${status},approved_at=CASE WHEN ${status}='approved' THEN COALESCE(approved_at,NOW()) ELSE approved_at END,updated_at=NOW()
    WHERE id=${resellerId} RETURNING id,status,business_name`;
  return rows.length?res.status(200).json({ok:true,reseller:rows[0]}):res.status(404).json({ok:false,error:"reseller_not_found"});
 }catch(error){console.error("[owner/resellers/decision]",error);return res.status(503).json({ok:false,error:"reseller_decision_unavailable"});}
}
