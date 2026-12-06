-- Si-BankSampah: struktur basis data PostgreSQL beserta data contoh (hasil php artisan migrate --seed).
-- Impor ke basis data kosong: createdb bank_sampah && psql -d bank_sampah -f database/bank_sampah.sql

--
-- PostgreSQL database dump
--

\restrict 4OtOhc0ouVqCVfS9F1XFqa3fyw4WvIfb7ROMKudAmszD52dIbsedHxcEsb1dTzU

-- Dumped from database version 14.20 (Homebrew)
-- Dumped by pg_dump version 14.20 (Homebrew)

SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;

SET default_tablespace = '';

SET default_table_access_method = heap;

--
-- Name: audit_logs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.audit_logs (
    id uuid NOT NULL,
    actor_id character varying(100) NOT NULL,
    actor_name character varying(255),
    action character varying(50) NOT NULL,
    target_type character varying(50) NOT NULL,
    target_id character varying(100) NOT NULL,
    details text,
    ip_address character varying(45),
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    tenant_id uuid
);


--
-- Name: cache; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cache (
    key character varying(255) NOT NULL,
    value text NOT NULL,
    expiration bigint NOT NULL
);


--
-- Name: cache_locks; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cache_locks (
    key character varying(255) NOT NULL,
    owner character varying(255) NOT NULL,
    expiration bigint NOT NULL
);


