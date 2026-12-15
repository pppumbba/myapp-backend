CREATE TABLE "users" (
    "id" bigserial,
    "name" character varying(255) NOT NULL,
    "email" character varying(255) NOT NULL,
    "email_verified_at" timestamp(0) without time zone,
    "password" character varying(255) NOT NULL,
    "remember_token" character varying(100),
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone,
    "ui_size" character varying(2),
    "theme_mode" character varying(10),
    "theme_meta_id" bigint,
    "locale" character varying(10),
    "registry_number" character varying(10),
    "verified_name" character varying(255),
    "verified_at" timestamp(0) without time zone,
    "preferences" json,
    "is_platform_owner" boolean NOT NULL DEFAULT false,
    "avatar" character varying(80)
)
-- @@
CREATE TABLE "social_accounts" (
    "id" bigserial,
    "user_id" bigint NOT NULL,
    "provider" character varying(20) NOT NULL,
    "provider_id" character varying(191) NOT NULL,
    "email" character varying(255),
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "password_reset_tokens" (
    "email" character varying(255) NOT NULL,
    "token" character varying(255) NOT NULL,
    "created_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "personal_access_tokens" (
    "id" bigserial,
    "tokenable_type" character varying(255) NOT NULL,
    "tokenable_id" bigint NOT NULL,
    "name" text NOT NULL,
    "token" character varying(64) NOT NULL,
    "abilities" text,
    "last_used_at" timestamp(0) without time zone,
    "expires_at" timestamp(0) without time zone,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone,
    "customer_id" bigint
)
-- @@
CREATE TABLE "sessions" (
    "id" character varying(255) NOT NULL,
    "user_id" bigint,
    "ip_address" character varying(45),
    "user_agent" text,
    "payload" text NOT NULL,
    "last_activity" integer NOT NULL
)
-- @@
CREATE TABLE "cache" (
    "key" character varying(255) NOT NULL,
    "value" text NOT NULL,
    "expiration" bigint NOT NULL
)
-- @@
CREATE TABLE "cache_locks" (
    "key" character varying(255) NOT NULL,
    "owner" character varying(255) NOT NULL,
    "expiration" bigint NOT NULL
)
-- @@
CREATE TABLE "jobs" (
    "id" bigserial,
    "queue" character varying(255) NOT NULL,
    "payload" text NOT NULL,
    "attempts" smallint NOT NULL,
    "reserved_at" integer,
    "available_at" integer NOT NULL,
    "created_at" integer NOT NULL
)
-- @@
CREATE TABLE "job_batches" (
    "id" character varying(255) NOT NULL,
    "name" character varying(255) NOT NULL,
    "total_jobs" integer NOT NULL,
    "pending_jobs" integer NOT NULL,
    "failed_jobs" integer NOT NULL,
    "failed_job_ids" text NOT NULL,
    "options" text,
    "cancelled_at" integer,
    "created_at" integer NOT NULL,
    "finished_at" integer
)
-- @@
CREATE TABLE "failed_jobs" (
    "id" bigserial,
    "uuid" character varying(255) NOT NULL,
    "connection" character varying(255) NOT NULL,
    "queue" character varying(255) NOT NULL,
    "payload" text NOT NULL,
    "exception" text NOT NULL,
    "failed_at" timestamp(0) without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
)
-- @@
CREATE TABLE "migrations" (
    "id" serial,
    "migration" character varying(255) NOT NULL,
    "batch" integer NOT NULL
)
-- @@
CREATE TABLE "customers" (
    "id" bigserial,
    "code" character varying(40) NOT NULL,
    "name" character varying(255) NOT NULL,
    "schema_name" character varying(64) NOT NULL,
    "files_folder" character varying(255),
    "created_by" bigint,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "customer_users" (
    "id" bigserial,
    "customer_id" bigint NOT NULL,
    "user_id" bigint NOT NULL,
    "invite_id" bigint,
    "theme_meta_id" bigint,
    "joined_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "customer_invites" (
    "id" bigserial,
    "customer_id" bigint NOT NULL,
    "code" character varying(8) NOT NULL,
    "role_ids" json NOT NULL,
    "created_by" bigint,
    "expires_at" timestamp(0) without time zone,
    "max_uses" integer,
    "uses" integer NOT NULL DEFAULT 0,
    "revoked_at" timestamp(0) without time zone,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "api_webhooks" (
    "id" bigserial,
    "customer_id" bigint NOT NULL,
    "token_id" bigint NOT NULL,
    "url" character varying(2048) NOT NULL,
    "secret" text NOT NULL,
    "events" json NOT NULL,
    "meta_ids" json NOT NULL,
    "is_active" boolean NOT NULL DEFAULT true,
    "failure_count" integer NOT NULL DEFAULT 0,
    "last_delivered_at" timestamp(0) without time zone,
    "last_failed_at" timestamp(0) without time zone,
    "last_error" character varying(500),
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "customer_domains" (
    "id" bigserial,
    "domain" character varying(255) NOT NULL,
    "customer_id" bigint NOT NULL
)
-- @@
ALTER TABLE "api_webhooks" ADD CONSTRAINT "api_webhooks_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "cache" ADD CONSTRAINT "cache_pkey" PRIMARY KEY (key)
-- @@
ALTER TABLE "cache_locks" ADD CONSTRAINT "cache_locks_pkey" PRIMARY KEY (key)
-- @@
ALTER TABLE "customer_domains" ADD CONSTRAINT "customer_domains_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "customer_domains" ADD CONSTRAINT "customer_domains_domain_unique" UNIQUE (domain)
-- @@
ALTER TABLE "customer_invites" ADD CONSTRAINT "customer_invites_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "customer_invites" ADD CONSTRAINT "customer_invites_code_unique" UNIQUE (code)
-- @@
ALTER TABLE "customer_users" ADD CONSTRAINT "customer_users_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "customer_users" ADD CONSTRAINT "customer_users_customer_id_user_id_unique" UNIQUE (customer_id, user_id)
-- @@
ALTER TABLE "customers" ADD CONSTRAINT "customers_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "customers" ADD CONSTRAINT "customers_code_unique" UNIQUE (code)
-- @@
ALTER TABLE "customers" ADD CONSTRAINT "customers_schema_name_unique" UNIQUE (schema_name)
-- @@
ALTER TABLE "failed_jobs" ADD CONSTRAINT "failed_jobs_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "failed_jobs" ADD CONSTRAINT "failed_jobs_uuid_unique" UNIQUE (uuid)
-- @@
ALTER TABLE "job_batches" ADD CONSTRAINT "job_batches_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "jobs" ADD CONSTRAINT "jobs_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "migrations" ADD CONSTRAINT "migrations_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "password_reset_tokens" ADD CONSTRAINT "password_reset_tokens_pkey" PRIMARY KEY (email)
-- @@
ALTER TABLE "personal_access_tokens" ADD CONSTRAINT "personal_access_tokens_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "personal_access_tokens" ADD CONSTRAINT "personal_access_tokens_token_unique" UNIQUE (token)
-- @@
ALTER TABLE "sessions" ADD CONSTRAINT "sessions_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "social_accounts" ADD CONSTRAINT "social_accounts_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "social_accounts" ADD CONSTRAINT "social_accounts_provider_provider_id_unique" UNIQUE (provider, provider_id)
-- @@
ALTER TABLE "users" ADD CONSTRAINT "users_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "users" ADD CONSTRAINT "users_email_unique" UNIQUE (email)
-- @@
ALTER TABLE "users" ADD CONSTRAINT "users_registry_number_unique" UNIQUE (registry_number)
-- @@
CREATE INDEX cache_expiration_index ON cache USING btree (expiration)
-- @@
CREATE INDEX cache_locks_expiration_index ON cache_locks USING btree (expiration)
-- @@
CREATE INDEX api_webhooks_customer_id_index ON api_webhooks USING btree (customer_id)
-- @@
CREATE INDEX customer_domains_customer_id_index ON customer_domains USING btree (customer_id)
-- @@
CREATE INDEX customer_invites_customer_id_index ON customer_invites USING btree (customer_id)
-- @@
CREATE INDEX customer_users_customer_id_index ON customer_users USING btree (customer_id)
-- @@
CREATE INDEX customer_users_user_id_index ON customer_users USING btree (user_id)
-- @@
CREATE INDEX failed_jobs_connection_queue_failed_at_index ON failed_jobs USING btree (connection, queue, failed_at)
-- @@
CREATE INDEX jobs_queue_index ON jobs USING btree (queue)
-- @@
CREATE INDEX personal_access_tokens_tokenable_type_tokenable_id_index ON personal_access_tokens USING btree (tokenable_type, tokenable_id)
-- @@
CREATE INDEX personal_access_tokens_expires_at_index ON personal_access_tokens USING btree (expires_at)
-- @@
CREATE INDEX personal_access_tokens_customer_id_index ON personal_access_tokens USING btree (customer_id)
-- @@
CREATE INDEX sessions_user_id_index ON sessions USING btree (user_id)
-- @@
CREATE INDEX sessions_last_activity_index ON sessions USING btree (last_activity)
-- @@
ALTER TABLE "api_webhooks" ADD CONSTRAINT "api_webhooks_token_id_foreign" FOREIGN KEY (token_id) REFERENCES personal_access_tokens(id) ON DELETE CASCADE
-- @@
ALTER TABLE "social_accounts" ADD CONSTRAINT "social_accounts_user_id_foreign" FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000000_create_customers_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000001_create_customer_members_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000002_add_avatar_to_users_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000003_add_avatar_to_customer_users_views', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_15_000000_create_api_webhooks_table', 1)
