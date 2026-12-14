import type { VercelRequest, VercelResponse } from "@vercel/node";
import { getSession } from "../../lib/auth.js";

export default async function handler(req: VercelRequest, res: VercelResponse) {
  if(req.method!=="GET"){res.setHeader("Allow","GET");return res.status(405).json({ok:false,error:"method_not_allowed"});}
  try{
    const session=await getSession(req);
    if(!session)return res.status(401).json({ok:false,error:"authentication_required"});
    return res.status(200).json({ok:true,customer:{id:session.customer_id,email:session.email,first_name:session.first_name,last_name:session.last_name,email_verified:Boolean(session.email_verified_at)}});
  }catch(error){
    console.error("[auth/me]",error);
    return res.status(503).json({ok:false,error:"account_unavailable"});
  }
}
