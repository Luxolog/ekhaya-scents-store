import type { VercelRequest,VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { normaliseEmail,randomToken,sha256,sameOrigin } from "../../lib/auth.js";
export default async function handler(req:VercelRequest,res:VercelResponse){
 if(req.method!=="POST"){res.setHeader("Allow","POST");return res.status(405).json({ok:false,error:"method_not_allowed"});}
 if(!sameOrigin(req))return res.status(403).json({ok:false,error:"origin_not_allowed"});
 const email=normaliseEmail(req.body?.email);
 const generic="If the account needs verification, a new email will be sent.";
 if(!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email))return res.status(200).json({ok:true,message:generic});
 try{
  const sql=db();const rows=await sql`SELECT id,first_name FROM store_customers WHERE email=${email} AND status='active' AND email_verified_at IS NULL LIMIT 1`;
  if(rows.length){
   const customer=rows[0],token=randomToken(32);
   await sql`UPDATE store_email_tokens SET consumed_at=NOW() WHERE customer_id=${customer.id} AND purpose='verify_email' AND consumed_at IS NULL`;
   await sql`INSERT INTO store_email_tokens(customer_id,token_hash,purpose,expires_at) VALUES(${customer.id},${sha256(token)},'verify_email',NOW()+INTERVAL '24 hours')`;
   const key=process.env.RESEND_API_KEY,base=process.env.STORE_PUBLIC_URL;
   if(key&&base){
    const url=new URL("/account/verify/",base);url.searchParams.set("token",token);
    const safe=String(customer.first_name||"there").replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]||c));
    const sent=await fetch("https://api.resend.com/emails",{method:"POST",headers:{Authorization:"Bearer "+key,"Content-Type":"application/json"},body:JSON.stringify({from:process.env.STORE_EMAIL_FROM||"Ekhaya Scents <hello@ekhayascents.co.za>",to:[email],subject:"Verify your Ekhaya Scents account",html:"<p>Hello "+safe+",</p><p><a href=\""+url.toString()+"\">Verify your email address</a></p><p>This link expires in 24 hours.</p>"})});
    if(!sent.ok)console.error("[auth/resend-verification] provider rejected",sent.status);
   }
  }
  return res.status(200).json({ok:true,message:generic});
 }catch(error){console.error("[auth/resend-verification]",error);return res.status(200).json({ok:true,message:generic});}
}
