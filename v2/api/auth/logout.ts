import type { VercelRequest, VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { clearSessionCookie, cookieValue, sha256, sameOrigin } from "../../lib/auth.js";

export default async function handler(req: VercelRequest, res: VercelResponse) {
  if (req.method !== "POST") { res.setHeader("Allow","POST"); return res.status(405).json({ok:false,error:"method_not_allowed"}); }
  if (!sameOrigin(req)) return res.status(403).json({ok:false,error:"origin_not_allowed"});
  try {
    const token=cookieValue(req,"ekhaya_session");
    if(token){const sql=db();await sql`DELETE FROM store_customer_sessions WHERE token_hash=${sha256(token)}`;}
    clearSessionCookie(res);
    return res.status(200).json({ok:true});
  } catch(error) {
    console.error("[auth/logout]",error);
    clearSessionCookie(res);
    return res.status(200).json({ok:true});
  }
}
