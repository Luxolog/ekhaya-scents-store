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
      WHERE id=${orderId} AND status IN ('paid','processing','fulfilled') RETURNING id,customer_id,subtotal_cents,discount_cents`;
    if(!orders.length)return res.status(409).json({ok:false,error:"order_not_ready_for_fulfilment"});
    const order=orders[0];
    if(order.customer_id){
      const eligible= Math.max(0,Number(order.subtotal_cents)-Number(order.discount_cents));
      const reward=Math.floor(eligible*0.05);
      if(reward>0)await sql`INSERT INTO store_reward_ledger(customer_id,order_id,entry_type,amount_cents,eligible_merchandise_cents,idempotency_key,note)
        VALUES(${order.customer_id},${order.id},'earn',${reward},${eligible},${"reward-earn-order-"+order.id},'5% reward earned on fulfilled order')
        ON CONFLICT(idempotency_key) DO NOTHING`;
      const attribution=await sql`SELECT partner_id FROM store_referral_attributions WHERE customer_id=${order.customer_id} LIMIT 1`;
      if(attribution.length){
        const commission=Math.floor(eligible/5000)*1000;
        if(commission>0)await sql`INSERT INTO store_commission_ledger(partner_id,order_id,entry_type,eligible_merchandise_cents,amount_cents,status,idempotency_key)
          VALUES(${attribution[0].partner_id},${order.id},'commission',${eligible},${commission},'pending',${"referral-commission-order-"+order.id})
          ON CONFLICT(idempotency_key) DO NOTHING`;
      }
    }
    return res.status(200).json({ok:true,message:"Order marked fulfilled; reward and referral ledger entries were processed where eligible."});
  }catch(error){
    console.error("[owner/orders/fulfil]",error);
    return res.status(503).json({ok:false,error:"order_fulfilment_unavailable"});
  }
}
