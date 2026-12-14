export default async function handler(req: any, res: any) {
  if (req.method !== "GET") {
    res.setHeader("Allow", "GET");
    return res.status(405).json({ ok: false, error: "method_not_allowed" });
  }

  const databaseConfigured = Boolean(process.env.DATABASE_URL);
  return res.status(200).json({
    ok: true,
    service: "ekhaya-scents-store",
    environment: process.env.VERCEL_ENV ?? "local",
    database_configured: databaseConfigured
  });
}
