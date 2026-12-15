import type { VercelRequest,VercelResponse } from "@vercel/node";
import { db } from "../../../lib/db.js";
import { getSession,sameOrigin } from "../../../lib/auth.js";
export default async function handler(req:VercelRequest,res:VercelResponse){
 if(req.method!=="GET"&&req.method!=="POST"){res.setHeader("Allow","GET, POST");return res.status(405).json({ok:false,error:"method_not_allowed"});}
 if(req.method==="POST"&&!sameOrigin(req))return res.status(403).json({ok:false,error:"origin_not_allowed"});
 try{
  const session=await getSession(req);if(!session)return res.status(401).json({ok:false,error:"authentication_required"});
  const sql=db();
  const owner=await sql`SELECT 1 FROM store_admin_users WHERE customer_id=${session.customer_id} AND role='owner' AND status='active' LIMIT 1`;
  if(!owner.length)return res.status(403).json({ok:false,error:"owner_access_required"});
  if(req.method==="GET"){
   const applications=await sql`SELECT a.id,a.programme_type,a.status,a.business_name,a.business_registration,a.created_at,c.email,c.first_name,c.last_name,c.phone
    FROM store_reseller_programme_applications a JOIN store_customers c ON c.id=a.customer_id
    ORDER BY CASE a.status WHEN 'pending' THEN 0 ELSE 1 END,a.created_at DESC LIMIT 200`;
   const wholesale_orders=await sql`SELECT o.id,o.request_number,o.status,o.subtotal_cents,o.created_at,w.business_name,c.email,
     (SELECT COUNT(*)::int FROM store_wholesale_order_request_items i WHERE i.request_id=o.id) AS line_count
     FROM store_wholesale_order_requests o JOIN store_wholesale_resellers w ON w.id=o.reseller_id
     JOIN store_customers c ON c.id=w.customer_id ORDER BY o.created_at DESC LIMIT 100`;
   return res.status(200).json({ok:true,applications,wholesale_orders});
  }
  const id=Number(req.body?.application_id),decision=req.body?.decision;
  if(!Number.isSafeInteger(id)||id<=0||!["approved","rejected","suspended"].includes(decision))return res.status(400).json({ok:false,error:"invalid_application_decision"});
  const note=typeof req.body?.owner_note==="string"?req.body.owner_note.trim().slice(0,1000):null;
  const rows=await sql`UPDATE store_reseller_programme_applications SET status=${decision},owner_note=${note},
    reviewed_by=${session.customer_id},reviewed_at=NOW(),updated_at=NOW()
    WHERE id=${id} RETURNING id,customer_id,programme_type,status`;
  if(!rows.length)return res.status(404).json({ok:false,error:"application_not_found"});
  const a=rows[0];
  if(a.programme_type==="stock_buyer"){
   await sql`UPDATE store_wholesale_resellers SET status=${decision},approved_at=CASE WHEN ${decision}='approved' THEN COALESCE(approved_at,NOW()) ELSE approved_at END,updated_at=NOW() WHERE customer_id=${a.customer_id}`;
  }else{
   await sql`UPDATE store_referral_partners SET status=${decision},approved_at=CASE WHEN ${decision}='approved' THEN COALESCE(approved_at,NOW()) ELSE approved_at END,approved_by=${session.customer_id},updated_at=NOW() WHERE customer_id=${a.customer_id}`;
  }
  await sql`INSERT INTO store_audit_log(actor_type,actor_id,action,entity_type,entity_id,metadata)
    VALUES('owner',${String(session.customer_id)},'reseller_application_'||${decision},'reseller_application',${String(id)},jsonb_build_object('programme_type',${a.programme_type},'customer_id',${a.customer_id}))`;
  return res.status(200).json({ok:true,application:a});
 }catch(error){console.error("[owner/reseller-applications]",error);return res.status(503).json({ok:false,error:"reseller_applications_unavailable"});}
}