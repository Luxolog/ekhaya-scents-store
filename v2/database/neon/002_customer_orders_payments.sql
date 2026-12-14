-- Ekhaya Scents transactional foundation (PostgreSQL / Neon).
-- Apply only to the isolated staging branch after its compute is approved.
-- Prices and totals are stored in integer cents to avoid floating-point arithmetic.

CREATE TABLE IF NOT EXISTS store_customers (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  email TEXT NOT NULL UNIQUE,
  password_hash TEXT NOT NULL,
  first_name TEXT NOT NULL,
  last_name TEXT NOT NULL,
  phone TEXT,
  email_verified_at TIMESTAMPTZ,
  marketing_consent BOOLEAN NOT NULL DEFAULT FALSE,
  marketing_consent_at TIMESTAMPTZ,
  status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','locked','deleted')),
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS store_customer_sessions (
  id UUID PRIMARY KEY,
  customer_id BIGINT NOT NULL REFERENCES store_customers(id) ON DELETE CASCADE,
  token_hash TEXT NOT NULL UNIQUE,
  csrf_hash TEXT,
  expires_at TIMESTAMPTZ NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  last_seen_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS store_customer_sessions_customer_idx ON store_customer_sessions(customer_id);
CREATE INDEX IF NOT EXISTS store_customer_sessions_expiry_idx ON store_customer_sessions(expires_at);

CREATE TABLE IF NOT EXISTS store_email_tokens (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  customer_id BIGINT NOT NULL REFERENCES store_customers(id) ON DELETE CASCADE,
  token_hash TEXT NOT NULL UNIQUE,
  purpose TEXT NOT NULL CHECK (purpose IN ('verify_email','reset_password')),
  expires_at TIMESTAMPTZ NOT NULL,
  consumed_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS store_email_tokens_customer_idx ON store_email_tokens(customer_id,purpose);

CREATE TABLE IF NOT EXISTS store_customer_addresses (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  customer_id BIGINT NOT NULL REFERENCES store_customers(id) ON DELETE CASCADE,
  recipient_name TEXT NOT NULL,
  phone TEXT,
  address_line1 TEXT NOT NULL,
  address_line2 TEXT,
  suburb TEXT,
  city TEXT NOT NULL,
  province TEXT,
  postal_code TEXT NOT NULL,
  country_code CHAR(2) NOT NULL DEFAULT 'ZA',
  is_default BOOLEAN NOT NULL DEFAULT FALSE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS store_customer_addresses_customer_idx ON store_customer_addresses(customer_id);

CREATE TABLE IF NOT EXISTS store_orders (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  order_number TEXT NOT NULL UNIQUE,
  customer_id BIGINT REFERENCES store_customers(id) ON DELETE SET NULL,
  customer_email TEXT NOT NULL,
  customer_name TEXT NOT NULL,
  customer_phone TEXT,
  status TEXT NOT NULL DEFAULT 'pending_payment'
    CHECK (status IN ('pending_payment','paid','processing','fulfilled','cancelled','refunded','payment_failed')),
  currency CHAR(3) NOT NULL DEFAULT 'ZAR' CHECK (currency='ZAR'),
  subtotal_cents BIGINT NOT NULL CHECK (subtotal_cents >= 0),
  discount_cents BIGINT NOT NULL DEFAULT 0 CHECK (discount_cents >= 0),
  shipping_cents BIGINT NOT NULL DEFAULT 0 CHECK (shipping_cents >= 0),
  tax_cents BIGINT NOT NULL DEFAULT 0 CHECK (tax_cents >= 0),
  total_cents BIGINT NOT NULL CHECK (total_cents >= 0),
  shipping_snapshot JSONB NOT NULL DEFAULT '{}'::jsonb,
  billing_snapshot JSONB NOT NULL DEFAULT '{}'::jsonb,
  referral_code TEXT,
  paid_at TIMESTAMPTZ,
  fulfilled_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  CHECK (total_cents = subtotal_cents - discount_cents + shipping_cents + tax_cents)
);
CREATE INDEX IF NOT EXISTS store_orders_customer_idx ON store_orders(customer_id,created_at DESC);
CREATE INDEX IF NOT EXISTS store_orders_status_idx ON store_orders(status,created_at DESC);

CREATE TABLE IF NOT EXISTS store_order_items (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  order_id BIGINT NOT NULL REFERENCES store_orders(id) ON DELETE RESTRICT,
  product_id BIGINT NOT NULL REFERENCES store_products(id) ON DELETE RESTRICT,
  variant_id BIGINT REFERENCES store_product_variants(id) ON DELETE RESTRICT,
  product_slug TEXT NOT NULL,
  sku TEXT NOT NULL,
  product_name TEXT NOT NULL,
  variant_label TEXT,
  quantity INTEGER NOT NULL CHECK (quantity > 0),
  unit_price_cents BIGINT NOT NULL CHECK (unit_price_cents >= 0),
  line_total_cents BIGINT NOT NULL CHECK (line_total_cents = unit_price_cents * quantity),
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS store_order_items_order_idx ON store_order_items(order_id);

CREATE TABLE IF NOT EXISTS store_payment_attempts (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  order_id BIGINT NOT NULL REFERENCES store_orders(id) ON DELETE RESTRICT,
  provider TEXT NOT NULL CHECK (provider IN ('payfast_sandbox','payfast_live')),
  merchant_payment_id TEXT NOT NULL UNIQUE,
  provider_payment_id TEXT,
  status TEXT NOT NULL DEFAULT 'created' CHECK (status IN ('created','pending','complete','failed','cancelled')),
  amount_cents BIGINT NOT NULL CHECK (amount_cents >= 0),
  currency CHAR(3) NOT NULL DEFAULT 'ZAR',
  raw_response JSONB,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS store_payment_attempts_order_idx ON store_payment_attempts(order_id);

CREATE TABLE IF NOT EXISTS store_payment_events (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  provider TEXT NOT NULL,
  event_key TEXT NOT NULL,
  merchant_payment_id TEXT,
  payload JSONB NOT NULL,
  validation_status TEXT NOT NULL CHECK (validation_status IN ('received','valid','rejected')),
  processed_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  UNIQUE(provider,event_key)
);

CREATE TABLE IF NOT EXISTS store_inventory_movements (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  variant_id BIGINT NOT NULL REFERENCES store_product_variants(id) ON DELETE RESTRICT,
  order_id BIGINT REFERENCES store_orders(id) ON DELETE RESTRICT,
  movement_type TEXT NOT NULL CHECK (movement_type IN ('receipt','reservation','sale','release','adjustment','refund')),
  quantity_delta INTEGER NOT NULL CHECK (quantity_delta <> 0),
  reason TEXT NOT NULL,
  created_by TEXT NOT NULL DEFAULT 'system',
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS store_inventory_movements_variant_idx ON store_inventory_movements(variant_id,created_at DESC);

CREATE TABLE IF NOT EXISTS store_reward_ledger (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  customer_id BIGINT NOT NULL REFERENCES store_customers(id) ON DELETE RESTRICT,
  order_id BIGINT REFERENCES store_orders(id) ON DELETE RESTRICT,
  entry_type TEXT NOT NULL CHECK (entry_type IN ('earn','redeem','reverse','adjustment')),
  amount_cents BIGINT NOT NULL CHECK (amount_cents <> 0),
  eligible_merchandise_cents BIGINT,
  idempotency_key TEXT NOT NULL UNIQUE,
  note TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS store_reward_ledger_customer_idx ON store_reward_ledger(customer_id,created_at DESC);

CREATE TABLE IF NOT EXISTS store_referral_partners (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  customer_id BIGINT NOT NULL UNIQUE REFERENCES store_customers(id) ON DELETE RESTRICT,
  referral_code TEXT NOT NULL UNIQUE,
  status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','suspended')),
  approved_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS store_referral_attributions (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  partner_id BIGINT NOT NULL REFERENCES store_referral_partners(id) ON DELETE RESTRICT,
  customer_id BIGINT NOT NULL UNIQUE REFERENCES store_customers(id) ON DELETE RESTRICT,
  referral_code TEXT NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS store_commission_ledger (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  partner_id BIGINT NOT NULL REFERENCES store_referral_partners(id) ON DELETE RESTRICT,
  order_id BIGINT NOT NULL REFERENCES store_orders(id) ON DELETE RESTRICT,
  entry_type TEXT NOT NULL CHECK (entry_type IN ('commission','reversal','adjustment','payout')),
  eligible_merchandise_cents BIGINT NOT NULL DEFAULT 0,
  amount_cents BIGINT NOT NULL CHECK (amount_cents <> 0),
  status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','paid','reversed')),
  idempotency_key TEXT NOT NULL UNIQUE,
  payout_reference TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS store_commission_partner_idx ON store_commission_ledger(partner_id,created_at DESC);
CREATE INDEX IF NOT EXISTS store_commission_order_idx ON store_commission_ledger(order_id);

CREATE TABLE IF NOT EXISTS store_audit_log (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  actor_type TEXT NOT NULL,
  actor_id TEXT,
  action TEXT NOT NULL,
  entity_type TEXT NOT NULL,
  entity_id TEXT,
  metadata JSONB NOT NULL DEFAULT '{}'::jsonb,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
