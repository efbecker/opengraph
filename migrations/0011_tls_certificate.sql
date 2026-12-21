-- OpenGraph 0011: HTTPS certificate sent in Admin → "Domínio & HTTPS".
-- Kept in the database so that a reinstall pointing to the same database (and the
-- same APP_KEY) gets HTTPS back on its own. The private key is encrypted with APP_KEY.
--   state 'pending': uploaded and validated, waiting for the root agent to apply it;
--   state 'active':  applied to Apache (at most one row).

SET client_min_messages = warning;

CREATE TABLE IF NOT EXISTS tls_certificates (
    id                bigserial   PRIMARY KEY,
    state             text        NOT NULL CHECK (state IN ('pending', 'active')),
    domain            text        NOT NULL,
    fullchain_pem     text        NOT NULL,
    key_enc           text        NOT NULL,
    fingerprint       text        NOT NULL,
    info              jsonb       NOT NULL DEFAULT '{}'::jsonb,
    request_id        text,
    remove_request_id text,
    uploaded_by       bigint      REFERENCES users(id) ON DELETE SET NULL,
    uploaded_by_email text,
    created_at        timestamptz NOT NULL DEFAULT now(),
    applied_at        timestamptz
);
CREATE UNIQUE INDEX IF NOT EXISTS tls_certificates_one_per_state ON tls_certificates (state);
