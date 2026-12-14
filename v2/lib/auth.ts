import { createHash, randomBytes, scrypt as scryptCallback, timingSafeEqual } from "node:crypto";
import { promisify } from "node:util";
import type { VercelRequest, VercelResponse } from "@vercel/node";
import { db } from "./db.js";

const scrypt = promisify(scryptCallback);
const SESSION_COOKIE = "ekhaya_session";
const SESSION_DAYS = 14;

export const sha256 = (value: string) => createHash("sha256").update(value).digest("hex");
export const randomToken = (bytes = 32) => randomBytes(bytes).toString("base64url");

export async function hashPassword(password: string) {
  const salt = randomToken(16);
  const derived = await scrypt(password, salt, 64) as Buffer;
  return `scrypt:${salt}:${derived.toString("hex")}`;
}

export async function verifyPassword(password: string, encoded: string) {
  const [scheme, salt, digest] = encoded.split(":");
  if (scheme !== "scrypt" || !salt || !digest) return false;
  const derived = await scrypt(password, salt, 64) as Buffer;
  const expected = Buffer.from(digest, "hex");
  return expected.length === derived.length && timingSafeEqual(expected, derived);
}

export function cookieValue(req: VercelRequest, name: string) {
  const raw = req.headers.cookie || "";
  const part = raw.split(";").map(v => v.trim()).find(v => v.startsWith(name + "="));
  return part ? decodeURIComponent(part.slice(name.length + 1)) : null;
}

export function setSessionCookie(res: VercelResponse, token: string, maxAge = SESSION_DAYS * 86400) {
  res.setHeader("Set-Cookie", `${SESSION_COOKIE}=${encodeURIComponent(token)}; Path=/; HttpOnly; Secure; SameSite=Lax; Max-Age=${maxAge}`);
}

export function clearSessionCookie(res: VercelResponse) {
  res.setHeader("Set-Cookie", `${SESSION_COOKIE}=; Path=/; HttpOnly; Secure; SameSite=Lax; Max-Age=0`);
}

export async function createSession(customerId: number, res: VercelResponse) {
  const token = randomToken(48);
  const sql = db();
  await sql`INSERT INTO store_customer_sessions (id,customer_id,token_hash,expires_at)
    VALUES (gen_random_uuid(),${customerId},${sha256(token)},NOW() + INTERVAL '14 days')`;
  setSessionCookie(res, token);
}

export async function getSession(req: VercelRequest) {
  const token = cookieValue(req, SESSION_COOKIE);
  if (!token) return null;
  const sql = db();
  const rows = await sql`SELECT s.id AS session_id,s.customer_id,s.csrf_hash,c.email,c.first_name,c.last_name,c.email_verified_at,c.status
    FROM store_customer_sessions s JOIN store_customers c ON c.id=s.customer_id
    WHERE s.token_hash=${sha256(token)} AND s.expires_at>NOW() AND c.status='active' LIMIT 1`;
  return rows[0] || null;
}

export async function requireCsrf(req: VercelRequest, session: any) {
  const supplied = req.headers["x-csrf-token"];
  if (!session?.csrf_hash || typeof supplied !== "string") return false;
  return sha256(supplied) === session.csrf_hash;
}

export function sameOrigin(req: VercelRequest) {
  const host = req.headers.host;
  const origin = req.headers.origin;
  const referer = req.headers.referer;
  if (!host) return false;
  try {
    const source = typeof origin === "string" ? origin : (typeof referer === "string" ? referer : "");
    return Boolean(source) && new URL(source).host.toLowerCase() === host.toLowerCase();
  } catch { return false; }
}

export function normaliseEmail(value: unknown) {
  return typeof value === "string" ? value.trim().toLowerCase() : "";
}
