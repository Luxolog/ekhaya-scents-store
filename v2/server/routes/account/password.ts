import type { VercelRequest,VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { getSession,sameOrigin,verifyPassword,hashPassword,cookieValue,sha256,randomToken,setSessionCookie } from "../../lib/auth.js";
export default async function handler(req:VercelRequest,res:VercelResponse){
 if(req.method!=="POST"){res.setHeader("Allow","POST");return res.status(405).json({ok:false,error:"method_not_allowed"});}
 if(!sameOrigin(req))return res.status(403).json({ok:false,error:"origin_not_allowed"});
 const current=typeof req.body?.current_password==="string"?req.body.current_password:"";
 const next=typeof req.body?.new_password==="string"?req.body.new_password:"";
 if(next.length<12||next.length>128)return res.status(400).json({ok:false,error:"new_password_must_be_12_to_128_characters"});
 try{
  const session=await getSession(req);if(!session)return res.status(401).json({ok:false,error:"authentication_required"});
  const sql=db();const rows=await sql`SELECT password_hash FROM store_customers WHERE id=${session.customer_id} LIMIT 1`;
  if(!rows.length||!(await verifyPassword(current,rows[0].password_hash)))return res.status(400).json({ok:false,error:"current_password_incorrect"});
  const passwordHash=await hashPassword(next),oldToken=cookieValue(req,"ekhaya_session"),newToken=randomToken(48);
  await sql`UPDATE store_customers SET password_hash=${passwordHash},updated_at=NOW() WHERE id=${session.customer_id}`;
  await sql`DELETE FROM store_customer_sessions WHERE customer_id=${session.customer_id} AND token_hash<>${sha256(oldToken||"")}`;
  await sql`UPDATE store_customer_sessions SET token_hash=${sha256(newToken)},csrf_hash=NULL,expires_at=NOW()+INTERVAL '14 days',last_seen_at=NOW()
    WHERE id=${session.session_id}`;
  setSessionCookie(res,newToken);
  return res.status(200).json({ok:true,message:"Password changed. Other active sessions have been signed out."});
 }catch(error){console.error("[account/password]",error);return res.status(503).json({ok:false,error:"password_change_unavailable"});}
}
