import type { VercelRequest, VercelResponse } from "@vercel/node";
import { db } from "../../lib/db.js";
import { getSession, randomToken, sha256, sameOrigin } from "../../lib/auth.js";

export default async function handler(req: VercelRequest, res: VercelResponse) {
  if (req.method !== "GET") { res.setHeader("Allow","GET"); return res.status(405).json({ok:false,error:"method_not_allowed"}); }
  if (!sameOrigin(req)) return res.status(403).json({ok:false,error:"origin_not_allowed"});
  try {
    const session = await getSession(req);
    if (!session) return res.status(401).json({ok:false,error:"authentication_required"});
    const token = randomToken(32);
    const sql = db();
    await sql`UPDATE store_customer_sessions SET csrf_hash=${sha256(token)} WHERE id=${session.session_id}`;
    return res.status(200).json({ok:true,csrf_token:token});
  } catch (error) {
    console.error("[auth/csrf]",error);
    return res.status(503).json({ok:false,error:"service_unavailable"});
  }
}
