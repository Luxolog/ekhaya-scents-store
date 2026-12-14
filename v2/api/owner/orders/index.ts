import type { VercelRequest,VercelResponse } from "@vercel/node";
import { db } from "../../../lib/db.js";
import { getSession } from "../../../lib/auth.js";
export default async function handler(req:VercelRequest,res:VercelResponse){
 if(req.method!=="GET"){res.setHeader("Allow","GET");return res.status(405).json({ok:false,error:"method_not_allowed"});}
 try{
  const session=await getSession(req);if(!session)return res.status(401).json({ok:false,error:"authentication_required"});
  const sql=db();const role=await sql`SELECT role FROM store_admin_users WHERE customer_id=${session.customer_id} AND status='active' LIMIT 1`;
  if(!role.length||!["owner","admin"].includes(role[0].role))return res.status(403).json({ok:false,error:"owner_access_required"});
  const rows=await sql`SELECT o.id,o.order_number,o.customer_name,o.customer_email,o.status,o.total_cents,o.shipping_snapshot,o.created_at,o.paid_at,o.fulfilled_at,
    COALESCE(json_agg(json_build_object('name',i.product_name,'variant',i.variant_label,'quantity',i.quantity,'line_total_cents',i.line_total_cents)) FILTER(WHERE i.id IS NOT NULL),'[]'::json) AS items
    FROM store_orders o LEFT JOIN store_order_items i ON i.order_id=o.id
    GROUP BY o.id ORDER BY o.created_at DESC LIMIT 100`;
  return res.status(200).json({ok:true,orders:rows});
 }catch(error){console.error("[owner/orders]",error);return res.status(503).json({ok:false,error:"orders_unavailable"});}
}
