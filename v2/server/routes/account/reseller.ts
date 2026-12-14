import type { VercelRequest,VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { getSession,sameOrigin } from "../../lib/auth.js";
export default async function handler(req:VercelRequest,res:VercelResponse){
 if(req.method!=="GET"&&req.method!=="POST"){res.setHeader("Allow","GET, POST");return res.status(405).json({ok:false,error:"method_not_allowed"});}
 if(req.method==="POST"&&!sameOrigin(req))return res.status(403).json({ok:false,error:"origin_not_allowed"});
 try{
  const session=await getSession(req);if(!session)return res.status(401).json({ok:false,error:"authentication_required"});
  const sql=db();
  if(req.method==="POST"){
   const business=typeof req.body?.business_name==="string"?req.body.business_name.trim():"";
   const registration=typeof req.body?.business_registration==="string"?req.body.business_registration.trim():"";
   if(!business||business.length>160||registration.length>100)return res.status(400).json({ok:false,error:"valid_business_details_required"});
   const rows=await sql`INSERT INTO store_wholesale_resellers(customer_id,business_name,business_registration,status)
    SELECT ${session.customer_id},${business},${registration||null},'pending'
    WHERE EXISTS(SELECT 1 FROM store_customers WHERE id=${session.customer_id} AND email_verified_at IS NOT NULL)
    ON CONFLICT(customer_id) DO UPDATE SET business_name=EXCLUDED.business_name,business_registration=EXCLUDED.business_registration,updated_at=NOW()
    WHERE store_wholesale_resellers.status IN ('rejected','pending')
    RETURNING id,status,business_name,business_registration,created_at`;
   if(!rows.length)return res.status(409).json({ok:false,error:"application_not_allowed_or_already_approved"});
   return res.status(201).json({ok:true,reseller:rows[0]});
  }
  const rows=await sql`SELECT id,status,business_name,business_registration,approved_at,created_at
    FROM store_wholesale_resellers WHERE customer_id=${session.customer_id} LIMIT 1`;
  if(!rows.length)return res.status(404).json({ok:false,error:"reseller_application_not_found"});
  const prices=await sql`SELECT v.sku,p.name AS product_name,v.size_label,w.price_cents
    FROM store_wholesale_prices w JOIN store_product_variants v ON v.id=w.variant_id
    JOIN store_products p ON p.id=v.product_id WHERE w.reseller_id=${rows[0].id} ORDER BY p.sort_order,v.sort_order`;
  return res.status(200).json({ok:true,reseller:rows[0],wholesale_prices:prices});
 }catch(error){console.error("[account/reseller]",error);return res.status(503).json({ok:false,error:"reseller_account_unavailable"});}
}