--
-- Name: cash_entries; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cash_entries (
    id uuid NOT NULL,
    tenant_id uuid NOT NULL,
    recorded_by uuid,
    direction character varying(10) NOT NULL,
    category character varying(30) NOT NULL,
    amount bigint NOT NULL,
    entry_date date NOT NULL,
    notes character varying(255),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: collection_schedules; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.collection_schedules (
    id uuid NOT NULL,
    tenant_id uuid NOT NULL,
    created_by uuid,
    title character varying(100) NOT NULL,
    collection_date date NOT NULL,
    start_time time(0) without time zone NOT NULL,
    end_time time(0) without time zone,
    location character varying(150) NOT NULL,
    notes character varying(255),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    status character varying(20) DEFAULT 'scheduled'::character varying NOT NULL
);


--
-- Name: deposit_requests; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.deposit_requests (
    id uuid NOT NULL,
    tenant_id uuid NOT NULL,
    resident_id uuid NOT NULL,
    items json NOT NULL,
    notes character varying(255),
    status character varying(12) DEFAULT 'pending'::character varying NOT NULL,
    transaction_id uuid,
    reviewed_by uuid,
    reviewed_at timestamp(0) without time zone,
    rejection_reason character varying(255),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: failed_jobs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.failed_jobs (
    id bigint NOT NULL,
    uuid character varying(255) NOT NULL,
    connection character varying(255) NOT NULL,
    queue character varying(255) NOT NULL,
    payload text NOT NULL,
    exception text NOT NULL,
    failed_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);


--
-- Name: failed_jobs_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.failed_jobs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: failed_jobs_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.failed_jobs_id_seq OWNED BY public.failed_jobs.id;


--
-- Name: job_batches; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.job_batches (
    id character varying(255) NOT NULL,
    name character varying(255) NOT NULL,
    total_jobs integer NOT NULL,
    pending_jobs integer NOT NULL,
    failed_jobs integer NOT NULL,
    failed_job_ids text NOT NULL,
    options text,
    cancelled_at integer,
    created_at integer NOT NULL,
    finished_at integer
);


--
-- Name: jobs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.jobs (
    id bigint NOT NULL,
    queue character varying(255) NOT NULL,
    payload text NOT NULL,
    attempts smallint NOT NULL,
    reserved_at integer,
    available_at integer NOT NULL,
    created_at integer NOT NULL
);


--
-- Name: jobs_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.jobs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: jobs_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.jobs_id_seq OWNED BY public.jobs.id;


--
-- Name: migrations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.migrations (
    id integer NOT NULL,
    migration character varying(255) NOT NULL,
    batch integer NOT NULL
);


--
-- Name: migrations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.migrations_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: migrations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.migrations_id_seq OWNED BY public.migrations.id;


--
-- Name: notifications; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.notifications (
    id uuid NOT NULL,
    type character varying(255) NOT NULL,
    notifiable_type character varying(255) NOT NULL,
    notifiable_id uuid NOT NULL,
    data text NOT NULL,
    read_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: offtaker_sale_items; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.offtaker_sale_items (
    id uuid NOT NULL,
    offtaker_sale_id uuid NOT NULL,
    category_id uuid NOT NULL,
    weight numeric(10,2) NOT NULL,
    selling_price_per_unit integer NOT NULL,
    buying_price_per_unit integer NOT NULL,
    subtotal bigint NOT NULL,
    cost_subtotal bigint NOT NULL,
    profit_subtotal bigint NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    inventory_allocations jsonb
);


--
-- Name: offtaker_sales; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.offtaker_sales (
    id uuid NOT NULL,
    tenant_id uuid NOT NULL,
    officer_id uuid,
    buyer_name character varying(255) NOT NULL,
    sale_date date NOT NULL,
    total_weight numeric(10,2) NOT NULL,
    total_revenue bigint NOT NULL,
    total_cost bigint NOT NULL,
    gross_profit bigint NOT NULL,
    notes text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    request_id uuid,
    request_hash character varying(64),
    reversal_of_id uuid,
    inventory_sequence bigint
);


--
-- Name: profiles; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.profiles (
    id uuid NOT NULL,
    tenant_id uuid,
    full_name character varying(255) NOT NULL,
    phone_number character varying(50) NOT NULL,
    rt character varying(10) NOT NULL,
    rw character varying(10) NOT NULL,
    house_number character varying(50) NOT NULL,
    role character varying(255) DEFAULT 'resident'::character varying NOT NULL,
    balance bigint DEFAULT '0'::bigint NOT NULL,
    password_hash character varying(255),
    pin_hash character varying(255),
    remember_token character varying(100),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    activation_token_hash character varying(64),
    activation_expires_at timestamp(0) without time zone,
    session_version uuid,
    savings_type character varying(255) DEFAULT 'regular'::character varying NOT NULL,
    deactivated_at timestamp(0) without time zone,
    registration_requested_at timestamp(0) without time zone,
    anonymized_at timestamp(0) without time zone,
    withdrawal_approval text,
    withdrawal_approval_expires_at timestamp(0) without time zone,
    withdrawal_key_hash character varying(255),
    withdrawal_key_issued_at timestamp(0) without time zone,
    CONSTRAINT profiles_role_check CHECK (((role)::text = ANY ((ARRAY['admin'::character varying, 'officer'::character varying, 'resident'::character varying])::text[])))
);


--
-- Name: sessions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.sessions (
    id character varying(255) NOT NULL,
    user_id character varying(255),
    ip_address character varying(45),
    user_agent text,
    payload text NOT NULL,
    last_activity integer NOT NULL
);


--
-- Name: stock_adjustments; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.stock_adjustments (
    id uuid NOT NULL,
    tenant_id uuid NOT NULL,
    category_id uuid NOT NULL,
    officer_id uuid,
    system_weight numeric(12,2) NOT NULL,
    counted_weight numeric(12,2) NOT NULL,
    weight numeric(12,2) NOT NULL,
    cost_value bigint NOT NULL,
    reason character varying(255) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    inventory_allocations jsonb
);


--
-- Name: tenants; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.tenants (
    id uuid NOT NULL,
    code character varying(50) NOT NULL,
    name character varying(255) NOT NULL,
    rt character varying(10) NOT NULL,
    rw character varying(10) NOT NULL,
    subdistrict character varying(100),
    district character varying(100),
    city character varying(100),
    status character varying(20) DEFAULT 'active'::character varying NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    collection_schedule character varying(255),
    next_collection_date date,
    collection_note character varying(255),
    withdrawal_min_amount bigint,
    withdrawal_daily_limit bigint,
    eid_withdrawal_opens_on date,
    eid_withdrawal_closes_on date,
    collection_weekday smallint
);


--
-- Name: transaction_items; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.transaction_items (
    id uuid NOT NULL,
    transaction_id uuid NOT NULL,
    category_id uuid NOT NULL,
    weight numeric(10,2) NOT NULL,
    price_per_unit_at_transaction integer NOT NULL,
    subtotal bigint NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    inventory_sequence bigint
);


--
-- Name: transactions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.transactions (
    id uuid NOT NULL,
    resident_id uuid NOT NULL,
    officer_id uuid,
    type character varying(255) NOT NULL,
    total_amount bigint NOT NULL,
    notes text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    request_id uuid,
    request_hash character varying(64),
    balance_after bigint,
    receipt_snapshot json,
    resident_approved_at timestamp(0) without time zone,
    payout_status character varying(12),
    payout_channel character varying(20),
    payout_destination text,
    payout_paid_at timestamp(0) without time zone,
    reversal_of_id uuid,
    payout_resolved_by uuid,
    payout_cancelled_at timestamp(0) without time zone,
    payout_cancellation_reason character varying(255),
    payout_approved_at timestamp(0) without time zone,
    CONSTRAINT transactions_type_check CHECK (((type)::text = ANY ((ARRAY['deposit'::character varying, 'withdrawal'::character varying])::text[])))
);


--
-- Name: waste_categories; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.waste_categories (
    id uuid NOT NULL,
    tenant_id uuid,
    name character varying(100) NOT NULL,
    unit character varying(255) DEFAULT 'kg'::character varying NOT NULL,
    price_per_unit integer NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT waste_categories_unit_check CHECK (((unit)::text = ANY ((ARRAY['kg'::character varying, 'liter'::character varying, 'unit'::character varying])::text[])))
);


--
-- Name: failed_jobs id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.failed_jobs ALTER COLUMN id SET DEFAULT nextval('public.failed_jobs_id_seq'::regclass);


--
-- Name: jobs id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.jobs ALTER COLUMN id SET DEFAULT nextval('public.jobs_id_seq'::regclass);


--
-- Name: migrations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.migrations ALTER COLUMN id SET DEFAULT nextval('public.migrations_id_seq'::regclass);


--
-- Data for Name: audit_logs; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.audit_logs (id, actor_id, actor_name, action, target_type, target_id, details, ip_address, created_at, tenant_id) FROM stdin;
\.


--
-- Data for Name: cache; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.cache (key, value, expiration) FROM stdin;
\.


--
-- Data for Name: cache_locks; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.cache_locks (key, owner, expiration) FROM stdin;
\.


--
-- Data for Name: cash_entries; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.cash_entries (id, tenant_id, recorded_by, direction, category, amount, entry_date, notes, created_at, updated_at) FROM stdin;
\.


--
-- Data for Name: collection_schedules; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.collection_schedules (id, tenant_id, created_by, title, collection_date, start_time, end_time, location, notes, created_at, updated_at, status) FROM stdin;
01a23b7a-95bd-72a9-9a0e-43b13b676e29	247e0ef2-0365-435d-9487-6cadcd565927	\N	Penimbangan rutin	2026-12-05	08:00:00	11:00:00	Pos RT 05	Bawa sampah dalam keadaan kering dan terpilah.	2026-12-03 10:36:59	2026-12-03 10:36:59	scheduled
01a23b7a-95bf-7107-a7c6-e7c5a321b20b	247e0ef2-0365-435d-9487-6cadcd565927	\N	Penimbangan rutin	2026-12-12	08:00:00	11:00:00	Pos RT 05	Bawa sampah dalam keadaan kering dan terpilah.	2026-12-03 10:36:59	2026-12-03 10:36:59	scheduled
\.


--
-- Data for Name: deposit_requests; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.deposit_requests (id, tenant_id, resident_id, items, notes, status, transaction_id, reviewed_by, reviewed_at, rejection_reason, created_at, updated_at) FROM stdin;
\.


--
-- Data for Name: failed_jobs; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.failed_jobs (id, uuid, connection, queue, payload, exception, failed_at) FROM stdin;
\.


--
-- Data for Name: job_batches; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.job_batches (id, name, total_jobs, pending_jobs, failed_jobs, failed_job_ids, options, cancelled_at, created_at, finished_at) FROM stdin;
\.


--
-- Data for Name: jobs; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.jobs (id, queue, payload, attempts, reserved_at, available_at, created_at) FROM stdin;
\.


--
-- Data for Name: migrations; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.migrations (id, migration, batch) FROM stdin;
1	0001_01_01_000000_create_users_table	1
2	0001_01_01_000001_create_cache_table	1
3	0001_01_01_000002_create_jobs_table	1
4	2026_11_04_000001_create_tenants_table	1
5	2026_11_04_000002_create_profiles_table	1
6	2026_11_04_000003_create_waste_categories_table	1
7	2026_11_04_000004_create_transactions_table	1
8	2026_11_04_000005_create_audit_logs_table	1
9	2026_11_05_105858_add_tenant_id_to_audit_logs_table	1
10	2026_11_06_075048_add_activation_tokens_to_profiles_table	1
11	2026_11_06_075049_add_request_tracking_to_transactions_table	1
12	2026_11_06_083327_add_financial_security_fields	1
13	2026_11_06_123144_add_performance_indexes	1
14	2026_11_19_043703_create_offtaker_sales_table	1
15	2026_11_19_044414_add_savings_type_and_schedule_fields	1
16	2026_11_19_055438_add_inventory_sequence_to_transaction_items_table	1
17	2026_11_22_162722_add_payout_state_to_transactions_table	1
18	2026_11_22_162723_add_request_tracking_to_offtaker_sales_table	1
19	2026_11_22_164028_add_reversal_links_to_transactions_and_offtaker_sales	1
20	2026_11_26_081357_add_deactivated_at_to_profiles_table	1
21	2026_11_26_083556_add_registration_requested_at_to_profiles_table	1
22	2026_11_26_085842_create_deposit_requests_table	1
23	2026_11_27_060313_drop_unused_users_and_password_reset_tokens_tables	1
24	2026_11_27_060924_add_anonymized_at_to_profiles_table	1
25	2026_11_29_125137_secure_withdrawal_approvals	1
26	2026_11_29_125138_redact_closed_resident_records	1
27	2026_12_01_144250_add_withdrawal_controls	1
28	2026_12_01_192400_create_stock_adjustments_table	1
29	2026_12_01_192910_create_cash_entries_table	1
30	2026_12_01_193421_create_notifications_table	1
31	2026_12_01_193747_add_collection_weekday_to_tenants_table	1
32	2026_12_01_194224_create_collection_schedules_table	1
33	2026_12_03_103040_add_status_to_collection_schedules_table	1
34	2026_12_04_194244_add_inventory_allocations_to_stock_outflows	1
35	2026_12_04_195343_add_payout_approved_at_to_transactions_table	1
\.


--
-- Data for Name: notifications; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.notifications (id, type, notifiable_type, notifiable_id, data, read_at, created_at, updated_at) FROM stdin;
\.


--
-- Data for Name: offtaker_sale_items; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.offtaker_sale_items (id, offtaker_sale_id, category_id, weight, selling_price_per_unit, buying_price_per_unit, subtotal, cost_subtotal, profit_subtotal, created_at, updated_at, inventory_allocations) FROM stdin;
\.


--
-- Data for Name: offtaker_sales; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.offtaker_sales (id, tenant_id, officer_id, buyer_name, sale_date, total_weight, total_revenue, total_cost, gross_profit, notes, created_at, updated_at, request_id, request_hash, reversal_of_id, inventory_sequence) FROM stdin;
\.


--
-- Data for Name: profiles; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.profiles (id, tenant_id, full_name, phone_number, rt, rw, house_number, role, balance, password_hash, pin_hash, remember_token, created_at, updated_at, activation_token_hash, activation_expires_at, session_version, savings_type, deactivated_at, registration_requested_at, anonymized_at, withdrawal_approval, withdrawal_approval_expires_at, withdrawal_key_hash, withdrawal_key_issued_at) FROM stdin;
20000000-0000-4000-8000-000000000010	247e0ef2-0365-435d-9487-6cadcd565927	Gary Hardyansyah	081234567890	05	08	Blok B · No. 10	admin	0	$2y$12$W01lID3jDIBrIiDjRLhbT.Aj0LR9oK9Af9r9DaGlasjwpYPYuIVWy	\N	\N	2026-12-03 10:36:58	2026-12-03 10:36:58	\N	\N	\N	regular	\N	\N	\N	\N	\N	\N	\N
20000000-0000-4000-8000-000000000020	247e0ef2-0365-435d-9487-6cadcd565927	Pak RT Slamet	081298765432	05	08	Blok A · No. 01	officer	0	$2y$12$/z3meqVq8yGdqjkJfWYlzej/b6fUjCZVXWZtfMYB6ZSJKKE5Sn0ji	\N	\N	2026-12-03 10:36:58	2026-12-03 10:36:58	\N	\N	\N	regular	\N	\N	\N	\N	\N	\N	\N
20000000-0000-4000-8000-000000000030	247e0ef2-0365-435d-9487-6cadcd565927	Keluarga Budi Santoso	081999888777	05	08	Blok C No. 05	resident	0	\N	$2y$12$Y9EuMuFOjdAdXl07uSJ2K.eh3ZknaDRad5vYoD/Ai0YXvMqX5Jzry	\N	2026-12-03 10:36:59	2026-12-03 10:36:59	\N	\N	\N	regular	\N	\N	\N	\N	\N	\N	\N
\.


--
-- Data for Name: sessions; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.sessions (id, user_id, ip_address, user_agent, payload, last_activity) FROM stdin;
\.


--
-- Data for Name: stock_adjustments; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.stock_adjustments (id, tenant_id, category_id, officer_id, system_weight, counted_weight, weight, cost_value, reason, created_at, updated_at, inventory_allocations) FROM stdin;
\.


--
-- Data for Name: tenants; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.tenants (id, code, name, rt, rw, subdistrict, district, city, status, created_at, updated_at, collection_schedule, next_collection_date, collection_note, withdrawal_min_amount, withdrawal_daily_limit, eid_withdrawal_opens_on, eid_withdrawal_closes_on, collection_weekday) FROM stdin;
247e0ef2-0365-435d-9487-6cadcd565927	bs-rt05-rw08	Bank Sampah Warga RT 05 / RW 08	05	08	\N	\N	Jakarta	active	2026-12-03 10:36:58	2026-12-03 10:36:58	\N	\N	\N	\N	\N	\N	\N	\N
\.


--
-- Data for Name: transaction_items; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.transaction_items (id, transaction_id, category_id, weight, price_per_unit_at_transaction, subtotal, created_at, updated_at, inventory_sequence) FROM stdin;
\.


--
-- Data for Name: transactions; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.transactions (id, resident_id, officer_id, type, total_amount, notes, created_at, updated_at, request_id, request_hash, balance_after, receipt_snapshot, resident_approved_at, payout_status, payout_channel, payout_destination, payout_paid_at, reversal_of_id, payout_resolved_by, payout_cancelled_at, payout_cancellation_reason, payout_approved_at) FROM stdin;
\.


--
-- Data for Name: waste_categories; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.waste_categories (id, tenant_id, name, unit, price_per_unit, is_active, created_at, updated_at) FROM stdin;
5fff430d-f85b-4700-bd52-7175e73c0abd	247e0ef2-0365-435d-9487-6cadcd565927	Plastik PET (Botol/Gelas Bening)	kg	3500	t	2026-12-03 10:36:59	2026-12-03 10:36:59
52b87c65-6561-436f-84ed-9e466794803a	247e0ef2-0365-435d-9487-6cadcd565927	Kardus & Kertas Campur	kg	2200	t	2026-12-03 10:36:59	2026-12-03 10:36:59
41988cbb-44df-40cb-8bb3-e1301c7ea34a	247e0ef2-0365-435d-9487-6cadcd565927	Besi & Logam Daur Ulang	kg	4500	t	2026-12-03 10:36:59	2026-12-03 10:36:59
35f2d22c-2b65-46d2-8f93-f43fcde969de	247e0ef2-0365-435d-9487-6cadcd565927	Minyak Jelantah Rumah Tangga	liter	6000	t	2026-12-03 10:36:59	2026-12-03 10:36:59
\.


--
-- Name: failed_jobs_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.failed_jobs_id_seq', 1, false);


--
-- Name: jobs_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.jobs_id_seq', 1, false);


--
-- Name: migrations_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.migrations_id_seq', 35, true);


--
-- Name: audit_logs audit_logs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.audit_logs
    ADD CONSTRAINT audit_logs_pkey PRIMARY KEY (id);


--
-- Name: cache_locks cache_locks_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cache_locks
    ADD CONSTRAINT cache_locks_pkey PRIMARY KEY (key);


--
-- Name: cache cache_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cache
    ADD CONSTRAINT cache_pkey PRIMARY KEY (key);


--
-- Name: cash_entries cash_entries_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_entries
    ADD CONSTRAINT cash_entries_pkey PRIMARY KEY (id);


--
-- Name: collection_schedules collection_schedules_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.collection_schedules
    ADD CONSTRAINT collection_schedules_pkey PRIMARY KEY (id);


--
-- Name: deposit_requests deposit_requests_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.deposit_requests
    ADD CONSTRAINT deposit_requests_pkey PRIMARY KEY (id);


--
-- Name: deposit_requests deposit_requests_transaction_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.deposit_requests
    ADD CONSTRAINT deposit_requests_transaction_id_unique UNIQUE (transaction_id);


--
-- Name: failed_jobs failed_jobs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.failed_jobs
    ADD CONSTRAINT failed_jobs_pkey PRIMARY KEY (id);


--
-- Name: failed_jobs failed_jobs_uuid_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.failed_jobs
    ADD CONSTRAINT failed_jobs_uuid_unique UNIQUE (uuid);


--
-- Name: job_batches job_batches_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.job_batches
    ADD CONSTRAINT job_batches_pkey PRIMARY KEY (id);


--
-- Name: jobs jobs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.jobs
    ADD CONSTRAINT jobs_pkey PRIMARY KEY (id);


--
-- Name: migrations migrations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.migrations
    ADD CONSTRAINT migrations_pkey PRIMARY KEY (id);


--
-- Name: notifications notifications_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.notifications
    ADD CONSTRAINT notifications_pkey PRIMARY KEY (id);


--
-- Name: offtaker_sale_items offtaker_sale_items_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.offtaker_sale_items
    ADD CONSTRAINT offtaker_sale_items_pkey PRIMARY KEY (id);


--
-- Name: offtaker_sales offtaker_sales_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.offtaker_sales
    ADD CONSTRAINT offtaker_sales_pkey PRIMARY KEY (id);


--
-- Name: offtaker_sales offtaker_sales_reversal_of_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.offtaker_sales
    ADD CONSTRAINT offtaker_sales_reversal_of_id_unique UNIQUE (reversal_of_id);


--
-- Name: offtaker_sales offtaker_sales_tenant_id_inventory_sequence_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.offtaker_sales
    ADD CONSTRAINT offtaker_sales_tenant_id_inventory_sequence_unique UNIQUE (tenant_id, inventory_sequence);


--
-- Name: offtaker_sales offtaker_sales_tenant_id_request_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.offtaker_sales
    ADD CONSTRAINT offtaker_sales_tenant_id_request_id_unique UNIQUE (tenant_id, request_id);


--
-- Name: profiles profiles_activation_token_hash_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.profiles
    ADD CONSTRAINT profiles_activation_token_hash_unique UNIQUE (activation_token_hash);


--
-- Name: profiles profiles_phone_number_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.profiles
    ADD CONSTRAINT profiles_phone_number_unique UNIQUE (phone_number);


--
-- Name: profiles profiles_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.profiles
    ADD CONSTRAINT profiles_pkey PRIMARY KEY (id);


--
-- Name: sessions sessions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sessions
    ADD CONSTRAINT sessions_pkey PRIMARY KEY (id);


--
-- Name: stock_adjustments stock_adjustments_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_adjustments
    ADD CONSTRAINT stock_adjustments_pkey PRIMARY KEY (id);


--
-- Name: tenants tenants_code_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenants
    ADD CONSTRAINT tenants_code_unique UNIQUE (code);


--
-- Name: tenants tenants_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tenants
    ADD CONSTRAINT tenants_pkey PRIMARY KEY (id);


--
-- Name: transaction_items transaction_items_category_id_inventory_sequence_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.transaction_items
    ADD CONSTRAINT transaction_items_category_id_inventory_sequence_unique UNIQUE (category_id, inventory_sequence);


--
-- Name: transaction_items transaction_items_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.transaction_items
    ADD CONSTRAINT transaction_items_pkey PRIMARY KEY (id);


--
-- Name: transactions transactions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.transactions
    ADD CONSTRAINT transactions_pkey PRIMARY KEY (id);


--
-- Name: transactions transactions_request_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.transactions
    ADD CONSTRAINT transactions_request_id_unique UNIQUE (request_id);


--
-- Name: transactions transactions_reversal_of_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.transactions
    ADD CONSTRAINT transactions_reversal_of_id_unique UNIQUE (reversal_of_id);


--
-- Name: waste_categories waste_categories_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.waste_categories
    ADD CONSTRAINT waste_categories_pkey PRIMARY KEY (id);


--
-- Name: audit_logs_action_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX audit_logs_action_created_at_index ON public.audit_logs USING btree (action, created_at);


--
-- Name: audit_logs_tenant_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX audit_logs_tenant_id_created_at_index ON public.audit_logs USING btree (tenant_id, created_at);


--
-- Name: cache_expiration_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cache_expiration_index ON public.cache USING btree (expiration);


--
-- Name: cache_locks_expiration_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cache_locks_expiration_index ON public.cache_locks USING btree (expiration);


--
-- Name: cash_entries_tenant_id_entry_date_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cash_entries_tenant_id_entry_date_index ON public.cash_entries USING btree (tenant_id, entry_date);


--
-- Name: collection_schedules_tenant_id_collection_date_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX collection_schedules_tenant_id_collection_date_index ON public.collection_schedules USING btree (tenant_id, collection_date);


--
-- Name: deposit_requests_resident_id_status_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX deposit_requests_resident_id_status_index ON public.deposit_requests USING btree (resident_id, status);


--
-- Name: deposit_requests_tenant_id_status_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX deposit_requests_tenant_id_status_created_at_index ON public.deposit_requests USING btree (tenant_id, status, created_at);


--
-- Name: failed_jobs_connection_queue_failed_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX failed_jobs_connection_queue_failed_at_index ON public.failed_jobs USING btree (connection, queue, failed_at);


--
-- Name: jobs_queue_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX jobs_queue_index ON public.jobs USING btree (queue);


--
-- Name: notifications_notifiable_type_notifiable_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX notifications_notifiable_type_notifiable_id_index ON public.notifications USING btree (notifiable_type, notifiable_id);


--
-- Name: offtaker_sale_items_offtaker_sale_id_category_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX offtaker_sale_items_offtaker_sale_id_category_id_index ON public.offtaker_sale_items USING btree (offtaker_sale_id, category_id);


--
-- Name: offtaker_sales_tenant_id_sale_date_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX offtaker_sales_tenant_id_sale_date_index ON public.offtaker_sales USING btree (tenant_id, sale_date);


--
-- Name: profiles_phone_number_role_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX profiles_phone_number_role_index ON public.profiles USING btree (phone_number, role);


--
-- Name: profiles_tenant_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX profiles_tenant_id_index ON public.profiles USING btree (tenant_id);


--
-- Name: profiles_tenant_id_role_balance_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX profiles_tenant_id_role_balance_index ON public.profiles USING btree (tenant_id, role, balance);


--
-- Name: profiles_tenant_id_role_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX profiles_tenant_id_role_index ON public.profiles USING btree (tenant_id, role);


--
-- Name: profiles_withdrawal_approval_expires_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX profiles_withdrawal_approval_expires_at_index ON public.profiles USING btree (withdrawal_approval_expires_at);


--
-- Name: sessions_last_activity_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sessions_last_activity_index ON public.sessions USING btree (last_activity);


--
-- Name: sessions_user_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sessions_user_id_index ON public.sessions USING btree (user_id);


--
-- Name: stock_adjustments_tenant_id_category_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX stock_adjustments_tenant_id_category_id_index ON public.stock_adjustments USING btree (tenant_id, category_id);


--
-- Name: transaction_items_category_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX transaction_items_category_id_index ON public.transaction_items USING btree (category_id);


--
-- Name: transaction_items_transaction_id_category_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX transaction_items_transaction_id_category_id_index ON public.transaction_items USING btree (transaction_id, category_id);


--
-- Name: transaction_items_transaction_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX transaction_items_transaction_id_index ON public.transaction_items USING btree (transaction_id);


--
-- Name: transactions_payout_status_resident_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX transactions_payout_status_resident_id_index ON public.transactions USING btree (payout_status, resident_id);


--
-- Name: transactions_resident_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX transactions_resident_id_created_at_index ON public.transactions USING btree (resident_id, created_at);


--
-- Name: transactions_resident_id_type_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX transactions_resident_id_type_index ON public.transactions USING btree (resident_id, type);


--
-- Name: transactions_type_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX transactions_type_created_at_index ON public.transactions USING btree (type, created_at);


--
-- Name: waste_categories_is_active_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX waste_categories_is_active_index ON public.waste_categories USING btree (is_active);


--
-- Name: waste_categories_tenant_id_is_active_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX waste_categories_tenant_id_is_active_index ON public.waste_categories USING btree (tenant_id, is_active);


--
-- Name: audit_logs audit_logs_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.audit_logs
    ADD CONSTRAINT audit_logs_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE SET NULL;


--
-- Name: cash_entries cash_entries_recorded_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_entries
    ADD CONSTRAINT cash_entries_recorded_by_foreign FOREIGN KEY (recorded_by) REFERENCES public.profiles(id) ON DELETE SET NULL;


--
-- Name: cash_entries cash_entries_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cash_entries
    ADD CONSTRAINT cash_entries_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: collection_schedules collection_schedules_created_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.collection_schedules
    ADD CONSTRAINT collection_schedules_created_by_foreign FOREIGN KEY (created_by) REFERENCES public.profiles(id) ON DELETE SET NULL;


--
-- Name: collection_schedules collection_schedules_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.collection_schedules
    ADD CONSTRAINT collection_schedules_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: deposit_requests deposit_requests_resident_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.deposit_requests
    ADD CONSTRAINT deposit_requests_resident_id_foreign FOREIGN KEY (resident_id) REFERENCES public.profiles(id) ON DELETE CASCADE;


--
-- Name: deposit_requests deposit_requests_reviewed_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.deposit_requests
    ADD CONSTRAINT deposit_requests_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES public.profiles(id) ON DELETE SET NULL;


--
-- Name: deposit_requests deposit_requests_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.deposit_requests
    ADD CONSTRAINT deposit_requests_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: deposit_requests deposit_requests_transaction_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.deposit_requests
    ADD CONSTRAINT deposit_requests_transaction_id_foreign FOREIGN KEY (transaction_id) REFERENCES public.transactions(id) ON DELETE SET NULL;


--
-- Name: offtaker_sale_items offtaker_sale_items_category_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.offtaker_sale_items
    ADD CONSTRAINT offtaker_sale_items_category_id_foreign FOREIGN KEY (category_id) REFERENCES public.waste_categories(id) ON DELETE RESTRICT;


--
-- Name: offtaker_sale_items offtaker_sale_items_offtaker_sale_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.offtaker_sale_items
    ADD CONSTRAINT offtaker_sale_items_offtaker_sale_id_foreign FOREIGN KEY (offtaker_sale_id) REFERENCES public.offtaker_sales(id) ON DELETE CASCADE;


--
-- Name: offtaker_sales offtaker_sales_officer_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.offtaker_sales
    ADD CONSTRAINT offtaker_sales_officer_id_foreign FOREIGN KEY (officer_id) REFERENCES public.profiles(id) ON DELETE SET NULL;


--
-- Name: offtaker_sales offtaker_sales_reversal_of_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.offtaker_sales
    ADD CONSTRAINT offtaker_sales_reversal_of_id_foreign FOREIGN KEY (reversal_of_id) REFERENCES public.offtaker_sales(id) ON DELETE RESTRICT;


--
-- Name: offtaker_sales offtaker_sales_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.offtaker_sales
    ADD CONSTRAINT offtaker_sales_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: profiles profiles_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.profiles
    ADD CONSTRAINT profiles_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE SET NULL;


--
-- Name: stock_adjustments stock_adjustments_category_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_adjustments
    ADD CONSTRAINT stock_adjustments_category_id_foreign FOREIGN KEY (category_id) REFERENCES public.waste_categories(id) ON DELETE RESTRICT;


--
-- Name: stock_adjustments stock_adjustments_officer_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_adjustments
    ADD CONSTRAINT stock_adjustments_officer_id_foreign FOREIGN KEY (officer_id) REFERENCES public.profiles(id) ON DELETE SET NULL;


--
-- Name: stock_adjustments stock_adjustments_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.stock_adjustments
    ADD CONSTRAINT stock_adjustments_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE CASCADE;


--
-- Name: transaction_items transaction_items_category_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.transaction_items
    ADD CONSTRAINT transaction_items_category_id_foreign FOREIGN KEY (category_id) REFERENCES public.waste_categories(id) ON DELETE RESTRICT;


--
-- Name: transaction_items transaction_items_transaction_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.transaction_items
    ADD CONSTRAINT transaction_items_transaction_id_foreign FOREIGN KEY (transaction_id) REFERENCES public.transactions(id) ON DELETE CASCADE;


--
-- Name: transactions transactions_officer_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.transactions
    ADD CONSTRAINT transactions_officer_id_foreign FOREIGN KEY (officer_id) REFERENCES public.profiles(id) ON DELETE SET NULL;


--
-- Name: transactions transactions_payout_resolved_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.transactions
    ADD CONSTRAINT transactions_payout_resolved_by_foreign FOREIGN KEY (payout_resolved_by) REFERENCES public.profiles(id) ON DELETE SET NULL;


--
-- Name: transactions transactions_resident_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.transactions
    ADD CONSTRAINT transactions_resident_id_foreign FOREIGN KEY (resident_id) REFERENCES public.profiles(id) ON DELETE CASCADE;


--
-- Name: transactions transactions_reversal_of_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.transactions
    ADD CONSTRAINT transactions_reversal_of_id_foreign FOREIGN KEY (reversal_of_id) REFERENCES public.transactions(id) ON DELETE RESTRICT;


--
-- Name: waste_categories waste_categories_tenant_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.waste_categories
    ADD CONSTRAINT waste_categories_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES public.tenants(id) ON DELETE SET NULL;


--
-- PostgreSQL database dump complete
--

\unrestrict 4OtOhc0ouVqCVfS9F1XFqa3fyw4WvIfb7ROMKudAmszD52dIbsedHxcEsb1dTzU

