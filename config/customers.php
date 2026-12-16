<?php

/*
 * Customers as schemas (see App\Support\CustomerSchema): the main schema holds users and logins,
 * each customer's schema holds its metas and data.
 */
return [

    /*
     * The single edition: one customer in one database, no signing up. Administrators add people
     * (they get an email to set their password), Google signs in only people already added, and
     * making or joining customers and invite codes are off. Set up with php artisan app:single-setup.
     */
    'single' => (bool) env('APP_SINGLE', false),

    /** New customer schemas are named this plus a random part. */
    'schema_prefix' => 'cust_',

    /** What new schemas are built from (App\Support\CoreStructure): MySQL, and PostgreSQL's own. */
    'core_file' => database_path('schema/customer-core.sql'),
    'core_file_pgsql' => database_path('schema/customer-core.pgsql.sql'),

    /** The main schema's structure, for building the single edition's database from nothing. */
    'main_file' => database_path('schema/main-core.sql'),
    'main_file_pgsql' => database_path('schema/main-core.pgsql.sql'),

    /**
     * The apps every new customer starts with (App\Support\DefaultMetas), kept as a metas file:
     * php artisan customers:dump-default-metas writes it from a database that has them.
     */
    'default_apps' => ['meta_studio_app', 'users_app', 'platform_app', 'website_app', 'project_manager_app', 'integrations_app'],
    'default_metas_file' => database_path('schema/default-metas.json'),

    /** The customer that adopted the database the app had before customers existed. */
    'first_code' => env('CUSTOMER_FIRST_CODE', 'main'),

    /** Tables that live in the main schema only. */
    'main_tables' => [
        'users', 'social_accounts', 'password_reset_tokens', 'personal_access_tokens', 'sessions',
        'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'migrations',
        'customers', 'customer_users', 'customer_invites', 'customer_domains', 'api_webhooks',
    ],

    /*
     * App and demo tables: they stay in the first customer's schema and are never made in a new
     * one. A table matches a prefix when its name starts with it.
     */
    'app_prefixes' => [
        'cal_', 'climb_', 'cm_', 'crm_', 'eam_', 'lms_', 'pay_', 'pm_', 'pos_', 'proc_', 'school_',
        'tender_', 'wand_', 'web_contact_', 'wh_', 'xl_', 'market_', 'company_', 'contract_', 'salon_', 'cx_',
    ],
    'app_tables' => ['tenders', 'companies', 'contracts', 'payments', 'escrow_entries', 'ratings', 'representation_requests'],

    /** Built-in rows a new schema needs to draw anything; they are not the customer's metas. */
    'lookup_tables' => ['meta_types', 'languages', 'widgets'],
];
