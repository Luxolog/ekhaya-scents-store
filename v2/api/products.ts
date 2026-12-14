import { db } from "../lib/db.js";

export default async function handler(req: any, res: any) {
  if (req.method !== "GET") {
    res.setHeader("Allow", "GET");
    return res.status(405).json({ ok: false, error: "method_not_allowed" });
  }

  try {
    const sql = db();
    const rows = await sql`
      SELECT
        p.slug, p.sku, p.name, p.short_description, p.description,
        p.product_type, p.brand_line, p.image_path, p.sort_order,
        v.size_label, v.price_zar, v.stock_status, v.stock_quantity
      FROM store_products p
      LEFT JOIN store_product_variants v ON v.product_id = p.id AND v.is_active = true
      WHERE p.is_active = true
      ORDER BY p.sort_order, p.name, v.sort_order
    `;

    const products = new Map<string, any>();
    for (const row of rows) {
      if (!products.has(row.slug)) {
        products.set(row.slug, {
          slug: row.slug,
          sku: row.sku,
          name: row.name,
          short_description: row.short_description,
          description: row.description,
          product_type: row.product_type,
          brand_line: row.brand_line,
          image_path: row.image_path,
          variants: []
        });
      }
      if (row.price_zar !== null && row.price_zar !== undefined) {
        products.get(row.slug).variants.push({
          size: row.size_label,
          price: Number(row.price_zar),
          stock_status: row.stock_status,
          stock_quantity: row.stock_quantity
        });
      }
    }

    return res.status(200).json({ ok: true, products: [...products.values()] });
  } catch (error) {
    console.error("[catalogue] database query failed", error);
    return res.status(503).json({ ok: false, error: "catalogue_temporarily_unavailable" });
  }
}
