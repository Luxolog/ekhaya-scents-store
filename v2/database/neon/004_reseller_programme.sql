-- Ekhaya Scents reseller programme rebuild (PostgreSQL / Neon).
-- Apply after 001-003 to an isolated staging database first.
-- Stock buyers and referral partners are separate programme types.

CREATE TABLE IF NOT EXISTS store_reseller_programme_applications (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  customer_id BIGINT NOT NULL REFERENCES store_customers(id) ON DELETE RESTRICT,
  programme_type TEXT NOT NULL CHECK (programme_type IN ('stock_buyer','referral_partner')),
  business_name TEXT,
  business_registration TEXT,
  status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','suspended')),
  owner_note TEXT,
  reviewed_by BIGINT REFERENCES store_customers(id),
  reviewed_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  UNIQUE(customer_id, programme_type)
);
CREATE INDEX IF NOT EXISTS store_reseller_applications_review_idx
  ON store_reseller_programme_applications(programme_type,status,created_at DESC);

-- Extend the legacy wholesale request tables created in 003; do not recreate them.
ALTER TABLE store_wholesale_order_requests
  ADD COLUMN IF NOT EXISTS request_number TEXT,
  ADD COLUMN IF NOT EXISTS subtotal_cents BIGINT NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS reviewed_by BIGINT REFERENCES store_customers(id),
  ADD COLUMN IF NOT EXISTS reviewed_at TIMESTAMPTZ;
UPDATE store_wholesale_order_requests
SET request_number='WR-'||id::text
WHERE request_number IS NULL;
ALTER TABLE store_wholesale_order_requests ALTER COLUMN request_number SET NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS store_wholesale_order_requests_number_uidx
  ON store_wholesale_order_requests(request_number);
ALTER TABLE store_wholesale_order_requests
  DROP CONSTRAINT IF EXISTS store_wholesale_order_requests_status_check;
ALTER TABLE store_wholesale_order_requests
  ADD CONSTRAINT store_wholesale_order_requests_status_check
  CHECK (status IN ('submitted','under_review','quoted','accepted','approved','rejected','fulfilled','cancelled'));

ALTER TABLE store_wholesale_order_request_items
  ADD COLUMN IF NOT EXISTS sku_snapshot TEXT,
  ADD COLUMN IF NOT EXISTS product_name_snapshot TEXT,
  ADD COLUMN IF NOT EXISTS variant_label_snapshot TEXT,
  ADD COLUMN IF NOT EXISTS unit_price_cents BIGINT,
  ADD COLUMN IF NOT EXISTS line_total_cents BIGINT;
UPDATE store_wholesale_order_request_items i
SET sku_snapshot=COALESCE(i.sku_snapshot,v.sku,'UNKNOWN'),
    product_name_snapshot=COALESCE(i.product_name_snapshot,p.name,'Product'),
    variant_label_snapshot=COALESCE(i.variant_label_snapshot,v.size_label),
    unit_price_cents=COALESCE(i.unit_price_cents,i.quoted_unit_price_cents,0),
    line_total_cents=COALESCE(i.line_total_cents,COALESCE(i.quoted_unit_price_cents,0)*i.quantity)
FROM store_product_variants v
JOIN store_products p ON p.id=v.product_id
WHERE v.id=i.variant_id;
UPDATE store_wholesale_order_request_items
SET sku_snapshot=COALESCE(sku_snapshot,'UNKNOWN'),
    product_name_snapshot=COALESCE(product_name_snapshot,'Product'),
    unit_price_cents=COALESCE(unit_price_cents,quoted_unit_price_cents,0),
    line_total_cents=COALESCE(line_total_cents,COALESCE(quoted_unit_price_cents,0)*quantity)
WHERE sku_snapshot IS NULL OR product_name_snapshot IS NULL
   OR unit_price_cents IS NULL OR line_total_cents IS NULL;
ALTER TABLE store_wholesale_order_request_items
  ALTER COLUMN sku_snapshot SET NOT NULL,
  ALTER COLUMN product_name_snapshot SET NOT NULL,
  ALTER COLUMN unit_price_cents SET NOT NULL,
  ALTER COLUMN line_total_cents SET NOT NULL;
ALTER TABLE store_wholesale_order_request_items
  DROP CONSTRAINT IF EXISTS store_wholesale_order_request_items_line_total_cents_check;
ALTER TABLE store_wholesale_order_request_items
  ADD CONSTRAINT store_wholesale_order_request_items_line_total_cents_check
  CHECK (line_total_cents=quantity*unit_price_cents);

ALTER TABLE store_referral_partners
  ADD COLUMN IF NOT EXISTS approved_by BIGINT REFERENCES store_customers(id),
  ADD COLUMN IF NOT EXISTS updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  ADD COLUMN IF NOT EXISTS recruited_by_partner_id BIGINT REFERENCES store_referral_partners(id);
ALTER TABLE store_referral_attributions
  ADD COLUMN IF NOT EXISTS attribution_source TEXT NOT NULL DEFAULT 'referral_code';

ALTER TABLE store_commission_ledger
  DROP CONSTRAINT IF EXISTS store_commission_ledger_entry_type_check;
ALTER TABLE store_commission_ledger
  ADD CONSTRAINT store_commission_ledger_entry_type_check
  CHECK (entry_type IN ('commission','first_purchase_bonus','recruitment_reward','reversal','adjustment','payout'));
ALTER TABLE store_commission_ledger
  DROP CONSTRAINT IF EXISTS store_commission_ledger_status_check;
ALTER TABLE store_commission_ledger
  ADD CONSTRAINT store_commission_ledger_status_check
  CHECK (status IN ('pending','approved','payable','paid','reversed','held'));
ALTER TABLE store_commission_ledger
  ADD COLUMN IF NOT EXISTS description TEXT,
  ADD COLUMN IF NOT EXISTS source_ledger_id BIGINT REFERENCES store_commission_ledger(id),
  ADD COLUMN IF NOT EXISTS reviewed_by BIGINT REFERENCES store_customers(id),
  ADD COLUMN IF NOT EXISTS reviewed_at TIMESTAMPTZ,
  ADD COLUMN IF NOT EXISTS paid_at TIMESTAMPTZ;

CREATE TABLE IF NOT EXISTS store_referral_payout_batches (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  batch_number TEXT NOT NULL UNIQUE,
  payout_month DATE NOT NULL,
  status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','approved','paid','cancelled')),
  total_cents BIGINT NOT NULL DEFAULT 0 CHECK (total_cents >= 0),
  payout_reference TEXT,
  created_by BIGINT REFERENCES store_customers(id),
  approved_by BIGINT REFERENCES store_customers(id),
  paid_by BIGINT REFERENCES store_customers(id),
  paid_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  UNIQUE(payout_month,batch_number)
);
CREATE TABLE IF NOT EXISTS store_referral_payout_items (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  batch_id BIGINT NOT NULL REFERENCES store_referral_payout_batches(id) ON DELETE RESTRICT,
  partner_id BIGINT NOT NULL REFERENCES store_referral_partners(id) ON DELETE RESTRICT,
  amount_cents BIGINT NOT NULL CHECK (amount_cents >= 10000),
  ledger_entry_ids BIGINT[] NOT NULL,
  payout_reference TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  UNIQUE(batch_id,partner_id)
);

CREATE INDEX IF NOT EXISTS store_commission_status_created_idx
  ON store_commission_ledger(status,created_at);
CREATE INDEX IF NOT EXISTS store_commission_partner_status_idx
  ON store_commission_ledger(partner_id,status,created_at DESC);
