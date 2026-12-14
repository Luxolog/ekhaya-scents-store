import type { VercelRequest,VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { getSession } from "../../lib/auth.js";
export default async function handler(req:VercelRequest,res:VercelResponse){
 if(req.method!=="GET"){res.setHeader("Allow","GET");return res.status(405).json({ok:false,error:"method_not_allowed"});}
 try{
  const session=await getSession(req);if(!session)return res.status(401).json({ok:false,error:"authentication_required"});
  const sql=db();const rows=await sql`SELECT o.id,o.order_number,o.status,o.subtotal_cents,o.discount_cents,o.shipping_cents,o.total_cents,o.created_at,o.paid_at,o.fulfilled_at,
   COALESCE(json_agg(json_build_object('product_name',i.product_name,'variant_label',i.variant_label,'quantity',i.quantity,'line_total_cents',i.line_total_cents)) FILTER(WHERE i.id IS NOT NULL),'[]'::json) AS items
   FROM store_orders o LEFT JOIN store_order_items i ON i.order_id=o.id WHERE o.customer_id=${session.customer_id}
   GROUP BY o.id ORDER BY o.created_at DESC LIMIT 50`;
  return res.status(200).json({ok:true,orders:rows});
 }catch(error){console.error("[account/orders]",error);return res.status(503).json({ok:false,error:"orders_unavailable"});}
}
