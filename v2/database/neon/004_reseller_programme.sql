-- Ekhaya Scents reseller programme rebuild (PostgreSQL / Neon)
-- Apply after 001-003. Additive only; does not touch production data.
-- Wholesale stock buyers and referral partners remain separate account types.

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

-- A wholesale price is assigned by the owner per approved stock-buyer and SKU.
-- Existing store_wholesale_prices remains the source for the current catalogue UI.
CREATE TABLE IF NOT EXISTS store_wholesale_order_requests (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  reseller_id BIGINT NOT NULL REFERENCES store_wholesale_resellers(id) ON DELETE RESTRICT,
  request_number TEXT NOT NULL UNIQUE,
  status TEXT NOT NULL DEFAULT 'submitted'
    CHECK (status IN ('submitted','under_review','quoted','accepted','rejected','fulfilled','cancelled')),
  subtotal_cents BIGINT NOT NULL DEFAULT 0 CHECK (subtotal_cents >= 0),
  customer_note TEXT,
  owner_note TEXT,
  reviewed_by BIGINT REFERENCES store_customers(id),
  reviewed_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE TABLE IF NOT EXISTS store_wholesale_order_request_items (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  request_id BIGINT NOT NULL REFERENCES store_wholesale_order_requests(id) ON DELETE CASCADE,
  variant_id BIGINT NOT NULL REFERENCES store_product_variants(id) ON DELETE RESTRICT,
  sku_snapshot TEXT NOT NULL,
  product_name_snapshot TEXT NOT NULL,
  variant_label_snapshot TEXT,
  quantity INTEGER NOT NULL CHECK (quantity > 0),
  unit_price_cents BIGINT NOT NULL CHECK (unit_price_cents >= 0),
  line_total_cents BIGINT NOT NULL CHECK (line_total_cents = quantity * unit_price_cents)
);
CREATE INDEX IF NOT EXISTS store_wholesale_requests_reseller_idx
  ON store_wholesale_order_requests(reseller_id,created_at DESC);

-- Store first-touch attribution once per customer. Existing attribution table is retained.
ALTER TABLE store_referral_partners
  ADD COLUMN IF NOT EXISTS approved_by BIGINT REFERENCES store_customers(id),
  ADD COLUMN IF NOT EXISTS updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW();
ALTER TABLE store_referral_attributions
  ADD COLUMN IF NOT EXISTS attribution_source TEXT NOT NULL DEFAULT 'referral_code';

-- Append-only commission/reward ledger with explicit categories and payout batch records.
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

-- Audit actions are explicit and attributable to a customer/admin identity.
CREATE INDEX IF NOT EXISTS store_commission_status_created_idx
  ON store_commission_ledger(status,created_at);
CREATE INDEX IF NOT EXISTS store_commission_partner_status_idx
  ON store_commission_ledger(partner_id,status,created_at DESC);
