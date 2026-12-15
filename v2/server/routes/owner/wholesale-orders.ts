import type { VercelRequest,VercelResponse } from "@vercel/node";
import { db } from "../../../lib/db.js";
import { getSession,sameOrigin } from "../../../lib/auth.js";
export default async function handler(req:VercelRequest,res:VercelResponse){
 if(!["GET","POST"].includes(req.method||"")){res.setHeader("Allow","GET, POST");return res.status(405).json({ok:false,error:"method_not_allowed"});}
 if(req.method==="POST"&&!sameOrigin(req))return res.status(403).json({ok:false,error:"origin_not_allowed"});
 try{
  const session=await getSession(req);if(!session)return res.status(401).json({ok:false,error:"authentication_required"});
  const sql=db();const owner=await sql`SELECT 1 FROM store_admin_users WHERE customer_id=${session.customer_id} AND role='owner' AND status='active' LIMIT 1`;
  if(!owner.length)return res.status(403).json({ok:false,error:"owner_access_required"});
  if(req.method==="GET"){
   const orders=await sql`SELECT o.id,o.request_number,o.status,o.subtotal_cents,o.customer_note,o.owner_note,o.created_at,w.business_name,c.email,c.first_name,c.last_name
    FROM store_wholesale_order_requests o JOIN store_wholesale_resellers w ON w.id=o.reseller_id JOIN store_customers c ON c.id=w.customer_id
    ORDER BY o.created_at DESC LIMIT 100`;
   const items=await sql`SELECT i.id,i.request_id,i.variant_id,i.quantity,i.quoted_unit_price_cents,i.unit_price_cents,i.line_total_cents,i.sku_snapshot,i.product_name_snapshot,i.variant_label_snapshot
    FROM store_wholesale_order_request_items i JOIN store_wholesale_order_requests o ON o.id=i.request_id
    ORDER BY i.request_id DESC,i.id`;
   return res.status(200).json({ok:true,orders,items});
  }
  const id=Number(req.body?.request_id),action=req.body?.action;
  if(!Number.isSafeInteger(id)||id<=0)return res.status(400).json({ok:false,error:"valid_request_id_required"});
  const note=typeof req.body?.owner_note==="string"?req.body.owner_note.trim().slice(0,1000):null;
  if(action==="quote"){
   const raw=req.body?.items;if(!Array.isArray(raw)||raw.length<1||raw.length>50)return res.status(400).json({ok:false,error:"quote_items_required"});
   const quoted=raw.map((x:any)=>({id:Number(x.item_id),price:Number(x.unit_price_cents)}));
   if(quoted.some(x=>!Number.isSafeInteger(x.id)||x.id<=0||!Number.isSafeInteger(x.price)||x.price<0||x.price>100000000))return res.status(400).json({ok:false,error:"invalid_quote_price"});
   const payload=JSON.stringify(quoted);
   const rows=await sql`WITH q AS (SELECT item_id,unit_price_cents FROM jsonb_to_recordset(${payload}::jsonb) AS x(item_id BIGINT,unit_price_cents BIGINT)),
    changed AS (UPDATE store_wholesale_order_request_items i SET quoted_unit_price_cents=q.unit_price_cents,unit_price_cents=q.unit_price_cents,line_total_cents=q.unit_price_cents*i.quantity
      FROM q WHERE i.id=q.item_id AND i.request_id=${id} RETURNING i.id),
    totals AS (SELECT SUM(q.unit_price_cents*i.quantity)::bigint AS subtotal FROM store_wholesale_order_request_items i JOIN q ON q.item_id=i.id WHERE i.request_id=${id}),
    updated AS (UPDATE store_wholesale_order_requests o SET status='quoted',subtotal_cents=t.subtotal,owner_note=${note},reviewed_by=${session.customer_id},reviewed_at=NOW(),updated_at=NOW()
      FROM totals t WHERE o.id=${id} AND o.status IN ('submitted','under_review','quoted') AND (SELECT COUNT(*) FROM changed)=(SELECT COUNT(*) FROM q) RETURNING o.id,o.request_number,o.status,o.subtotal_cents)
    SELECT * FROM updated`;
   if(!rows.length)return res.status(409).json({ok:false,error:"request_not_quotable_or_items_mismatch"});
   return res.status(200).json({ok:true,order:rows[0],message:"Quote sent to stock buyer for acceptance."});
  }
  if(action==="reject"){
   const rows=await sql`UPDATE store_wholesale_order_requests SET status='rejected',owner_note=${note},reviewed_by=${session.customer_id},reviewed_at=NOW(),updated_at=NOW()
    WHERE id=${id} AND status IN ('submitted','under_review','quoted','accepted') RETURNING id,request_number,status`;
   if(!rows.length)return res.status(409).json({ok:false,error:"request_not_rejectable"});
   return res.status(200).json({ok:true,order:rows[0]});
  }
  if(action==="approve"){
   const rows=await sql`UPDATE store_wholesale_order_requests SET status='approved',owner_note=${note},reviewed_by=${session.customer_id},reviewed_at=NOW(),updated_at=NOW()
    WHERE id=${id} AND status='accepted' RETURNING id,request_number,status`;
   if(!rows.length)return res.status(409).json({ok:false,error:"buyer_must_accept_quote_first"});
   return res.status(200).json({ok:true,order:rows[0]});
  }
  if(action==="fulfil"){
   const rows=await sql`UPDATE store_wholesale_order_requests SET status='fulfilled',owner_note=${note},updated_at=NOW()
    WHERE id=${id} AND status='approved' RETURNING id,request_number,status`;
   if(!rows.length)return res.status(409).json({ok:false,error:"request_must_be_approved_before_fulfilment"});
   return res.status(200).json({ok:true,order:rows[0]});
  }
  return res.status(400).json({ok:false,error:"unknown_action"});
 }catch(error){console.error("[owner/wholesale-orders]",error);return res.status(503).json({ok:false,error:"wholesale_order_review_unavailable"});}
}
