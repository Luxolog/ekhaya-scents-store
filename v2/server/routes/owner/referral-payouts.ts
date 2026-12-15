import type { VercelRequest,VercelResponse } from "@vercel/node";
import { db } from "../../../lib/db.js";
import { getSession,sameOrigin } from "../../../lib/auth.js";

export default async function handler(req:VercelRequest,res:VercelResponse){
 if(!["GET","POST"].includes(req.method||"")){res.setHeader("Allow","GET, POST");return res.status(405).json({ok:false,error:"method_not_allowed"});}
 if(req.method==="POST"&&!sameOrigin(req))return res.status(403).json({ok:false,error:"origin_not_allowed"});
 try{
  const session=await getSession(req);if(!session)return res.status(401).json({ok:false,error:"authentication_required"});
  const sql=db();
  const owner=await sql`SELECT 1 FROM store_admin_users WHERE customer_id=${session.customer_id} AND role='owner' AND status='active' LIMIT 1`;
  if(!owner.length)return res.status(403).json({ok:false,error:"owner_access_required"});
  if(req.method==="GET"){
   const ledger=await sql`SELECT l.id,l.partner_id,p.referral_code,c.email,l.order_id,l.entry_type,l.eligible_merchandise_cents,l.amount_cents,l.status,l.description,l.created_at
    FROM store_commission_ledger l JOIN store_referral_partners p ON p.id=l.partner_id JOIN store_customers c ON c.id=p.customer_id
    ORDER BY l.created_at DESC LIMIT 500`;
   const batches=await sql`SELECT b.id,b.batch_number,b.payout_month,b.status,b.total_cents,b.payout_reference,b.created_at,
    COUNT(i.id)::int AS partner_count FROM store_referral_payout_batches b LEFT JOIN store_referral_payout_items i ON i.batch_id=b.id
    GROUP BY b.id ORDER BY b.payout_month DESC,b.id DESC LIMIT 100`;
   return res.status(200).json({ok:true,ledger,batches});
  }
  const action=req.body?.action;
  if(action==="approve_entry"){
   const id=Number(req.body?.ledger_entry_id);
   if(!Number.isSafeInteger(id)||id<=0)return res.status(400).json({ok:false,error:"valid_ledger_entry_id_required"});
   const rows=await sql`UPDATE store_commission_ledger SET status='approved',reviewed_by=${session.customer_id},reviewed_at=NOW()
    WHERE id=${id} AND status='pending' AND entry_type IN ('commission','first_purchase_bonus','recruitment_reward')
    RETURNING id,partner_id,amount_cents,status`;
   if(!rows.length)return res.status(409).json({ok:false,error:"entry_not_pending_or_not_eligible"});
   await sql`INSERT INTO store_audit_log(actor_type,actor_id,action,entity_type,entity_id,metadata)
    VALUES('owner',${String(session.customer_id)},'referral_commission_approved','commission_ledger',${String(id)},jsonb_build_object('amount_cents',${Number(rows[0].amount_cents)}))`;
   return res.status(200).json({ok:true,entry:rows[0]});
  }
  if(action==="create_batch"){
   const month=typeof req.body?.payout_month==="string"?req.body.payout_month:"";
   if(!/^\d{4}-\d{2}-01$/.test(month))return res.status(400).json({ok:false,error:"payout_month_must_be_first_day_of_month"});
   const batch=await sql`INSERT INTO store_referral_payout_batches(batch_number,payout_month,status,created_by)
    VALUES('RP-'||replace(${month},'-','')||'-'||upper(substr(md5(random()::text),1,6)),${month}::date,'draft',${session.customer_id})
    ON CONFLICT(payout_month,batch_number) DO NOTHING RETURNING id,batch_number,payout_month,status`;
   if(!batch.length)return res.status(409).json({ok:false,error:"payout_batch_not_created"});
   const items=await sql`WITH balances AS (
     SELECT partner_id,SUM(amount_cents)::bigint AS amount_cents,array_agg(id ORDER BY id) AS ledger_ids
     FROM store_commission_ledger WHERE status='approved' AND entry_type IN ('commission','first_purchase_bonus','recruitment_reward')
     GROUP BY partner_id HAVING SUM(amount_cents)>=10000
    ), inserted AS (
     INSERT INTO store_referral_payout_items(batch_id,partner_id,amount_cents,ledger_entry_ids)
     SELECT ${batch[0].id},partner_id,amount_cents,ledger_ids FROM balances
     ON CONFLICT(batch_id,partner_id) DO NOTHING RETURNING partner_id,amount_cents,ledger_entry_ids
    ), marked AS (
     UPDATE store_commission_ledger l SET status='payable'
     FROM inserted i WHERE l.id=ANY(i.ledger_entry_ids) AND l.status='approved'
     RETURNING l.id
    )
    SELECT COUNT(*)::int AS partner_count,COALESCE(SUM(amount_cents),0)::bigint AS total_cents FROM inserted`;
   if(!Number(items[0].partner_count)){
    await sql`DELETE FROM store_referral_payout_batches WHERE id=${batch[0].id}`;
    return res.status(409).json({ok:false,error:"no_approved_partner_balance_meets_R100_minimum"});
   }
   await sql`UPDATE store_referral_payout_batches SET total_cents=${Number(items[0].total_cents)} WHERE id=${batch[0].id}`;
   await sql`INSERT INTO store_audit_log(actor_type,actor_id,action,entity_type,entity_id,metadata)
    VALUES('owner',${String(session.customer_id)},'referral_payout_batch_created','referral_payout_batch',${String(batch[0].id)},jsonb_build_object('payout_month',${month},'partner_count',${Number(items[0].partner_count)},'total_cents',${Number(items[0].total_cents)}))`;
   return res.status(201).json({ok:true,batch:batch[0],partner_count:Number(items[0].partner_count),total_cents:Number(items[0].total_cents),message:"Batch created for manual review. No EFT payment has been sent."});
  }
  if(action==="approve_batch"){
   const id=Number(req.body?.batch_id);
   if(!Number.isSafeInteger(id)||id<=0)return res.status(400).json({ok:false,error:"valid_batch_id_required"});
   const rows=await sql`UPDATE store_referral_payout_batches SET status='approved',approved_by=${session.customer_id}
    WHERE id=${id} AND status='draft' AND total_cents>0 RETURNING id,batch_number,total_cents`;
   if(!rows.length)return res.status(409).json({ok:false,error:"batch_not_approvable"});
   await sql`INSERT INTO store_audit_log(actor_type,actor_id,action,entity_type,entity_id,metadata)
    VALUES('owner',${String(session.customer_id)},'referral_payout_batch_approved','referral_payout_batch',${String(id)},jsonb_build_object('total_cents',${Number(rows[0].total_cents)}))`;
   return res.status(200).json({ok:true,batch:rows[0],message:"Payout batch approved for manual EFT processing."});
  }
  if(action==="mark_paid"){
   const id=Number(req.body?.batch_id),reference=typeof req.body?.payout_reference==="string"?req.body.payout_reference.trim().slice(0,120):"";
   if(!Number.isSafeInteger(id)||id<=0||!reference)return res.status(400).json({ok:false,error:"batch_id_and_eft_reference_required"});
   const batch=await sql`UPDATE store_referral_payout_batches SET status='paid',payout_reference=${reference},paid_by=${session.customer_id},paid_at=NOW()
    WHERE id=${id} AND status='approved' RETURNING id,batch_number,total_cents`;
   if(!batch.length)return res.status(409).json({ok:false,error:"batch_not_markable_as_paid"});
   await sql`UPDATE store_referral_payout_items SET payout_reference=${reference} WHERE batch_id=${id}`;
   await sql`UPDATE store_commission_ledger SET status='paid',paid_at=NOW(),payout_reference=${reference}
    WHERE id IN (SELECT unnest(ledger_entry_ids) FROM store_referral_payout_items WHERE batch_id=${id}) AND status='payable'`;
   await sql`INSERT INTO store_audit_log(actor_type,actor_id,action,entity_type,entity_id,metadata)
    VALUES('owner',${String(session.customer_id)},'referral_payout_batch_marked_paid','referral_payout_batch',${String(id)},jsonb_build_object('reference',${reference},'total_cents',${Number(batch[0].total_cents)}))`;
   return res.status(200).json({ok:true,batch:batch[0],message:"Batch recorded as paid. The EFT must be completed separately by the owner."});
  }
  return res.status(400).json({ok:false,error:"unknown_action"});
 }catch(error){console.error("[owner/referral-payouts]",error);return res.status(503).json({ok:false,error:"referral_payouts_unavailable"});}
}
