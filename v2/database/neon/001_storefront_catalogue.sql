-- Ekhaya Scents Vercel + Neon storefront catalogue.
-- Apply only to the dedicated Ekhaya Scents Neon staging branch first.
-- Do not run against the legacy WooCommerce/MySQL database.

CREATE TABLE IF NOT EXISTS store_products (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  slug TEXT NOT NULL UNIQUE,
  sku TEXT UNIQUE,
  name TEXT NOT NULL,
  short_description TEXT,
  description TEXT,
  product_type TEXT NOT NULL CHECK (product_type IN ('simple','variable','bundle')),
  brand_line TEXT,
  image_path TEXT,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  sort_order INTEGER NOT NULL DEFAULT 100,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS store_product_variants (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  product_id BIGINT NOT NULL REFERENCES store_products(id) ON DELETE RESTRICT,
  sku TEXT NOT NULL UNIQUE,
  size_label TEXT,
  price_zar NUMERIC(12,2) NOT NULL CHECK (price_zar >= 0),
  stock_status TEXT NOT NULL DEFAULT 'in_stock' CHECK (stock_status IN ('in_stock','out_of_stock','backorder')),
  stock_quantity INTEGER CHECK (stock_quantity IS NULL OR stock_quantity >= 0),
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  sort_order INTEGER NOT NULL DEFAULT 100,
  UNIQUE (product_id, size_label)
);

INSERT INTO store_products
  (slug, sku, name, short_description, product_type, brand_line, image_path, sort_order)
VALUES
  ('umoya','OR-UMOYA','Umoya','The Scent of Spirit','variable','Origin Signature','assets/catalogue/Origin_Umoya_For Him.webp',10),
  ('amandla','OR-AMANDLA','Amandla','The Scent of Strength','variable','Origin Signature','assets/catalogue/Amandla_ Scent of Strength_For Him.webp',20),
  ('isibindi','OR-ISIBINDI','Isibindi','The Scent of Courage','variable','Origin Signature','assets/catalogue/Origin Isibindi Luxury Fragrance_For Him.webp',30),
  ('isithunzi','OR-ISITHUNZI','Isithunzi','The Scent of Presence','variable','Origin Signature','assets/catalogue/Origin Isithunzi_For Him.webp',40),
  ('ulonwabo','OR-ULONWABO','Ulonwabo','The Scent of Happiness','variable','Origin Signature','assets/catalogue/Origin_Ulonwabo_For Her.webp',50),
  ('ubulumko','OR-UBULUMKO','Ubulumko','The Scent of Wisdom','variable','Origin Signature','assets/catalogue/Origin_ Ubulumko_For Her.webp',60),
  ('ubunono','OR-UBUNONO','Ubunono','The Scent of Elegance','variable','Origin Signature','assets/catalogue/Origin_Ubunono_For Her.webp',70),
  ('ubukhosi','OR-UBUKHOSI','Ubukhosi','The Scent of Royalty','variable','Origin Signature','assets/catalogue/Origin_Ubukhosi_For Her.webp',80),
  ('lady-million','OI-LADY-MILLION','Lady Million','Origin Inspired · For Her','variable','Origin Inspired','assets/catalogue/Origin Inpired Lady Million_For Her.webp',90),
  ('black-opium','OI-BLACK-OPIUM','Black Opium','Origin Inspired · For Her','variable','Origin Inspired','assets/catalogue/Origin Inspired Black Opium_For Her.webp',100),
  ('good-girl','OI-GOOD-GIRL','Good Girl','Origin Inspired · For Her','variable','Origin Inspired','assets/catalogue/Origin Inspired Good Girl_For Her.webp',110),
  ('invictus','OI-INVICTUS','Invictus','Origin Inspired · For Him','variable','Origin Inspired','assets/catalogue/Origin Inspired Invictus_For Him.webp',120),
  ('la-vie-est-belle','OI-LA-VIE-EST-BELLE','La Vie Est Belle','Origin Inspired · For Her','variable','Origin Inspired','assets/catalogue/Origin Inspired_ La Vie Est Belle_For Her.webp',130),
  ('reed-diffuser','HOME-REED-150','Reed Diffuser','150ml · Home fragrance','simple','Home Fragrance','assets/catalogue/Reed Diffuser.webp',140),
  ('linen-spray','HOME-LINEN-250','Linen Spray','250ml · Home fragrance','simple','Home Fragrance','assets/catalogue/Linen Spray.webp',150),
  ('car-perfume','CAR-PERFUME-7','Car Perfume','7ml · Car fragrance','simple','Car Fragrance','assets/catalogue/7ml Car Perfume Amber and Oud.webp',160),
  ('professional-starter-kit','KIT-PRO-1099','Professional Starter Kit','3 fragrance oils, UV base, bottles, testers and digital mixing guide','bundle','Fragrance Supplies','assets/catalogue/Ekhaya Scents Luxury Packaging Collection.webp',170)
ON CONFLICT (slug) DO UPDATE SET
  name=EXCLUDED.name,
  short_description=EXCLUDED.short_description,
  product_type=EXCLUDED.product_type,
  brand_line=EXCLUDED.brand_line,
  image_path=EXCLUDED.image_path,
  sort_order=EXCLUDED.sort_order,
  updated_at=NOW();

INSERT INTO store_product_variants
  (product_id, sku, size_label, price_zar, sort_order)
SELECT p.id, p.sku || '-' || v.size_code, v.size_label, v.price_zar, v.sort_order
FROM store_products p
CROSS JOIN (VALUES
  ('30ML','30ml',169.00,10),
  ('50ML','50ml',249.00,20),
  ('100ML','100ml',349.00,30)
) AS v(size_code,size_label,price_zar,sort_order)
WHERE p.slug IN ('umoya','amandla','isibindi','isithunzi','ulonwabo','ubulumko','ubunono','ubukhosi')
ON CONFLICT (sku) DO UPDATE SET
  price_zar=EXCLUDED.price_zar, size_label=EXCLUDED.size_label, is_active=TRUE;

INSERT INTO store_product_variants
  (product_id, sku, size_label, price_zar, sort_order)
SELECT p.id, p.sku || '-30ML', '30ml', 199.00, 10 FROM store_products p
WHERE p.slug IN ('lady-million','black-opium','good-girl','invictus','la-vie-est-belle')
ON CONFLICT (sku) DO UPDATE SET price_zar=EXCLUDED.price_zar, is_active=TRUE;

INSERT INTO store_product_variants
  (product_id, sku, size_label, price_zar, sort_order)
SELECT p.id, p.sku || '-50ML', '50ml', 299.00, 20 FROM store_products p
WHERE p.slug IN ('lady-million','black-opium','good-girl','invictus','la-vie-est-belle')
ON CONFLICT (sku) DO UPDATE SET price_zar=EXCLUDED.price_zar, is_active=TRUE;

INSERT INTO store_product_variants
  (product_id, sku, size_label, price_zar, sort_order)
SELECT p.id, p.sku || '-100ML', '100ml', 399.00, 30 FROM store_products p
WHERE p.slug IN ('lady-million','black-opium','good-girl','invictus','la-vie-est-belle')
ON CONFLICT (sku) DO UPDATE SET price_zar=EXCLUDED.price_zar, is_active=TRUE;

INSERT INTO store_product_variants (product_id, sku, size_label, price_zar)
SELECT p.id, p.sku, NULL, v.price_zar
FROM store_products p
JOIN (VALUES
  ('reed-diffuser',299.00),
  ('linen-spray',149.00),
  ('car-perfume',50.00),
  ('professional-starter-kit',1099.00)
) AS v(slug,price_zar) ON v.slug=p.slug
ON CONFLICT (sku) DO UPDATE SET price_zar=EXCLUDED.price_zar, is_active=TRUE;

UPDATE store_products
SET description = 'Professional fragrance-making starter bundle. Includes 3 × 50ml pure fragrance oils (2 men’s scents and 1 women’s scent), 1 × 1L UV fragrance base, 10 × 30ml perfume bottles with spray atomisers, 10 × 10ml tester bottles, and 1 digital perfume-mixing guide (E-book). The digital guide is supplied securely after successful payment.'
WHERE slug='professional-starter-kit';
