import type { VercelRequest,VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { getSession,sameOrigin } from "../../lib/auth.js";

export default async function handler(req:VercelRequest,res:VercelResponse){
 if(!["GET","POST"].includes(req.method||"")){res.setHeader("Allow","GET, POST");return res.status(405).json({ok:false,error:"method_not_allowed"});}
 if(req.method==="POST"&&!sameOrigin(req))return res.status(403).json({ok:false,error:"origin_not_allowed"});
 try{
  const session=await getSession(req);if(!session)return res.status(401).json({ok:false,error:"authentication_required"});
  const sql=db();
  const buyer=await sql`SELECT id FROM store_wholesale_resellers WHERE customer_id=${session.customer_id} AND status='approved' LIMIT 1`;
  if(!buyer.length)return res.status(403).json({ok:false,error:"approved_stock_buyer_required"});
  if(req.method==="GET"){
   const orders=await sql`SELECT id,request_number,status,subtotal_cents,customer_note,owner_note,created_at,updated_at
    FROM store_wholesale_order_requests WHERE reseller_id=${buyer[0].id} ORDER BY created_at DESC LIMIT 50`;
   const items=await sql`SELECT i.id,i.request_id,i.quantity,i.quoted_unit_price_cents,i.unit_price_cents,i.line_total_cents,i.sku_snapshot,i.product_name_snapshot,i.variant_label_snapshot
    FROM store_wholesale_order_request_items i JOIN store_wholesale_order_requests o ON o.id=i.request_id
    WHERE o.reseller_id=${buyer[0].id} ORDER BY i.request_id DESC,i.id`;
   return res.status(200).json({ok:true,orders,items});
  }
  if(req.body?.action==="accept_quote"){
   const requestId=Number(req.body?.request_id);
   if(!Number.isSafeInteger(requestId)||requestId<=0)return res.status(400).json({ok:false,error:"valid_request_id_required"});
   const accepted=await sql`UPDATE store_wholesale_order_requests SET status='accepted',updated_at=NOW()
    WHERE id=${requestId} AND reseller_id=${buyer[0].id} AND status='quoted' RETURNING id,request_number,status,subtotal_cents`;
   if(!accepted.length)return res.status(409).json({ok:false,error:"quote_not_available_for_acceptance"});
   return res.status(200).json({ok:true,order:accepted[0],message:"Quote accepted. Ekhaya will confirm the order before payment."});
  }
  const raw=req.body?.items;
  if(!Array.isArray(raw)||raw.length<1||raw.length>50)return res.status(400).json({ok:false,error:"one_to_fifty_items_required"});
  const items:any[]=[];const seen=new Set<number>();
  for(const item of raw){
   const variantId=Number(item?.variant_id),quantity=Number(item?.quantity);
   if(!Number.isSafeInteger(variantId)||variantId<=0||!Number.isSafeInteger(quantity)||quantity<1||quantity>500||seen.has(variantId))
    return res.status(400).json({ok:false,error:"invalid_or_duplicate_item"});
   seen.add(variantId);items.push({variant_id:variantId,quantity});
  }
  const note=typeof req.body?.customer_note==="string"?req.body.customer_note.trim().slice(0,1000):null;
  const payload=JSON.stringify(items);
  const rows=await sql`WITH requested AS (
    SELECT variant_id,quantity FROM jsonb_to_recordset(${payload}::jsonb) AS x(variant_id BIGINT,quantity INTEGER)
   ), priced AS (
    SELECT r.variant_id,r.quantity,w.price_cents,v.sku,v.size_label,p.name
    FROM requested r
    JOIN store_wholesale_prices w ON w.variant_id=r.variant_id AND w.reseller_id=${buyer[0].id}
    JOIN store_product_variants v ON v.id=r.variant_id AND v.is_active=TRUE
    JOIN store_products p ON p.id=v.product_id AND p.is_active=TRUE
   ), guard AS (
    SELECT COUNT(*)::int AS requested_count,(SELECT COUNT(*)::int FROM priced) AS priced_count,
      COALESCE(SUM(price_cents*quantity),0)::bigint AS subtotal FROM priced
   ), inserted AS (
    INSERT INTO store_wholesale_order_requests(reseller_id,status,customer_note,request_number,subtotal_cents)
    SELECT ${buyer[0].id},'submitted',${note},'WR-'||upper(substr(md5(random()::text||clock_timestamp()::text),1,12)),g.subtotal
    FROM guard g WHERE g.requested_count=g.priced_count
    RETURNING id,request_number,status,subtotal_cents,created_at
   ), lines AS (
    INSERT INTO store_wholesale_order_request_items(request_id,variant_id,quantity,quoted_unit_price_cents,sku_snapshot,product_name_snapshot,variant_label_snapshot,unit_price_cents,line_total_cents)
    SELECT i.id,p.variant_id,p.quantity,p.price_cents,p.sku,p.name,p.size_label,p.price_cents,p.price_cents*p.quantity
    FROM inserted i CROSS JOIN priced p RETURNING request_id
   )
   SELECT i.id,i.request_number,i.status,i.subtotal_cents,i.created_at,(SELECT COUNT(*)::int FROM lines) AS line_count
   FROM inserted i`;
  if(!rows.length)return res.status(409).json({ok:false,error:"one_or_more_items_not_priced_for_this_buyer"});
  return res.status(201).json({ok:true,order:rows[0]});
 }catch(error){console.error("[account/wholesale-orders]",error);return res.status(503).json({ok:false,error:"wholesale_order_unavailable"});}
}
