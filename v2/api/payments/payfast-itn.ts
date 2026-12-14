import type { VercelRequest, VercelResponse } from "@vercel/node";
import { createHash, timingSafeEqual } from "node:crypto";
import { lookup } from "node:dns/promises";
import { db } from "../../lib/db.js";

function enc(value: string) {
  return encodeURIComponent(value).replace(/%20/g, "+").replace(/[!'()*]/g, c => "%" + c.charCodeAt(0).toString(16).toUpperCase());
}
function validSignature(payload: Record<string,string>, passphrase: string) {
  const supplied = (payload.signature || "").toLowerCase();
  if (!/^[a-f0-9]{32}$/.test(supplied)) return false;
  const fields = Object.entries(payload).filter(([key,value]) => key !== "signature" && value !== "").map(([key,value]) => key+"="+enc(value)).join("&");
  const expected = createHash("md5").update(fields+(passphrase ? "&passphrase="+enc(passphrase.trim()) : "")).digest("hex");
  const a=Buffer.from(supplied,"hex"),b=Buffer.from(expected,"hex");
  return a.length===b.length && timingSafeEqual(a,b);
}
function clientIp(req: VercelRequest) {
  const forwarded=req.headers["x-forwarded-for"];
  const value=typeof forwarded==="string"?forwarded.split(",")[0].trim():"";
  return value;
}
async function isPayfastIp(ip: string) {
  if (!ip || ip.includes(":")) return false;
  const hosts=["sandbox.payfast.co.za","www.payfast.co.za","w1w.payfast.co.za","w2w.payfast.co.za"];
  const addresses=new Set<string>();
  for (const host of hosts) {
    try { for (const entry of await lookup(host,{all:true})) addresses.add(entry.address); } catch {}
  }
  return addresses.has(ip);
}
export default async function handler(req: VercelRequest, res: VercelResponse) {
  if(req.method!=="POST"){res.setHeader("Allow","POST");return res.status(405).send("Method not allowed");}
  const payload:Record<string,string>={};
  if(req.body && typeof req.body==="object" && !Buffer.isBuffer(req.body)) {
    for(const [key,value] of Object.entries(req.body)) if(typeof value==="string"||typeof value==="number") payload[key]=String(value);
  } else if(typeof req.body==="string") {
    for(const [key,value] of new URLSearchParams(req.body)) payload[key]=value;
  }
  const mode=process.env.PAYFAST_MODE;
  const sandbox=mode==="sandbox";
  const expectedMerchant=process.env.PAYFAST_SANDBOX_MERCHANT_ID||"";
  const passphrase=process.env.PAYFAST_SANDBOX_PASSPHRASE||"";
  if(!sandbox){return res.status(503).send("ITN environment is not configured");}
  if(!validSignature(payload,passphrase) || payload.merchant_id!==expectedMerchant) return res.status(400).send("Invalid signature or merchant");
  if(!(await isPayfastIp(clientIp(req)))) return res.status(403).send("Unrecognised payment source");
  const paymentId=payload.m_payment_id||"";
  const paymentStatus=payload.payment_status||"";
  const providerPaymentId=payload.pf_payment_id||"";
  const gross=Number(payload.amount_gross);
  if(!paymentId||!providerPaymentId||!Number.isFinite(gross)||gross<=0) return res.status(400).send("Missing payment details");
  try {
    const verificationBody=new URLSearchParams(payload);
    const verification=await fetch("https://sandbox.payfast.co.za/eng/query/validate",{
      method:"POST",headers:{"Content-Type":"application/x-www-form-urlencoded"},body:verificationBody.toString()
    });
    const verificationText=(await verification.text()).trim();
    if(!verification.ok||verificationText!=="VALID") return res.status(400).send("PayFast server validation failed");
    const sql=db();
    const attempts=await sql`SELECT a.order_id,a.amount_cents,o.status AS order_status,o.customer_id,o.referral_code
      FROM store_payment_attempts a JOIN store_orders o ON o.id=a.order_id
      WHERE a.merchant_payment_id=${paymentId} AND a.provider='payfast_sandbox' LIMIT 1`;
    if(!attempts.length) return res.status(404).send("Payment reference not found");
    const attempt=attempts[0];
    if(Math.abs(Number(attempt.amount_cents)/100-gross)>0.01) return res.status(400).send("Payment amount mismatch");
    const eventKey=providerPaymentId+":"+paymentStatus;
    const event=await sql`INSERT INTO store_payment_events(provider,event_key,merchant_payment_id,payload,validation_status)
      VALUES('payfast_sandbox',${eventKey},${paymentId},${JSON.stringify(payload)}::jsonb,'valid')
      ON CONFLICT(provider,event_key) DO UPDATE SET validation_status='valid' WHERE store_payment_events.processed_at IS NULL RETURNING id`;
    if(!event.length) return res.status(200).send("Duplicate notification acknowledged");
    if(paymentStatus==="COMPLETE") {
      const updated=await sql`UPDATE store_orders SET status='paid',paid_at=COALESCE(paid_at,NOW()),updated_at=NOW()
        WHERE id=${attempt.order_id} AND status='pending_payment'
          AND EXISTS(SELECT 1 FROM store_payment_attempts WHERE merchant_payment_id=${paymentId} AND amount_cents=${attempt.amount_cents})
        RETURNING id`;
      if(updated.length) {
        await sql`UPDATE store_payment_attempts SET status='complete',provider_payment_id=${providerPaymentId},updated_at=NOW()
          WHERE merchant_payment_id=${paymentId}`;
        if (attempt.customer_id && attempt.referral_code) {
          const partners = await sql`SELECT id FROM store_referral_partners WHERE referral_code=${attempt.referral_code} AND status='approved' AND customer_id<>${attempt.customer_id} LIMIT 1`;
          if (partners.length) await sql`INSERT INTO store_referral_attributions(partner_id,customer_id,referral_code) VALUES(${partners[0].id},${attempt.customer_id},${attempt.referral_code}) ON CONFLICT(customer_id) DO NOTHING`;
        }
        const holds=await sql`UPDATE store_inventory_reservations SET converted_at=NOW()
          WHERE order_id=${attempt.order_id} AND released_at IS NULL AND converted_at IS NULL RETURNING variant_id,quantity`;
        for(const hold of holds) {
          await sql`UPDATE store_product_variants SET stock_quantity=GREATEST(0,stock_quantity-${Number(hold.quantity)})
            WHERE id=${hold.variant_id} AND stock_quantity IS NOT NULL`;
          await sql`INSERT INTO store_inventory_movements(variant_id,order_id,movement_type,quantity_delta,reason)
            VALUES(${hold.variant_id},${attempt.order_id},'sale',-${Number(hold.quantity)},'PayFast Sandbox payment completed')`;
        }
      }
    } else if(["FAILED","CANCELLED"].includes(paymentStatus)) {
      await sql`UPDATE store_payment_attempts SET status=CASE WHEN ${paymentStatus}='FAILED' THEN 'failed' ELSE 'cancelled' END,provider_payment_id=${providerPaymentId},updated_at=NOW()
        WHERE merchant_payment_id=${paymentId} AND status<>'complete'`;
      await sql`UPDATE store_orders SET status=CASE WHEN ${paymentStatus}='FAILED' THEN 'payment_failed' ELSE 'cancelled' END,updated_at=NOW()
        WHERE id=${attempt.order_id} AND status='pending_payment'`;
      await sql`UPDATE store_inventory_reservations SET released_at=NOW()
        WHERE order_id=${attempt.order_id} AND released_at IS NULL AND converted_at IS NULL`;
    }
    await sql`UPDATE store_payment_events SET processed_at=NOW() WHERE id=${event[0].id}`;
    return res.status(200).send("OK");
  } catch(error) {
    console.error("[payments/payfast-itn]",error);
    return res.status(503).send("Notification processing failed");
  }
}
