CREATE TABLE "autonumbers" (
    "id" bigserial,
    "table_name" character varying(64) NOT NULL,
    "column_name" character varying(64) NOT NULL,
    "prefix" character varying(100) NOT NULL DEFAULT ''::character varying,
    "suffix" character varying(100) NOT NULL DEFAULT ''::character varying,
    "last_value" bigint NOT NULL DEFAULT '0'::bigint,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "chat_members" (
    "id" bigserial,
    "chat_id" bigint NOT NULL,
    "user_id" bigint NOT NULL,
    "last_read_message_id" bigint NOT NULL DEFAULT '0'::bigint,
    "typing_at" timestamp(0) without time zone,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "chat_messages" (
    "id" bigserial,
    "chat_id" bigint NOT NULL,
    "user_id" bigint,
    "kind" character varying(10) NOT NULL DEFAULT 'text'::character varying,
    "body" text NOT NULL,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone,
    "data" json
)
-- @@
CREATE TABLE "chats" (
    "id" bigserial,
    "type" character varying(10) NOT NULL,
    "name" character varying(255),
    "direct_key" character varying(41),
    "created_by" bigint,
    "last_message_at" timestamp(0) without time zone,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "config" (
    "id" bigserial,
    "code" character varying(191) NOT NULL,
    "description" character varying(255),
    "value_type" character varying(20) NOT NULL DEFAULT 'string'::character varying,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "config_user_value" (
    "id" bigserial,
    "config_id" bigint NOT NULL,
    "user_id" bigint,
    "value" text,
    "customer_id" bigint,
    "config_value_id" bigint,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "config_value" (
    "id" bigserial,
    "config_id" bigint NOT NULL,
    "value" character varying(255) NOT NULL,
    "description" character varying(255),
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "content_map" (
    "id" bigserial,
    "content_id" bigint NOT NULL,
    "record_id" bigint NOT NULL,
    "workflow_meta_id" bigint NOT NULL,
    "param_id" bigint NOT NULL,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "contents" (
    "id" bigserial,
    "physical_path" character varying(500) NOT NULL,
    "file_name" character varying(255) NOT NULL,
    "file_extension" character varying(20),
    "file_size" bigint NOT NULL DEFAULT '0'::bigint,
    "description" text,
    "type_id" bigint,
    "is_public" boolean NOT NULL DEFAULT false,
    "created_by" bigint,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "languages" (
    "id" bigserial,
    "code" character varying(10) NOT NULL,
    "name" character varying(100) NOT NULL,
    "is_source" boolean NOT NULL DEFAULT false,
    "is_default" boolean NOT NULL DEFAULT false,
    "is_active" boolean NOT NULL DEFAULT true,
    "order_number" integer NOT NULL DEFAULT 0,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "meta_actions" (
    "id" bigserial,
    "grid_meta_id" bigint NOT NULL,
    "action" character varying(20) NOT NULL,
    "label" character varying(255) NOT NULL,
    "icon_cls" character varying(255),
    "form_meta_id" bigint,
    "get_meta_id" bigint,
    "needs_row" boolean NOT NULL DEFAULT false,
    "show_in_row" boolean NOT NULL DEFAULT false,
    "order_number" integer NOT NULL DEFAULT 1,
    "json_config" json,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone,
    "show_in_toolbar" boolean NOT NULL DEFAULT true
)
-- @@
CREATE TABLE "meta_calendars" (
    "id" bigserial,
    "meta_id" bigint NOT NULL,
    "start_field" character varying(64),
    "end_field" character varying(64),
    "duration_field" character varying(64),
    "title_field" character varying(64),
    "color_field" character varying(64),
    "colors" json,
    "legend_field" character varying(64),
    "group_field" character varying(64),
    "item_label" character varying(100),
    "default_view" character varying(8),
    "day_start" smallint,
    "day_end" smallint,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "meta_meta_map" (
    "id" bigserial,
    "src_meta_id" bigint NOT NULL,
    "trg_meta_id" bigint NOT NULL,
    "src_path" character varying(255),
    "trg_path" character varying(255),
    "src_param_id" bigint,
    "trg_param_id" bigint,
    "type" character varying(30) NOT NULL,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "meta_notification_map" (
    "id" bigserial,
    "notification_id" bigint NOT NULL,
    "meta_id" bigint,
    "status_id" bigint,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "meta_params" (
    "id" bigserial,
    "order_number" integer NOT NULL,
    "field_path" character varying(255) NOT NULL,
    "param_name" character varying(255) NOT NULL,
    "column_path" character varying(255),
    "label_name" character varying(255),
    "data_type" character varying(255) NOT NULL,
    "data_mask" character varying(255),
    "render_type" character varying(255),
    "icon_cls" character varying(255),
    "main_meta_id" bigint NOT NULL,
    "ref_meta_id" bigint,
    "is_primary" boolean NOT NULL DEFAULT false,
    "is_show" boolean NOT NULL DEFAULT true,
    "is_required" boolean NOT NULL DEFAULT false,
    "is_criteria" boolean NOT NULL DEFAULT false,
    "is_unique" boolean NOT NULL DEFAULT false,
    "is_merge" boolean NOT NULL DEFAULT false,
    "is_select" boolean NOT NULL DEFAULT false,
    "is_mandatory_criteria" boolean NOT NULL DEFAULT false,
    "default_value" character varying(255),
    "min_value" character varying(255),
    "max_value" character varying(255),
    "column_width" character varying(255),
    "expression_string" text,
    "json_config" json,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone,
    "parent_id" bigint,
    "widget_position" character varying(10),
    "display_field" character varying(255),
    "value_field" character varying(255),
    "is_label" boolean NOT NULL DEFAULT false,
    "is_parent" boolean NOT NULL DEFAULT false,
    "group_type" character varying(20)
)
-- @@
CREATE TABLE "meta_permissions" (
    "id" bigserial,
    "meta_id" bigint NOT NULL,
    "role_id" bigint NOT NULL,
    "can_view" boolean NOT NULL DEFAULT true,
    "can_create" boolean NOT NULL DEFAULT false,
    "can_edit" boolean NOT NULL DEFAULT false,
    "can_delete" boolean NOT NULL DEFAULT false
)
-- @@
CREATE TABLE "meta_process_behaviour" (
    "id" bigserial,
    "workflow_id" bigint NOT NULL,
    "source_path" character varying(255) NOT NULL,
    "target_path" character varying(255) NOT NULL,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "meta_process_transition" (
    "id" bigserial,
    "main_process_id" bigint NOT NULL,
    "source_id" bigint,
    "target_id" bigint NOT NULL,
    "criteria" json,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "meta_process_workflow" (
    "id" bigserial,
    "main_process_id" bigint NOT NULL,
    "process_id" bigint NOT NULL,
    "order_number" integer NOT NULL DEFAULT 0,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone,
    "pos_x" integer,
    "pos_y" integer
)
-- @@
CREATE TABLE "meta_schedules" (
    "id" bigserial,
    "schedule_id" bigint NOT NULL,
    "process_id" bigint NOT NULL,
    "view_id" bigint NOT NULL,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "meta_shares" (
    "id" bigserial,
    "meta_id" bigint NOT NULL,
    "user_id" bigint NOT NULL,
    "shared_by" bigint,
    "created_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "meta_stars" (
    "user_id" bigint NOT NULL,
    "meta_id" bigint NOT NULL,
    "created_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "meta_structures" (
    "id" bigserial,
    "meta_id" bigint NOT NULL,
    "table_name" character varying(255) NOT NULL,
    "columns" json NOT NULL,
    "applied_at" timestamp(0) without time zone,
    "applied_by" bigint,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "meta_tag_map" (
    "id" bigserial,
    "meta_id" bigint NOT NULL,
    "tag_id" bigint NOT NULL,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "meta_types" (
    "id" bigserial,
    "code" character varying(255) NOT NULL,
    "name" character varying(255) NOT NULL,
    "is_active" boolean NOT NULL DEFAULT true,
    "description" text
)
-- @@
CREATE TABLE "meta_versions" (
    "id" bigserial,
    "meta_id" bigint NOT NULL,
    "version_no" integer NOT NULL,
    "code" character varying(255) NOT NULL,
    "name" character varying(255) NOT NULL,
    "note" character varying(255),
    "snapshot" text NOT NULL,
    "hash" character varying(64) NOT NULL,
    "created_by" bigint,
    "created_at" timestamp(0) without time zone,
    "is_auto" boolean NOT NULL DEFAULT false
)
-- @@
CREATE TABLE "meta_views" (
    "user_id" bigint NOT NULL,
    "meta_id" bigint NOT NULL,
    "viewed_at" timestamp(0) without time zone NOT NULL
)
-- @@
CREATE TABLE "metas" (
    "id" bigserial,
    "code" character varying(255) NOT NULL,
    "name" character varying(255) NOT NULL,
    "label_name" character varying(255),
    "is_active" boolean NOT NULL DEFAULT true,
    "created_by" bigint,
    "updated_by" bigint,
    "ref_meta_id" bigint,
    "description" text,
    "table_name" character varying(191),
    "query_string" text,
    "json_config" json,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone,
    "type_id" bigint,
    "widget_id" bigint,
    "is_open" boolean NOT NULL DEFAULT false,
    "load_expression_string" text,
    "event_expression_string" text,
    "before_save_expression_string" text,
    "after_save_expression_string" text,
    "var_fnc_expression_string" text,
    "service_url" character varying(2048),
    "service_headers" text,
    "service_query" text,
    "service_list_path" character varying(255),
    "service_total_path" character varying(255),
    "service_record_path" character varying(255),
    "service_update_method" character varying(10),
    "service_list_body" text,
    "is_log" boolean NOT NULL DEFAULT false,
    "is_public" boolean NOT NULL DEFAULT false,
    "image_path" character varying(255),
    "cover_path" character varying(255),
    "background_path" character varying(255)
)
-- @@
CREATE TABLE "patch_installs" (
    "id" bigserial,
    "patch_code" character varying(100),
    "patch_name" character varying(255) NOT NULL,
    "description" text,
    "hash" character varying(64) NOT NULL,
    "source" character varying(255),
    "released_at" timestamp(0) without time zone,
    "existing" character varying(10) NOT NULL,
    "result" json NOT NULL,
    "package" text NOT NULL,
    "installed_by" bigint,
    "installed_at" timestamp(0) without time zone,
    "rolled_back_at" timestamp(0) without time zone,
    "rolled_back_by" bigint
)
-- @@
CREATE TABLE "patch_metas" (
    "id" bigserial,
    "patch_id" bigint NOT NULL,
    "meta_id" bigint NOT NULL
)
-- @@
CREATE TABLE "patches" (
    "id" bigserial,
    "code" character varying(100) NOT NULL,
    "name" character varying(255) NOT NULL,
    "description" text,
    "with_used" boolean NOT NULL DEFAULT false,
    "status" character varying(10) NOT NULL DEFAULT 'draft'::character varying,
    "package" text,
    "hash" character varying(64),
    "released_at" timestamp(0) without time zone,
    "released_by" bigint,
    "created_by" bigint,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone,
    "data_tables" json
)
-- @@
CREATE TABLE "record_log" (
    "id" bigserial,
    "meta_id" bigint,
    "table_name" character varying(64) NOT NULL,
    "record_id" bigint NOT NULL,
    "action" character varying(10) NOT NULL,
    "changes" json,
    "snapshot" json,
    "user_id" bigint,
    "source" character varying(20) NOT NULL DEFAULT 'form'::character varying,
    "batch_id" uuid,
    "created_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "role_log" (
    "id" bigserial,
    "role_id" bigint NOT NULL,
    "action" character varying(10) NOT NULL,
    "changes" json NOT NULL,
    "user_id" bigint,
    "created_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "roles" (
    "id" bigserial,
    "code" character varying(255) NOT NULL,
    "name" character varying(255) NOT NULL,
    "description" text,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone,
    "features" json
)
-- @@
CREATE TABLE "schedules" (
    "id" bigserial,
    "code" character varying(255) NOT NULL,
    "name" character varying(255) NOT NULL,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "session_values" (
    "id" bigserial,
    "path" character varying(100) NOT NULL,
    "query" text NOT NULL,
    "param" character varying(100),
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "site_domains" (
    "id" bigserial,
    "site_meta_id" bigint NOT NULL,
    "host" character varying(190) NOT NULL,
    "is_primary" boolean NOT NULL DEFAULT false,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "site_releases" (
    "id" bigserial,
    "site_meta_id" bigint NOT NULL,
    "param_id" bigint,
    "page_meta_id" bigint,
    "path" character varying(255),
    "snapshot" json,
    "hash" character varying(40),
    "checks" json,
    "note" text,
    "restored_from_id" bigint,
    "publish_at" timestamp(0) without time zone NOT NULL,
    "published_by" bigint,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "site_visits" (
    "id" bigserial,
    "site_meta_id" bigint NOT NULL,
    "path" character varying(255) NOT NULL,
    "day" date NOT NULL,
    "views" integer NOT NULL DEFAULT 0
)
-- @@
CREATE TABLE "sms_messages" (
    "id" bigserial,
    "to_number" character varying(32) NOT NULL,
    "body" text NOT NULL,
    "status" character varying(16) NOT NULL DEFAULT 'queued'::character varying,
    "send_before" timestamp(0) without time zone,
    "attempts" smallint NOT NULL DEFAULT '0'::smallint,
    "provider" character varying(32),
    "provider_id" character varying(255),
    "error" text,
    "source" character varying(64),
    "record_table" character varying(64),
    "record_id" bigint,
    "sent_at" timestamp(0) without time zone,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "tags" (
    "id" bigserial,
    "name" character varying(50) NOT NULL,
    "color" character varying(20),
    "created_by" bigint,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "translations" (
    "id" bigserial,
    "meta_id" bigint NOT NULL,
    "table_name" character varying(64) NOT NULL,
    "row_id" bigint NOT NULL,
    "field" character varying(64) NOT NULL,
    "locale" character varying(10) NOT NULL,
    "value" text NOT NULL,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "user_notifications" (
    "id" bigserial,
    "user_id" bigint NOT NULL,
    "type" character varying(20) NOT NULL DEFAULT 'info'::character varying,
    "title" character varying(255) NOT NULL,
    "body" text,
    "link" character varying(255),
    "read_at" timestamp(0) without time zone,
    "created_at" timestamp(0) without time zone,
    "notification_meta_id" bigint,
    "email_status" character varying(10),
    "email_error" character varying(255),
    "emailed_at" timestamp(0) without time zone
)
-- @@
CREATE TABLE "user_roles" (
    "user_id" bigint NOT NULL,
    "role_id" bigint NOT NULL
)
-- @@
CREATE TABLE "wfm_status" (
    "id" bigserial,
    "code" character varying(255) NOT NULL,
    "name" character varying(255) NOT NULL,
    "workflow_meta_id" bigint NOT NULL,
    "color" character varying(255),
    "meta_id" bigint,
    "label_name" character varying(255)
)
-- @@
CREATE TABLE "wfm_status_log" (
    "id" bigserial,
    "workflow_meta_id" bigint NOT NULL,
    "record_id" bigint NOT NULL,
    "status_id" bigint NOT NULL,
    "created_by" bigint,
    "created_at" timestamp(0) without time zone,
    "prev_status_id" bigint,
    "time_spent" bigint
)
-- @@
CREATE TABLE "wfm_status_permissions" (
    "id" bigserial,
    "status_id" bigint NOT NULL,
    "role_id" bigint NOT NULL,
    "can_enter" boolean NOT NULL DEFAULT false,
    "can_see" boolean NOT NULL DEFAULT false
)
-- @@
CREATE TABLE "wfm_transition" (
    "id" bigserial,
    "prev_status_id" bigint,
    "next_status_id" bigint NOT NULL,
    "criteria" text,
    "prev_id" bigint,
    "next_id" bigint,
    "source_id" bigint,
    "is_transition" boolean NOT NULL DEFAULT true,
    "workflow_meta_id" bigint NOT NULL
)
-- @@
CREATE TABLE "widgets" (
    "id" bigserial,
    "code" character varying(255) NOT NULL,
    "name" character varying(255) NOT NULL,
    "category" character varying(255) NOT NULL DEFAULT 'Content'::character varying,
    "renderer" character varying(50) NOT NULL,
    "icon" character varying(255),
    "description" text,
    "props" json,
    "is_active" boolean NOT NULL DEFAULT true,
    "order_number" integer NOT NULL DEFAULT 0,
    "created_at" timestamp(0) without time zone,
    "updated_at" timestamp(0) without time zone,
    "template_meta_id" bigint
)
-- @@
ALTER TABLE "autonumbers" ADD CONSTRAINT "autonumbers_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "autonumbers" ADD CONSTRAINT "autonumbers_table_name_column_name_prefix_suffix_unique" UNIQUE (table_name, column_name, prefix, suffix)
-- @@
ALTER TABLE "chat_members" ADD CONSTRAINT "chat_members_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "chat_members" ADD CONSTRAINT "chat_members_chat_id_user_id_unique" UNIQUE (chat_id, user_id)
-- @@
ALTER TABLE "chat_messages" ADD CONSTRAINT "chat_messages_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "chats" ADD CONSTRAINT "chats_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "chats" ADD CONSTRAINT "chats_direct_key_unique" UNIQUE (direct_key)
-- @@
ALTER TABLE "config" ADD CONSTRAINT "config_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "config" ADD CONSTRAINT "config_code_unique" UNIQUE (code)
-- @@
ALTER TABLE "config_user_value" ADD CONSTRAINT "config_user_value_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "config_value" ADD CONSTRAINT "config_value_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "content_map" ADD CONSTRAINT "content_map_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "content_map" ADD CONSTRAINT "content_map_content_id_record_id_param_id_unique" UNIQUE (content_id, record_id, param_id)
-- @@
ALTER TABLE "contents" ADD CONSTRAINT "contents_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "languages" ADD CONSTRAINT "languages_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "languages" ADD CONSTRAINT "languages_code_unique" UNIQUE (code)
-- @@
ALTER TABLE "meta_actions" ADD CONSTRAINT "meta_actions_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "meta_calendars" ADD CONSTRAINT "meta_calendars_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "meta_calendars" ADD CONSTRAINT "meta_calendars_meta_id_unique" UNIQUE (meta_id)
-- @@
ALTER TABLE "meta_meta_map" ADD CONSTRAINT "meta_meta_map_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "meta_notification_map" ADD CONSTRAINT "meta_notification_map_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "meta_notification_map" ADD CONSTRAINT "meta_notification_map_notification_id_unique" UNIQUE (notification_id)
-- @@
ALTER TABLE "meta_params" ADD CONSTRAINT "meta_params_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "meta_permissions" ADD CONSTRAINT "meta_permissions_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "meta_permissions" ADD CONSTRAINT "meta_permissions_meta_id_role_id_unique" UNIQUE (meta_id, role_id)
-- @@
ALTER TABLE "meta_process_behaviour" ADD CONSTRAINT "meta_process_behaviour_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "meta_process_transition" ADD CONSTRAINT "meta_process_transition_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "meta_process_workflow" ADD CONSTRAINT "meta_process_workflow_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "meta_schedules" ADD CONSTRAINT "meta_schedules_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "meta_shares" ADD CONSTRAINT "meta_shares_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "meta_shares" ADD CONSTRAINT "meta_shares_meta_id_user_id_unique" UNIQUE (meta_id, user_id)
-- @@
ALTER TABLE "meta_stars" ADD CONSTRAINT "meta_stars_pkey" PRIMARY KEY (user_id, meta_id)
-- @@
ALTER TABLE "meta_structures" ADD CONSTRAINT "meta_structures_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "meta_structures" ADD CONSTRAINT "meta_structures_meta_id_unique" UNIQUE (meta_id)
-- @@
ALTER TABLE "meta_structures" ADD CONSTRAINT "meta_structures_table_name_unique" UNIQUE (table_name)
-- @@
ALTER TABLE "meta_tag_map" ADD CONSTRAINT "meta_tag_map_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "meta_tag_map" ADD CONSTRAINT "meta_tag_map_meta_id_tag_id_unique" UNIQUE (meta_id, tag_id)
-- @@
ALTER TABLE "meta_types" ADD CONSTRAINT "meta_types_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "meta_types" ADD CONSTRAINT "meta_types_code_unique" UNIQUE (code)
-- @@
ALTER TABLE "meta_versions" ADD CONSTRAINT "meta_versions_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "meta_versions" ADD CONSTRAINT "meta_versions_meta_id_version_no_unique" UNIQUE (meta_id, version_no)
-- @@
ALTER TABLE "meta_views" ADD CONSTRAINT "meta_views_pkey" PRIMARY KEY (user_id, meta_id)
-- @@
ALTER TABLE "metas" ADD CONSTRAINT "metas_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "metas" ADD CONSTRAINT "metas_code_unique" UNIQUE (code)
-- @@
ALTER TABLE "patch_installs" ADD CONSTRAINT "patch_installs_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "patch_metas" ADD CONSTRAINT "patch_metas_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "patch_metas" ADD CONSTRAINT "patch_metas_patch_id_meta_id_unique" UNIQUE (patch_id, meta_id)
-- @@
ALTER TABLE "patches" ADD CONSTRAINT "patches_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "patches" ADD CONSTRAINT "patches_code_unique" UNIQUE (code)
-- @@
ALTER TABLE "record_log" ADD CONSTRAINT "record_log_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "role_log" ADD CONSTRAINT "role_log_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "roles" ADD CONSTRAINT "roles_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "roles" ADD CONSTRAINT "roles_code_unique" UNIQUE (code)
-- @@
ALTER TABLE "schedules" ADD CONSTRAINT "schedules_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "schedules" ADD CONSTRAINT "schedules_code_unique" UNIQUE (code)
-- @@
ALTER TABLE "session_values" ADD CONSTRAINT "session_values_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "session_values" ADD CONSTRAINT "session_values_path_unique" UNIQUE (path)
-- @@
ALTER TABLE "site_domains" ADD CONSTRAINT "site_domains_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "site_domains" ADD CONSTRAINT "site_domains_host_unique" UNIQUE (host)
-- @@
ALTER TABLE "site_releases" ADD CONSTRAINT "site_releases_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "site_visits" ADD CONSTRAINT "site_visits_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "site_visits" ADD CONSTRAINT "site_visits_site_meta_id_path_day_unique" UNIQUE (site_meta_id, path, day)
-- @@
ALTER TABLE "sms_messages" ADD CONSTRAINT "sms_messages_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "tags" ADD CONSTRAINT "tags_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "tags" ADD CONSTRAINT "tags_name_unique" UNIQUE (name)
-- @@
ALTER TABLE "translations" ADD CONSTRAINT "translations_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "translations" ADD CONSTRAINT "translations_table_name_row_id_field_locale_unique" UNIQUE (table_name, row_id, field, locale)
-- @@
ALTER TABLE "user_notifications" ADD CONSTRAINT "user_notifications_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "user_roles" ADD CONSTRAINT "user_roles_pkey" PRIMARY KEY (user_id, role_id)
-- @@
ALTER TABLE "wfm_status" ADD CONSTRAINT "wfm_status_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "wfm_status" ADD CONSTRAINT "wfm_status_workflow_meta_id_code_unique" UNIQUE (workflow_meta_id, code)
-- @@
ALTER TABLE "wfm_status_log" ADD CONSTRAINT "wfm_status_log_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "wfm_status_permissions" ADD CONSTRAINT "wfm_status_permissions_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "wfm_status_permissions" ADD CONSTRAINT "wfm_status_permissions_status_id_role_id_unique" UNIQUE (status_id, role_id)
-- @@
ALTER TABLE "wfm_transition" ADD CONSTRAINT "wfm_transition_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "widgets" ADD CONSTRAINT "widgets_pkey" PRIMARY KEY (id)
-- @@
ALTER TABLE "widgets" ADD CONSTRAINT "widgets_code_unique" UNIQUE (code)
-- @@
CREATE INDEX chat_members_user_id_index ON chat_members USING btree (user_id)
-- @@
CREATE INDEX chat_messages_chat_id_id_index ON chat_messages USING btree (chat_id, id)
-- @@
CREATE INDEX chats_last_message_at_index ON chats USING btree (last_message_at)
-- @@
CREATE INDEX config_user_value_user_id_index ON config_user_value USING btree (user_id)
-- @@
CREATE INDEX config_user_value_customer_id_index ON config_user_value USING btree (customer_id)
-- @@
CREATE INDEX content_map_workflow_meta_id_record_id_index ON content_map USING btree (workflow_meta_id, record_id)
-- @@
CREATE INDEX content_map_param_id_record_id_index ON content_map USING btree (param_id, record_id)
-- @@
CREATE INDEX contents_type_id_index ON contents USING btree (type_id)
-- @@
CREATE INDEX meta_actions_grid_meta_id_order_number_index ON meta_actions USING btree (grid_meta_id, order_number)
-- @@
CREATE INDEX meta_meta_map_src_meta_id_src_param_id_type_index ON meta_meta_map USING btree (src_meta_id, src_param_id, type)
-- @@
CREATE INDEX meta_params_main_meta_id_parent_id_order_number_index ON meta_params USING btree (main_meta_id, parent_id, order_number)
-- @@
CREATE INDEX meta_shares_user_id_index ON meta_shares USING btree (user_id)
-- @@
CREATE INDEX meta_versions_meta_id_index ON meta_versions USING btree (meta_id)
-- @@
CREATE INDEX meta_versions_meta_id_hash_index ON meta_versions USING btree (meta_id, hash)
-- @@
CREATE INDEX meta_views_user_id_viewed_at_index ON meta_views USING btree (user_id, viewed_at)
-- @@
CREATE INDEX metas_table_name_index ON metas USING btree (table_name)
-- @@
CREATE INDEX patch_installs_hash_index ON patch_installs USING btree (hash)
-- @@
CREATE INDEX record_log_table_name_record_id_id_index ON record_log USING btree (table_name, record_id, id)
-- @@
CREATE INDEX record_log_meta_id_created_at_index ON record_log USING btree (meta_id, created_at)
-- @@
CREATE INDEX record_log_batch_id_index ON record_log USING btree (batch_id)
-- @@
CREATE INDEX role_log_role_id_id_index ON role_log USING btree (role_id, id)
-- @@
CREATE INDEX site_releases_param_id_publish_at_index ON site_releases USING btree (param_id, publish_at)
-- @@
CREATE INDEX site_releases_publish_at_index ON site_releases USING btree (publish_at)
-- @@
CREATE INDEX site_visits_site_meta_id_day_index ON site_visits USING btree (site_meta_id, day)
-- @@
CREATE INDEX sms_messages_record_table_record_id_index ON sms_messages USING btree (record_table, record_id)
-- @@
CREATE INDEX sms_messages_status_index ON sms_messages USING btree (status)
-- @@
CREATE INDEX translations_meta_id_locale_index ON translations USING btree (meta_id, locale)
-- @@
CREATE INDEX user_notifications_user_id_read_at_index ON user_notifications USING btree (user_id, read_at)
-- @@
CREATE INDEX wfm_status_log_workflow_meta_id_record_id_index ON wfm_status_log USING btree (workflow_meta_id, record_id)
-- @@
ALTER TABLE "chat_members" ADD CONSTRAINT "chat_members_chat_id_foreign" FOREIGN KEY (chat_id) REFERENCES chats(id) ON DELETE CASCADE
-- @@
ALTER TABLE "chat_messages" ADD CONSTRAINT "chat_messages_chat_id_foreign" FOREIGN KEY (chat_id) REFERENCES chats(id) ON DELETE CASCADE
-- @@
ALTER TABLE "config_user_value" ADD CONSTRAINT "config_user_value_config_id_foreign" FOREIGN KEY (config_id) REFERENCES config(id) ON DELETE CASCADE
-- @@
ALTER TABLE "config_user_value" ADD CONSTRAINT "config_user_value_config_value_id_foreign" FOREIGN KEY (config_value_id) REFERENCES config_value(id) ON DELETE SET NULL
-- @@
ALTER TABLE "config_value" ADD CONSTRAINT "config_value_config_id_foreign" FOREIGN KEY (config_id) REFERENCES config(id) ON DELETE CASCADE
-- @@
ALTER TABLE "content_map" ADD CONSTRAINT "content_map_content_id_foreign" FOREIGN KEY (content_id) REFERENCES contents(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_actions" ADD CONSTRAINT "meta_actions_form_meta_id_foreign" FOREIGN KEY (form_meta_id) REFERENCES metas(id) ON DELETE SET NULL
-- @@
ALTER TABLE "meta_actions" ADD CONSTRAINT "meta_actions_get_meta_id_foreign" FOREIGN KEY (get_meta_id) REFERENCES metas(id) ON DELETE SET NULL
-- @@
ALTER TABLE "meta_actions" ADD CONSTRAINT "meta_actions_grid_meta_id_foreign" FOREIGN KEY (grid_meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_calendars" ADD CONSTRAINT "meta_calendars_meta_id_foreign" FOREIGN KEY (meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_meta_map" ADD CONSTRAINT "meta_meta_map_src_meta_id_foreign" FOREIGN KEY (src_meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_meta_map" ADD CONSTRAINT "meta_meta_map_src_param_id_foreign" FOREIGN KEY (src_param_id) REFERENCES meta_params(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_meta_map" ADD CONSTRAINT "meta_meta_map_trg_meta_id_foreign" FOREIGN KEY (trg_meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_meta_map" ADD CONSTRAINT "meta_meta_map_trg_param_id_foreign" FOREIGN KEY (trg_param_id) REFERENCES meta_params(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_notification_map" ADD CONSTRAINT "meta_notification_map_meta_id_foreign" FOREIGN KEY (meta_id) REFERENCES metas(id) ON DELETE SET NULL
-- @@
ALTER TABLE "meta_notification_map" ADD CONSTRAINT "meta_notification_map_notification_id_foreign" FOREIGN KEY (notification_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_notification_map" ADD CONSTRAINT "meta_notification_map_status_id_foreign" FOREIGN KEY (status_id) REFERENCES wfm_status(id) ON DELETE SET NULL
-- @@
ALTER TABLE "meta_params" ADD CONSTRAINT "meta_params_main_meta_id_foreign" FOREIGN KEY (main_meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_params" ADD CONSTRAINT "meta_params_parent_id_foreign" FOREIGN KEY (parent_id) REFERENCES meta_params(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_params" ADD CONSTRAINT "meta_params_ref_meta_id_foreign" FOREIGN KEY (ref_meta_id) REFERENCES metas(id) ON DELETE SET NULL
-- @@
ALTER TABLE "meta_permissions" ADD CONSTRAINT "meta_permissions_meta_id_foreign" FOREIGN KEY (meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_permissions" ADD CONSTRAINT "meta_permissions_role_id_foreign" FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_process_behaviour" ADD CONSTRAINT "meta_process_behaviour_workflow_id_foreign" FOREIGN KEY (workflow_id) REFERENCES meta_process_workflow(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_process_transition" ADD CONSTRAINT "meta_process_transition_main_process_id_foreign" FOREIGN KEY (main_process_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_process_transition" ADD CONSTRAINT "meta_process_transition_source_id_foreign" FOREIGN KEY (source_id) REFERENCES meta_process_workflow(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_process_transition" ADD CONSTRAINT "meta_process_transition_target_id_foreign" FOREIGN KEY (target_id) REFERENCES meta_process_workflow(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_process_workflow" ADD CONSTRAINT "meta_process_workflow_main_process_id_foreign" FOREIGN KEY (main_process_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_process_workflow" ADD CONSTRAINT "meta_process_workflow_process_id_foreign" FOREIGN KEY (process_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_schedules" ADD CONSTRAINT "meta_schedules_process_id_foreign" FOREIGN KEY (process_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_schedules" ADD CONSTRAINT "meta_schedules_schedule_id_foreign" FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_schedules" ADD CONSTRAINT "meta_schedules_view_id_foreign" FOREIGN KEY (view_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_shares" ADD CONSTRAINT "meta_shares_meta_id_foreign" FOREIGN KEY (meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_stars" ADD CONSTRAINT "meta_stars_meta_id_foreign" FOREIGN KEY (meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_structures" ADD CONSTRAINT "meta_structures_meta_id_foreign" FOREIGN KEY (meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_tag_map" ADD CONSTRAINT "meta_tag_map_meta_id_foreign" FOREIGN KEY (meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_tag_map" ADD CONSTRAINT "meta_tag_map_tag_id_foreign" FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE
-- @@
ALTER TABLE "meta_views" ADD CONSTRAINT "meta_views_meta_id_foreign" FOREIGN KEY (meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "metas" ADD CONSTRAINT "metas_ref_meta_id_foreign" FOREIGN KEY (ref_meta_id) REFERENCES metas(id) ON DELETE SET NULL
-- @@
ALTER TABLE "metas" ADD CONSTRAINT "metas_type_id_foreign" FOREIGN KEY (type_id) REFERENCES meta_types(id)
-- @@
ALTER TABLE "metas" ADD CONSTRAINT "metas_widget_id_foreign" FOREIGN KEY (widget_id) REFERENCES widgets(id) ON DELETE SET NULL
-- @@
ALTER TABLE "patch_metas" ADD CONSTRAINT "patch_metas_meta_id_foreign" FOREIGN KEY (meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "patch_metas" ADD CONSTRAINT "patch_metas_patch_id_foreign" FOREIGN KEY (patch_id) REFERENCES patches(id) ON DELETE CASCADE
-- @@
ALTER TABLE "record_log" ADD CONSTRAINT "record_log_meta_id_foreign" FOREIGN KEY (meta_id) REFERENCES metas(id) ON DELETE SET NULL
-- @@
ALTER TABLE "role_log" ADD CONSTRAINT "role_log_role_id_foreign" FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
-- @@
ALTER TABLE "site_domains" ADD CONSTRAINT "site_domains_site_meta_id_foreign" FOREIGN KEY (site_meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "site_releases" ADD CONSTRAINT "site_releases_page_meta_id_foreign" FOREIGN KEY (page_meta_id) REFERENCES metas(id) ON DELETE SET NULL
-- @@
ALTER TABLE "site_releases" ADD CONSTRAINT "site_releases_param_id_foreign" FOREIGN KEY (param_id) REFERENCES meta_params(id) ON DELETE SET NULL
-- @@
ALTER TABLE "site_releases" ADD CONSTRAINT "site_releases_restored_from_id_foreign" FOREIGN KEY (restored_from_id) REFERENCES site_releases(id) ON DELETE SET NULL
-- @@
ALTER TABLE "site_releases" ADD CONSTRAINT "site_releases_site_meta_id_foreign" FOREIGN KEY (site_meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "site_visits" ADD CONSTRAINT "site_visits_site_meta_id_foreign" FOREIGN KEY (site_meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "translations" ADD CONSTRAINT "translations_meta_id_foreign" FOREIGN KEY (meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "user_notifications" ADD CONSTRAINT "user_notifications_notification_meta_id_foreign" FOREIGN KEY (notification_meta_id) REFERENCES metas(id) ON DELETE SET NULL
-- @@
ALTER TABLE "user_roles" ADD CONSTRAINT "user_roles_role_id_foreign" FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
-- @@
ALTER TABLE "wfm_status" ADD CONSTRAINT "wfm_status_meta_id_foreign" FOREIGN KEY (meta_id) REFERENCES metas(id) ON DELETE SET NULL
-- @@
ALTER TABLE "wfm_status" ADD CONSTRAINT "wfm_status_workflow_meta_id_foreign" FOREIGN KEY (workflow_meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "wfm_status_log" ADD CONSTRAINT "wfm_status_log_prev_status_id_foreign" FOREIGN KEY (prev_status_id) REFERENCES wfm_status(id) ON DELETE RESTRICT
-- @@
ALTER TABLE "wfm_status_log" ADD CONSTRAINT "wfm_status_log_status_id_foreign" FOREIGN KEY (status_id) REFERENCES wfm_status(id) ON DELETE RESTRICT
-- @@
ALTER TABLE "wfm_status_log" ADD CONSTRAINT "wfm_status_log_workflow_meta_id_foreign" FOREIGN KEY (workflow_meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "wfm_status_permissions" ADD CONSTRAINT "wfm_status_permissions_role_id_foreign" FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
-- @@
ALTER TABLE "wfm_status_permissions" ADD CONSTRAINT "wfm_status_permissions_status_id_foreign" FOREIGN KEY (status_id) REFERENCES wfm_status(id) ON DELETE CASCADE
-- @@
ALTER TABLE "wfm_transition" ADD CONSTRAINT "wfm_transition_next_id_foreign" FOREIGN KEY (next_id) REFERENCES wfm_transition(id) ON DELETE SET NULL
-- @@
ALTER TABLE "wfm_transition" ADD CONSTRAINT "wfm_transition_next_status_id_foreign" FOREIGN KEY (next_status_id) REFERENCES wfm_status(id) ON DELETE CASCADE
-- @@
ALTER TABLE "wfm_transition" ADD CONSTRAINT "wfm_transition_prev_id_foreign" FOREIGN KEY (prev_id) REFERENCES wfm_transition(id) ON DELETE SET NULL
-- @@
ALTER TABLE "wfm_transition" ADD CONSTRAINT "wfm_transition_prev_status_id_foreign" FOREIGN KEY (prev_status_id) REFERENCES wfm_status(id) ON DELETE CASCADE
-- @@
ALTER TABLE "wfm_transition" ADD CONSTRAINT "wfm_transition_source_id_foreign" FOREIGN KEY (source_id) REFERENCES metas(id) ON DELETE SET NULL
-- @@
ALTER TABLE "wfm_transition" ADD CONSTRAINT "wfm_transition_workflow_meta_id_foreign" FOREIGN KEY (workflow_meta_id) REFERENCES metas(id) ON DELETE CASCADE
-- @@
ALTER TABLE "widgets" ADD CONSTRAINT "widgets_template_meta_id_foreign" FOREIGN KEY (template_meta_id) REFERENCES metas(id) ON DELETE SET NULL
-- @@
CREATE OR REPLACE FUNCTION config_get(p_code character varying)
 RETURNS text
 LANGUAGE sql
 STABLE
AS $function$ SELECT COALESCE(cv.value, u.value)
FROM config c
JOIN config_user_value u ON u.config_id = c.id AND u.user_id IS NULL
LEFT JOIN config_value cv ON cv.id = u.config_value_id AND cv.config_id = c.id
WHERE c.code = p_code
ORDER BY  u.id
LIMIT 1 $function$
-- @@
CREATE OR REPLACE FUNCTION config_get_user(p_code character varying, p_user bigint)
 RETURNS text
 LANGUAGE sql
 STABLE
AS $function$ SELECT COALESCE(cv.value, u.value)
FROM config c
JOIN config_user_value u ON u.config_id = c.id AND (u.user_id = p_user OR u.user_id IS NULL)
LEFT JOIN config_value cv ON cv.id = u.config_value_id AND cv.config_id = c.id
WHERE c.code = p_code
ORDER BY u.user_id IS NULL, u.id
LIMIT 1 $function$
-- @@
CREATE OR REPLACE FUNCTION config_user_value_check()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$
BEGIN
    IF NEW.config_value_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM config_value v WHERE v.id = NEW.config_value_id AND v.config_id = NEW.config_id) THEN
        RAISE EXCEPTION 'That value belongs to another setting.' USING ERRCODE = '45000';
    END IF;
    IF NEW.config_value_id IS NULL AND (SELECT c.value_type FROM config c WHERE c.id = NEW.config_id) = 'integer'
       AND NOT (TRIM(COALESCE(NEW.value, '')) ~ '^[0-9]+$') THEN
        RAISE EXCEPTION 'This setting takes a whole number.' USING ERRCODE = '45000';
    END IF;
    RETURN NEW;
END
$function$
-- @@
CREATE TRIGGER config_user_value_check BEFORE INSERT OR UPDATE ON config_user_value FOR EACH ROW EXECUTE FUNCTION config_user_value_check()
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('4', 'app', 'App', true, 'An application with a menu that links to its screens.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('5', 'datagrid', 'Data grid', true, 'A table of records with columns, sorting and filters.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('6', 'form', 'Form', true, 'Fields for creating or editing one record.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('7', 'calendar', 'Calendar', true, 'Records shown as events on a calendar.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('8', 'gantt', 'Gantt chart', true, 'Records shown as bars on a timeline, like project tasks.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('9', 'tabs', 'Tabs', true, 'Several screens grouped under tabs.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('10', 'get', 'Get', true, 'A query that decides the values a form opens with.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('11', 'workflow', 'Workflow', true, 'Statuses and the moves between them, for the records of a table.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('12', 'dashboard', 'Dashboard', true, 'A layout of charts, each placed and sized on a grid.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('13', 'chart', 'Chart', true, 'Numbers from a table or query, drawn as a chart or a single figure.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('14', 'statement', 'Statement', true, 'Records grouped by columns, with subtotals and a grand total, to print or export.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('15', 'report', 'Report', true, 'A printable document for one record, such as a purchase order.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('16', 'excel_import', 'Excel import', true, 'Loads the rows of an Excel file into a table, each column mapped and checked by a row.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('17', 'page', 'Page', true, 'A page built from widgets: headings, text, images, buttons, charts and grids.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('18', 'widget', 'Widget', true, 'One widget from the library, with its settings, placed on pages.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('19', 'notification', 'Notification', true, 'A message sent to people when records are added, changed or move to a status.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('20', 'widget_template', 'Widget template', true, 'The parts of a composite widget, laid out like a page.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('21', 'workspace', 'Workspace', true, 'One record and everything about it, such as a tender with its items, bidders and evaluation.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('22', 'stage_query', 'Stage query', true, 'SQL that changes data (INSERT, UPDATE, DELETE) with named parameters, run by hand, after a form saves or on a schedule.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('23', 'query', 'Query', true, 'A SELECT drawn by dragging tables and views, joining them and picking columns, filters, groups and order; grids and other queries read it.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('24', 'theme', 'Theme', true, 'How the app looks: brand colour, greys, corners, font and size, in light and dark. Users pick one; one is the default, and an app can have its own.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('25', 'matrix', 'Matrix', true, 'A value for each pair of records from two grids, such as each bidder’s price for each item.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('1', 'website', 'Website', true, 'A public website: pages from the page builder with addresses, a menu, its own domains, publishing and visit counts.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('27', 'screen', 'Screen', true, 'A built-in screen of the system, such as market contracts, placed in an app’s menu like any other meta.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('2', 'structure', 'Structure', true, 'A database table: its params are the columns. Apply to database creates the table, then adds and changes columns.')
-- @@
INSERT INTO "meta_types" ("id", "code", "name", "is_active", "description") VALUES ('3', 'menu_style', 'Menu style', true, 'A look for an app’s side menu: background, edge, corners, gap, width and items. Made once, picked by any app.')
-- @@
SELECT setval(pg_get_serial_sequence('meta_types', 'id'), (SELECT MAX(id) FROM "meta_types"))
-- @@
INSERT INTO "meta_types" ("code", "name", "is_active", "description") VALUES ('project', 'Project', true, 'A set of metas worked on together, in folders: its params map the metas to it. Opened in the project manager.')
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('0001_01_01_000000_create_users_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('0001_01_01_000001_create_cache_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('0001_01_01_000002_create_jobs_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_17_030025_create_personal_access_tokens_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_17_034136_create_metas_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_19_000000_add_parent_id_to_meta_params_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_20_000000_create_procurement_demo_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_21_000000_create_calendar_demo_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_22_000000_create_gantt_demo_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_23_000000_create_proc_purchase_order_lines_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_24_000000_create_lms_demo_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_25_000000_create_meta_actions_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_26_000000_create_workflow_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_26_132207_add_ui_size_to_users_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_27_000000_create_access_and_notification_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_28_000000_create_widgets_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_29_000000_add_template_meta_id_to_widgets_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_30_000000_add_notification_meta_id_to_user_notifications_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_30_002251_add_is_open_to_metas_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_10_31_000000_create_schedules_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_01_000000_create_autonumbers_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_01_141343_add_widget_position_to_meta_params_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_02_000000_create_process_workflow_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_02_103844_add_features_to_roles_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_03_000000_create_meta_versions_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_04_000000_create_proc_order_line_deliveries_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_05_000000_create_tender_demo_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_06_000000_create_meta_map_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_07_000000_add_expressions_to_metas_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_08_000000_create_session_values_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_09_000000_add_service_to_metas_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_10_000000_add_service_list_body_to_metas_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_11_000000_create_tags_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_12_000000_create_eam_demo_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_13_000000_create_eam_finance_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_14_000000_add_sales_and_disposals_to_eam_finance', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_15_000000_add_is_auto_to_meta_versions_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_16_000000_create_proc_supplier_terms_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_17_000000_add_supplier_types_to_proc_suppliers', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_18_000000_add_theme_to_users_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_19_000000_create_languages_and_translations', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_20_000000_create_record_log_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_21_000000_create_contents_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_22_000000_add_show_in_toolbar_to_meta_actions', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_23_000000_create_patches_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_24_000000_add_is_public_to_metas', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_25_000000_create_role_log_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_26_000000_add_is_parent_to_meta_params', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_26_000001_add_parent_to_eam_locations', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_27_000000_add_lookup_indexes_to_metas', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_28_000000_add_email_to_user_notifications', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_28_000001_create_social_accounts_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_29_000000_create_site_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_29_000001_create_web_contact_messages_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_29_000002_create_climbing_demo_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_11_30_000000_create_market_account_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_01_000000_create_market_contract_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_02_000000_create_market_tender_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000000_create_crm_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000001_create_crm_metas', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000002_create_crm_lead_conversion_flow', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000003_create_crm_task_reminders_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000004_create_crm_reports_and_reminders', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000005_fix_crm_task_reminder_link', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000006_merge_crm_services_into_items_with_categories', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000007_create_crm_item_category_metas', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000008_create_cm_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000009_create_cm_metas', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000010_create_crm_customer_types_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000011_create_crm_customer_type_metas', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000012_create_wh_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000013_create_wh_metas', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000014_fix_wh_stock_trigger_and_pick_locations', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000015_create_wand_demo_requests_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000016_create_wand_website_metas', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000017_create_school_site_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000018_create_school_website_metas', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000019_tidy_school_website_events_and_share_images', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000020_add_preferences_to_users_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000021_create_chats_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000022_create_pos_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000023_create_pos_triggers', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000023a_prepare_pos_tag', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000024_create_pos_metas', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000025_create_pos_demo_data', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000026_refine_pos_receipt_and_payments', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000027_create_pay_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000028_create_pay_triggers', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000029_create_pay_metas', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000030_refine_pay_run_register', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000031_create_pay_demo_data', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000032_create_pos_catalogue_grid', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000033_add_data_tables_to_patches_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000034_create_eam_asset_audits', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_03_000035_add_eam_attachments', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000002_drop_foreign_keys_to_users', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000003_add_data_to_chat_messages_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000004_add_position_to_meta_process_workflow_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000005_create_structure_meta_type', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000006_change_expression_string_to_text_on_meta_params_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000007_add_group_type_to_meta_params_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000008_create_consolidate_example', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000009_create_menu_style_meta_type', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000010_add_image_path_to_metas_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000011_create_builder_and_user_apps', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000012_add_cover_path_to_metas_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000013_drop_where_used_screen', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000014_drop_query_builder_screen', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000015_add_deleted_metas_screen', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000016_create_meta_library_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000017_add_meta_library_screens', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000018_create_platform_management_app', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000019_create_website_management_app', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000020_split_user_management_pages', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000021_add_access_list_pages', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000022_add_workflows_page', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000023_create_salon_site_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000024_create_salon_website_metas', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000025_create_salon_crm_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000026_create_salon_crm_metas', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000027_create_salon_crm_demo_data', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000028_create_salon_setup_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000029_create_salon_setup_metas', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000030_add_staff_bookings_to_salon', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000031_create_salon_booking_lookups', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000032_add_client_merge_to_salon', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000033_create_salon_client_merge_metas', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000034_normalize_salon_phones', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000035_move_salon_booking_logic_to_process_flows', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000036_create_sms_messages_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000037_add_salon_sms_reminders', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000038_add_salon_confirmation_texts', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000039_add_salon_client_lookup_to_new_booking', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000040_add_salon_start_limits', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000041_add_salon_booking_services_and_stylist_check', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000042_add_salon_booking_duplicate_services', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000043_salon_crm_sidebar_filters', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000044_add_salon_crm_appointments_tabs', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000045_add_salon_crm_setup_and_clients_tabs', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000046_move_salon_website_lists_into_tabs', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000047_create_config_tables', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000048_move_salon_settings_to_config', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000049_add_salon_booking_category_fill', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000050_add_salon_client_appointments_by_status', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000051_add_salon_calendar_duration_field', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000052_add_salon_calendar_stylist_rows', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000053_add_salon_calendar_sql_colors', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_04_000054_create_meta_calendars_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_05_000001_add_background_path_to_metas_table', 1)
-- @@
INSERT INTO "migrations" ("migration", "batch") VALUES ('2026_12_07_000001_add_subgrids_to_eam_asset_register', 1)
