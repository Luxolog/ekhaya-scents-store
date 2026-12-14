import type { VercelRequest, VercelResponse } from "@vercel/node";
import auth_csrf from "../../server/routes/auth/csrf.js";
import auth_login from "../../server/routes/auth/login.js";
import auth_logout from "../../server/routes/auth/logout.js";
import auth_me from "../../server/routes/auth/me.js";
import auth_password_reset_complete from "../../server/routes/auth/password-reset-complete.js";
import auth_password_reset_request from "../../server/routes/auth/password-reset-request.js";
import auth_register from "../../server/routes/auth/register.js";
import auth_resend_verification from "../../server/routes/auth/resend-verification.js";
import auth_verify from "../../server/routes/auth/verify.js";

const routes: Record<string, (req: VercelRequest, res: VercelResponse) => unknown> = {
  "csrf": auth_csrf,
  "login": auth_login,
  "logout": auth_logout,
  "me": auth_me,
  "password-reset-complete": auth_password_reset_complete,
  "password-reset-request": auth_password_reset_request,
  "register": auth_register,
  "resend-verification": auth_resend_verification,
  "verify": auth_verify,
};

export default async function handler(req: VercelRequest, res: VercelResponse) {
  const raw = req.query.path;
  const parts = Array.isArray(raw) ? raw : typeof raw === "string" ? [raw] : [];
  const route = parts.join("/");
  const target = routes[route];
  if (!target) return res.status(404).json({ ok: false, error: "not_found" });
  return target(req, res);
}
