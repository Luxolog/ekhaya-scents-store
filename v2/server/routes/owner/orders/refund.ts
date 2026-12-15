import type { VercelRequest,VercelResponse } from "@vercel/node";
import { db } from "../../../lib/db.js";
import { getSession,sameOrigin } from "../../../lib/auth.js";

export default async function handler(req:VercelRequest,res:VercelResponse){
 if(req.method!=="POST"){res.setHeader("Allow","POST");return res.status(405).json({ok:false,error:"method_not_allowed"});}
 if(!sameOrigin(req))return res.status(403).json({ok:false,error:"origin_not_allowed"});
 const orderId=Number(req.body?.order_id);
 if(!Number.isSafeInteger(orderId)||orderId<=0)return res.status(400).json({ok:false,error:"valid_order_id_required"});
 try{
  const session=await getSession(req);if(!session)return res.status(401).json({ok:false,error:"authentication_required"});
  const sql=db();const owner=await sql`SELECT 1 FROM store_admin_users WHERE customer_id=${session.customer_id} AND role='owner' AND status='active' LIMIT 1`;
  if(!owner.length)return res.status(403).json({ok:false,error:"owner_access_required"});
  const orders=await sql`UPDATE store_orders SET status='refunded',updated_at=NOW()
   WHERE id=${orderId} AND status IN ('paid','processing','fulfilled') AND paid_at IS NOT NULL
   RETURNING id,customer_id`;
  if(!orders.length)return res.status(409).json({ok:false,error:"order_not_eligible_for_refund_or_already_refunded"});
  const commissions=await sql`WITH originals AS (
    UPDATE store_commission_ledger SET status='reversed'
    WHERE order_id=${orderId} AND status IN ('pending','approved','payable','paid')
      AND entry_type IN ('commission','first_purchase_bonus','recruitment_reward')
    RETURNING id,partner_id,entry_type,eligible_merchandise_cents,amount_cents
   ), reversals AS (
    INSERT INTO store_commission_ledger(partner_id,order_id,entry_type,eligible_merchandise_cents,amount_cents,status,idempotency_key,description,source_ledger_id,reviewed_by,reviewed_at)
    SELECT partner_id,${orderId},'reversal',eligible_merchandise_cents,-amount_cents,'reversed',
      'refund-reversal-ledger-'||id,'Reversal of refunded order reward',id,${session.customer_id},NOW()
    FROM originals ON CONFLICT(idempotency_key) DO NOTHING RETURNING id
   ) SELECT COUNT(*)::int AS reversal_count FROM reversals`;
  const rewards=await sql`INSERT INTO store_reward_ledger(customer_id,order_id,entry_type,amount_cents,eligible_merchandise_cents,idempotency_key,note)
   SELECT customer_id,${orderId},'reverse',-amount_cents,eligible_merchandise_cents,'refund-reward-order-'||order_id,'Loyalty reward reversed after order refund'
   FROM store_reward_ledger WHERE order_id=${orderId} AND entry_type='earn' AND amount_cents>0
   ON CONFLICT(idempotency_key) DO NOTHING RETURNING id`;
  await sql`INSERT INTO store_audit_log(actor_type,actor_id,action,entity_type,entity_id,metadata)
   VALUES('owner',${String(session.customer_id)},'order_marked_refunded','order',${String(orderId)},jsonb_build_object('commission_reversals',${Number(commissions[0].reversal_count)},'loyalty_reversals',${rewards.length}))`;
  return res.status(200).json({ok:true,order_id:orderId,commission_reversals:Number(commissions[0].reversal_count),loyalty_reversals:rewards.length,
   message:"Order and ledger rewards marked reversed. This records the refund; it does not send money back to the customer through PayFast."});
 }catch(error){console.error("[owner/orders/refund]",error);return res.status(503).json({ok:false,error:"order_refund_reversal_unavailable"});}
}
