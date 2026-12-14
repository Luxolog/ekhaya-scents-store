import type { VercelRequest, VercelResponse } from "@vercel/node";
import { randomBytes, createHash } from "node:crypto";
import { db } from "../../lib/db.js";
import { getSession, normaliseEmail, sameOrigin } from "../../lib/auth.js";

type ItemInput = { id?: unknown; slug?: unknown; size?: unknown; quantity?: unknown };
const cents = (value: unknown) => Math.round(Number(value) * 100);
const enc = (value: string) => encodeURIComponent(value).replace(/%20/g, "+").replace(/[!'()*]/g, c => "%" + c.charCodeAt(0).toString(16).toUpperCase());
function signature(fields: Record<string,string>, passphrase?: string) {
  const body = Object.entries(fields).filter(([,v]) => v !== "").map(([k,v]) => k+"="+enc(v)).join("&");
  return createHash("md5").update(body + (passphrase ? "&passphrase="+enc(passphrase.trim()) : "")).digest("hex");
}

export default async function handler(req: VercelRequest, res: VercelResponse) {
  if (req.method !== "POST") { res.setHeader("Allow", "POST"); return res.status(405).json({ok:false,error:"method_not_allowed"}); }
  if (!sameOrigin(req)) return res.status(403).json({ok:false,error:"origin_not_allowed"});
  if (process.env.PAYFAST_MODE !== "sandbox") return res.status(503).json({ok:false,error:"sandbox_only_checkout"});
  const merchantId = process.env.PAYFAST_SANDBOX_MERCHANT_ID || "";
  const merchantKey = process.env.PAYFAST_SANDBOX_MERCHANT_KEY || "";
  const passphrase = process.env.PAYFAST_SANDBOX_PASSPHRASE || "";
  const baseUrl = process.env.STORE_PUBLIC_URL || "";
  if (!merchantId || !merchantKey || !baseUrl || !/^https:\/\//i.test(baseUrl)) return res.status(503).json({ok:false,error:"payment_not_configured"});
  const body = req.body || {};
  const email = normaliseEmail(body.email);
  const first = typeof body.first_name === "string" ? body.first_name.trim() : "";
  const last = typeof body.last_name === "string" ? body.last_name.trim() : "";
  const phone = typeof body.phone === "string" ? body.phone.trim() : "";
  const shippingCode = typeof body.shipping_method === "string" ? body.shipping_method.trim() : "";
  const referralCode = typeof body.referral_code === "string" ? body.referral_code.trim().toUpperCase() : "";
  const address = {
    address_line1: typeof body.address_1 === "string" ? body.address_1.trim() : "",
    address_line2: typeof body.address_2 === "string" ? body.address_2.trim() : "",
    city: typeof body.city === "string" ? body.city.trim() : "",
    province: typeof body.province === "string" ? body.province.trim() : "",
    postal_code: typeof body.postcode === "string" ? body.postcode.trim() : "",
    country_code: "ZA"
  };
  const rawItems: ItemInput[] = Array.isArray(body.items) ? body.items : [];
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) || !first || !last || !phone ||
      !address.address_line1 || !address.city || !address.province || !address.postal_code ||
      !shippingCode || rawItems.length < 1 || rawItems.length > 30) {
    return res.status(400).json({ok:false,error:"invalid_checkout_details"});
  }
  const items = rawItems.map(i => ({
    slug: typeof (i.slug ?? i.id) === "string" ? String(i.slug ?? i.id) : "",
    size_label: typeof i.size === "string" && i.size ? i.size : null,
    quantity: Number(i.quantity)
  }));
  if (items.some(i => !/^[a-z0-9-]{1,100}$/.test(i.slug) || !Number.isInteger(i.quantity) || i.quantity < 1 || i.quantity > 20)) {
    return res.status(400).json({ok:false,error:"invalid_cart_items"});
  }
  try {
    const sql = db();
    const session = await getSession(req);
    const customerId = session ? Number(session.customer_id) : null;
    if (session && session.email !== email) return res.status(400).json({ok:false,error:"checkout_email_must_match_signed_in_account"});
    const shippingRows = await sql`SELECT code,label,service_type,amount_cents,estimated_min_days,estimated_max_days
      FROM store_shipping_methods WHERE code=${shippingCode} AND is_active=TRUE LIMIT 1`;
    if (!shippingRows.length) return res.status(400).json({ok:false,error:"shipping_method_unavailable"});
    const method = shippingRows[0];
    if (referralCode && !customerId) return res.status(400).json({ok:false,error:"sign_in_to_use_referral_code"});
    if (referralCode) {
      const partners = await sql`SELECT id FROM store_referral_partners WHERE referral_code=${referralCode} AND status='approved' AND customer_id<>${customerId} LIMIT 1`;
      if (!partners.length) return res.status(400).json({ok:false,error:"referral_code_invalid"});
    }
    const itemJson = JSON.stringify(items);
    const orderNumber = "EKH-" + Date.now().toString(36).toUpperCase() + "-" + randomBytes(3).toString("hex").toUpperCase();
    const paymentId = "EKH" + randomBytes(12).toString("hex").toUpperCase();
    const created = await sql`WITH requested AS (
        SELECT x.slug,x.size_label,x.quantity,p.id AS product_id,p.slug AS product_slug,p.name AS product_name,
               v.id AS variant_id,v.sku,v.price_zar,v.stock_quantity
        FROM jsonb_to_recordset(${itemJson}::jsonb) AS x(slug text,size_label text,quantity integer)
        JOIN store_products p ON p.slug=x.slug AND p.is_active=TRUE
        JOIN store_product_variants v ON v.product_id=p.id AND v.is_active=TRUE
          AND ((x.size_label IS NULL AND v.size_label IS NULL) OR v.size_label=x.size_label)
      ), locked AS MATERIALIZED (
        SELECT v.id FROM store_product_variants v
        JOIN requested r ON r.variant_id=v.id
        FOR UPDATE OF v
      ), valid AS (
        SELECT COUNT(*)::int AS count,COALESCE(SUM((price_zar*100)::bigint*quantity),0)::bigint AS subtotal
        FROM requested
        WHERE quantity BETWEEN 1 AND 20
      ), stock_ok AS (
        SELECT NOT EXISTS (
          SELECT 1 FROM requested r
          WHERE r.stock_quantity IS NOT NULL
            AND EXISTS(SELECT 1 FROM locked l WHERE l.id=r.variant_id) AND
            r.stock_quantity - COALESCE((
              SELECT SUM(h.quantity)::int FROM store_inventory_reservations h
              WHERE h.variant_id=r.variant_id AND h.released_at IS NULL AND h.converted_at IS NULL AND h.expires_at>NOW()
            ),0) < r.quantity
        ) AS ok
      ), new_order AS (
        INSERT INTO store_orders
          (order_number,customer_id,customer_email,customer_name,customer_phone,subtotal_cents,shipping_cents,total_cents,shipping_snapshot,billing_snapshot,referral_code)
        SELECT ${orderNumber},${customerId},${email},${first+" "+last},${phone},v.subtotal,${Number(method.amount_cents)},v.subtotal+${Number(method.amount_cents)},
          ${JSON.stringify({code:method.code,label:method.label,service_type:method.service_type,amount_cents:method.amount_cents,estimated_min_days:method.estimated_min_days,estimated_max_days:method.estimated_max_days})}::jsonb,
          ${JSON.stringify(address)}::jsonb,${referralCode || null}
        FROM valid v CROSS JOIN stock_ok s
        WHERE v.count=${items.length} AND s.ok AND v.subtotal>0
        RETURNING id,order_number,total_cents
      ), new_items AS (
        INSERT INTO store_order_items(order_id,product_id,variant_id,product_slug,sku,product_name,variant_label,quantity,unit_price_cents,line_total_cents)
        SELECT o.id,r.product_id,r.variant_id,r.product_slug,r.sku,r.product_name,r.size_label,r.quantity,
          (r.price_zar*100)::bigint,(r.price_zar*100)::bigint*r.quantity
        FROM new_order o CROSS JOIN requested r
        RETURNING id
      ), holds AS (
        INSERT INTO store_inventory_reservations(order_id,variant_id,quantity,expires_at)
        SELECT o.id,r.variant_id,r.quantity,NOW()+INTERVAL '30 minutes'
        FROM new_order o CROSS JOIN requested r
        WHERE r.stock_quantity IS NOT NULL
        ON CONFLICT(order_id,variant_id) DO UPDATE SET quantity=EXCLUDED.quantity,expires_at=EXCLUDED.expires_at,released_at=NULL,converted_at=NULL
        RETURNING id
      ), attempt AS (
        INSERT INTO store_payment_attempts(order_id,provider,merchant_payment_id,status,amount_cents,currency)
        SELECT id,'payfast_sandbox',${paymentId},'created',total_cents,'ZAR' FROM new_order
        RETURNING order_id,merchant_payment_id,amount_cents
      )
      SELECT o.id,o.order_number,o.total_cents,a.merchant_payment_id
      FROM new_order o JOIN attempt a ON a.order_id=o.id
      WHERE (SELECT COUNT(*) FROM new_items)=${items.length}`;
    if (!created.length) return res.status(409).json({ok:false,error:"cart_unavailable_or_stock_insufficient",message:"One or more products are unavailable or do not have sufficient stock. Please refresh your bag."});
    const order = created[0];
    const returnUrl = new URL("/account/order-return",baseUrl).toString();
    const cancelUrl = new URL("/account/order-cancelled",baseUrl).toString();
    const notifyUrl = new URL("/api/payments/payfast-itn",baseUrl).toString();
    const fields: Record<string,string> = {
      merchant_id: merchantId, merchant_key: merchantKey,
      return_url: returnUrl, cancel_url: cancelUrl, notify_url: notifyUrl,
      name_first: first.slice(0,100), name_last: last.slice(0,100), email_address: email.slice(0,100),
      m_payment_id: String(order.merchant_payment_id),
      amount: (Number(order.total_cents)/100).toFixed(2),
      item_name: ("Ekhaya Scents order "+order.order_number).slice(0,100)
    };
    fields.signature = signature(fields,passphrase);
    await sql`UPDATE store_payment_attempts SET raw_response=${JSON.stringify({gateway:"sandbox",form_fields:fields})}::jsonb,status='pending',updated_at=NOW()
      WHERE merchant_payment_id=${paymentId}`;
    return res.status(200).json({ok:true,order_number:order.order_number,payment_url:"https://sandbox.payfast.co.za/eng/process",payment_fields:fields});
  } catch(error) {
    console.error("[checkout/create]",error);
    return res.status(503).json({ok:false,error:"checkout_unavailable"});
  }
}
