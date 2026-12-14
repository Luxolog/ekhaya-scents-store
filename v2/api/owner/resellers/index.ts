import type { VercelRequest,VercelResponse } from "@vercel/node";
import { db } from "../../../lib/db.js";
import { getSession } from "../../../lib/auth.js";
export default async function handler(req:VercelRequest,res:VercelResponse){
 if(req.method!=="GET"){res.setHeader("Allow","GET");return res.status(405).json({ok:false,error:"method_not_allowed"});}
 try{
  const session=await getSession(req);if(!session)return res.status(401).json({ok:false,error:"authentication_required"});
  const sql=db();const role=await sql`SELECT role FROM store_admin_users WHERE customer_id=${session.customer_id} AND status='active' LIMIT 1`;
  if(!role.length||role[0].role!=="owner")return res.status(403).json({ok:false,error:"owner_access_required"});
  const rows=await sql`SELECT r.id,r.status,r.business_name,r.business_registration,r.created_at,c.email,c.first_name,c.last_name,c.phone
    FROM store_wholesale_resellers r JOIN store_customers c ON c.id=r.customer_id ORDER BY CASE r.status WHEN 'pending' THEN 0 ELSE 1 END,r.created_at DESC LIMIT 100`;
  return res.status(200).json({ok:true,resellers:rows});
 }catch(error){console.error("[owner/resellers]",error);return res.status(503).json({ok:false,error:"resellers_unavailable"});}
}
