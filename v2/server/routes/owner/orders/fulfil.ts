import type { VercelRequest, VercelResponse } from "@vercel/node";
import { db } from "../../../lib/db.js";
import { getSession, sameOrigin } from "../../../lib/auth.js";

export default async function handler(req: VercelRequest, res: VercelResponse) {
  if(req.method!=="POST"){res.setHeader("Allow","POST");return res.status(405).json({ok:false,error:"method_not_allowed"});}
  if(!sameOrigin(req))return res.status(403).json({ok:false,error:"origin_not_allowed"});
  const orderId=Number(req.body?.order_id);
  if(!Number.isSafeInteger(orderId)||orderId<=0)return res.status(400).json({ok:false,error:"valid_order_id_required"});
  try{
    const sql=db();
    const session=await getSession(req);
    if(!session)return res.status(401).json({ok:false,error:"authentication_required"});
    const role=await sql`SELECT role FROM store_admin_users WHERE customer_id=${session.customer_id} AND status='active' LIMIT 1`;
    if(!role.length||role[0].role!=="owner")return res.status(403).json({ok:false,error:"owner_access_required"});
    const orders=await sql`UPDATE store_orders SET status='fulfilled',fulfilled_at=COALESCE(fulfilled_at,NOW()),updated_at=NOW()
      WHERE id=${orderId} AND status IN ('paid','processing','fulfilled') RETURNING id,customer_id,subtotal_cents,discount_cents,paid_at`;
    if(!orders.length)return res.status(409).json({ok:false,error:"order_not_ready_for_fulfilment"});
    const order=orders[0];
    if(order.customer_id && order.paid_at){
      const eligible= Math.max(0,Number(order.subtotal_cents)-Number(order.discount_cents));
      const reward=Math.floor(eligible*0.05);
      if(reward>0)await sql`INSERT INTO store_reward_ledger(customer_id,order_id,entry_type,amount_cents,eligible_merchandise_cents,idempotency_key,note)
        VALUES(${order.customer_id},${order.id},'earn',${reward},${eligible},${"reward-earn-order-"+order.id},'5% reward earned on fulfilled order')
        ON CONFLICT(idempotency_key) DO NOTHING`;
      const attribution=await sql`SELECT partner_id FROM store_referral_attributions WHERE customer_id=${order.customer_id} LIMIT 1`;
      if(attribution.length){
        const partnerId=Number(attribution[0].partner_id);
        const commission=Math.floor(eligible/5000)*1000;
        if(commission>0)await sql`INSERT INTO store_commission_ledger(partner_id,order_id,entry_type,eligible_merchandise_cents,amount_cents,status,idempotency_key,description)
          VALUES(${partnerId},${order.id},'commission',${eligible},${commission},'pending',${"referral-commission-order-"+order.id},'R10 per complete R50 of eligible merchandise spend')
          ON CONFLICT(idempotency_key) DO NOTHING`;
        if(eligible>=25000){
          const prior=await sql`SELECT 1 FROM store_orders WHERE customer_id=${order.customer_id} AND id<>${order.id} AND paid_at IS NOT NULL LIMIT 1`;
          if(!prior.length)await sql`INSERT INTO store_commission_ledger(partner_id,order_id,entry_type,eligible_merchandise_cents,amount_cents,status,idempotency_key,description)
            VALUES(${partnerId},${order.id},'first_purchase_bonus',${eligible},5000,'pending',${"referral-first-customer-"+order.customer_id},'First qualifying customer purchase bonus')
            ON CONFLICT(idempotency_key) DO NOTHING`;
        }
      }
      const recruited=await sql`SELECT a.partner_id,p.recruited_by_partner_id
        FROM store_referral_attributions a JOIN store_referral_partners p ON p.id=a.partner_id
        WHERE a.customer_id=${order.customer_id} AND p.status='approved' AND p.recruited_by_partner_id IS NOT NULL LIMIT 1`;
      if(recruited.length && eligible>=25000){
        const priorSale=await sql`SELECT 1 FROM store_referral_attributions a
          JOIN store_orders o ON o.customer_id=a.customer_id
          WHERE a.partner_id=${Number(recruited[0].partner_id)} AND o.id<>${order.id}
            AND o.paid_at IS NOT NULL AND o.fulfilled_at IS NOT NULL AND o.status IN ('fulfilled','refunded') LIMIT 1`;
        if(!priorSale.length)await sql`INSERT INTO store_commission_ledger(partner_id,order_id,entry_type,eligible_merchandise_cents,amount_cents,status,idempotency_key,description)
          VALUES(${Number(recruited[0].recruited_by_partner_id)},${order.id},'recruitment_reward',${eligible},5000,'pending',${"reseller-recruitment-sale-"+recruited[0].partner_id},'First qualifying customer sale attributed to recruited reseller')
          ON CONFLICT(idempotency_key) DO NOTHING`;
      }
    }
    return res.status(200).json({ok:true,message:"Order marked fulfilled; reward and referral ledger entries were processed where eligible."});
  }catch(error){
    console.error("[owner/orders/fulfil]",error);
    return res.status(503).json({ok:false,error:"order_fulfilment_unavailable"});
  }
}
