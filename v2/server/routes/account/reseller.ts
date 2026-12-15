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
   const type=req.body?.programme_type;
   const business=typeof req.body?.business_name==="string"?req.body.business_name.trim():"";
   const registration=typeof req.body?.business_registration==="string"?req.body.business_registration.trim():"";
   if(!["stock_buyer","referral_partner"].includes(type))return res.status(400).json({ok:false,error:"invalid_programme_type"});
   if(type==="stock_buyer"&&(!business||business.length>160||registration.length>100))return res.status(400).json({ok:false,error:"valid_business_details_required"});
   const verified=await sql`SELECT 1 FROM store_customers WHERE id=${session.customer_id} AND email_verified_at IS NOT NULL LIMIT 1`;
   if(!verified.length)return res.status(403).json({ok:false,error:"verified_email_required"});
   const sponsorCode=type==="referral_partner"&&typeof req.body?.sponsor_code==="string"?req.body.sponsor_code.trim().toUpperCase().slice(0,40):"";
   let sponsorId:number|null=null;
   if(sponsorCode){
    const sponsor=await sql`SELECT id FROM store_referral_partners WHERE referral_code=${sponsorCode} AND status='approved' AND customer_id<>${session.customer_id} LIMIT 1`;
    if(!sponsor.length)return res.status(400).json({ok:false,error:"invalid_sponsor_code"});
    sponsorId=Number(sponsor[0].id);
   }
   const rows=await sql`INSERT INTO store_reseller_programme_applications(customer_id,programme_type,business_name,business_registration,status)
     VALUES(${session.customer_id},${type},${business||null},${registration||null},'pending')
     ON CONFLICT(customer_id,programme_type) DO UPDATE SET
       business_name=COALESCE(EXCLUDED.business_name,store_reseller_programme_applications.business_name),
       business_registration=COALESCE(EXCLUDED.business_registration,store_reseller_programme_applications.business_registration),
       status='pending',owner_note=NULL,reviewed_by=NULL,reviewed_at=NULL,updated_at=NOW()
     WHERE store_reseller_programme_applications.status IN ('pending','rejected')
     RETURNING id,programme_type,status,business_name,business_registration,created_at`;
   if(!rows.length)return res.status(409).json({ok:false,error:"application_already_exists_or_not_reapplicable"});
   if(type==="stock_buyer"){
    await sql`INSERT INTO store_wholesale_resellers(customer_id,business_name,business_registration,status)
      VALUES(${session.customer_id},${business},${registration||null},'pending')
      ON CONFLICT(customer_id) DO UPDATE SET business_name=EXCLUDED.business_name,business_registration=EXCLUDED.business_registration,status='pending',approved_at=NULL,updated_at=NOW()
      WHERE store_wholesale_resellers.status IN ('pending','rejected')`;
   }else{
    await sql`INSERT INTO store_referral_partners(customer_id,referral_code,status,recruited_by_partner_id)
      VALUES(${session.customer_id},'EKH'||upper(substr(md5(random()::text||clock_timestamp()::text),1,10)),'pending',${sponsorId})
      ON CONFLICT(customer_id) DO UPDATE SET recruited_by_partner_id=COALESCE(store_referral_partners.recruited_by_partner_id,EXCLUDED.recruited_by_partner_id),status=CASE WHEN store_referral_partners.status='rejected' THEN 'pending' ELSE store_referral_partners.status END,updated_at=NOW()
      WHERE store_referral_partners.status IN ('pending','rejected') OR store_referral_partners.recruited_by_partner_id IS NULL`;
   }
   return res.status(201).json({ok:true,application:rows[0]});
  }
  const rows=await sql`SELECT id,programme_type,status,business_name,business_registration,owner_note,reviewed_at,created_at
    FROM store_reseller_programme_applications WHERE customer_id=${session.customer_id}
    ORDER BY created_at DESC`;
  let wholesale_prices:any[]=[];
  const wholesale=await sql`SELECT id,status,business_name,business_registration,approved_at FROM store_wholesale_resellers WHERE customer_id=${session.customer_id} LIMIT 1`;
  if(wholesale.length&&wholesale[0].status==="approved"){
   wholesale_prices=await sql`SELECT v.id AS variant_id,v.sku,p.name AS product_name,v.size_label,w.price_cents
    FROM store_wholesale_prices w JOIN store_product_variants v ON v.id=w.variant_id
    JOIN store_products p ON p.id=v.product_id WHERE w.reseller_id=${wholesale[0].id}
    ORDER BY p.sort_order,v.sort_order`;
  }
  const partner=await sql`SELECT id,status,referral_code,approved_at FROM store_referral_partners WHERE customer_id=${session.customer_id} LIMIT 1`;
  let referral_stats:any=null,referral_payouts:any[]=[];
  if(partner.length){
   const stats=await sql`SELECT
    (SELECT COUNT(*)::int FROM store_referral_attributions WHERE partner_id=${partner[0].id}) AS referred_customers,
    (SELECT COALESCE(SUM(amount_cents),0)::bigint FROM store_commission_ledger WHERE partner_id=${partner[0].id} AND status='pending' AND entry_type<>'reversal') AS pending_cents,
    (SELECT COALESCE(SUM(amount_cents),0)::bigint FROM store_commission_ledger WHERE partner_id=${partner[0].id} AND status IN ('approved','payable') AND entry_type<>'reversal') AS approved_cents,
    (SELECT COALESCE(SUM(amount_cents),0)::bigint FROM store_commission_ledger WHERE partner_id=${partner[0].id} AND status='paid' AND entry_type<>'reversal') AS paid_cents`;
   referral_stats=stats[0];
   referral_payouts=await sql`SELECT b.batch_number,b.payout_month,b.status,i.amount_cents,b.payout_reference,b.paid_at
    FROM store_referral_payout_items i JOIN store_referral_payout_batches b ON b.id=i.batch_id
    WHERE i.partner_id=${partner[0].id} ORDER BY b.payout_month DESC LIMIT 24`;
  }
  return res.status(200).json({ok:true,applications:rows,wholesale:wholesale[0]||null,wholesale_prices,referral_partner:partner[0]||null,referral_stats,referral_payouts});
 }catch(error){console.error("[account/reseller]",error);return res.status(503).json({ok:false,error:"reseller_account_unavailable"});}
}