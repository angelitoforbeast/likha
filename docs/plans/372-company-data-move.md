# 372 plan: move one company's data into another company's database

Branch `feat/372-company-data-move` from `ab532e9b` (368a on top of live main). Spec `docs/specs/372-company-data-move.md`.
This file is the plan only (done-when 1); no product code is written until it is reviewed.

Words used below:
- **source** = Likha's database, read through a second connection `source` (read-only). **target** = Incepxion.pro's
  database, the app's default connection on the Incepxion server (`APP_COMPANY=incepxion`).
- **co** = the moved company, `likha`. **O** = the id offset, 205,000,000 (a tool option, recorded in the target; see Q1).
- **+O** = "the source value plus O". A moved row's id is always `source id + O`.
- **moved range** of a table = ids in `[O + source min id, O + reserved top]` (2.3). The tool writes nowhere else
  except the listed setting/page rows of section 4.

How the inventory was built: every migration was run on a scratch sqlite file (209 tables; the 13 MySQL-only data fixes
fail there and are listed in 1.4), then each table's columns, unique keys and foreign keys were dumped, and the 138
models were read for their table, JSON casts and `BelongsToCompany`. The ids stored inside values were found by reading
the writers (file:line given in section 3). The build's `--plan` re-reads the real columns and unique keys of both
MySQL databases from `information_schema` and refuses when they differ from each other or from this list.

## 1. Table inventory (209 tables)

Columns: **Size** S (< 10k rows, settings), M (10k–1M), L (1M–10M), XL (> 10M rows or several GB; from the code and the
368/2xx docs: chatbot_events holds 21M and 67M rows, from_jnts about 2.5M, macro_output tens of millions). The build's
`--plan` prints the real counts. **Owner** = how a row belongs to a company after the move: *page* (a page name/id column,
company from the page's `site/company` row), *host* (a `host_scope` column; moved rows get `likha`), *user* (belongs to a
user; the user's company row), *shared* (one library for both, 368 decision), *none* (no company key; see R5), *server*.
**Ids +O** = our id columns that get +O (users = user ids). FB/Botcake/J&T ids (page_id, psid, ad_id, campaign_id,
comment_id, post_id, waybill, txlogisticid, botcake_customer_id) are never changed. **Strategy**: COPY (copy with +O),
COPY+H (COPY and `host_scope = 'likha'`), MAP (same thing on both sides → use the target's row; Likha-only rows are
COPY), SPECIAL (own rule, section 4), SKIP (never copied).

Collision rule unless the row says otherwise: a unique key hit on insert **stops the table** with the colliding source
rows listed (no IGNORE, no silent drop); `--plan` counts these beforehand, expected 0.

### 1.1 Server-only and work tables: SKIP (12)

| Table | Why |
|---|---|
| cache, cache_locks | server cache; rebuilt |
| jobs, job_batches, failed_jobs | queue state; Likha's queues are drained at the freeze (6.2) |
| migrations | each database has its own (both at the same code; checked by `--plan`) |
| sessions, password_reset_tokens | Likha users sign in again on the target |
| from_jnts_2_staging, from_jnts_2_winners | J&T v2 pipeline work tables, emptied per run; `--plan` refuses while a run is in progress (bulk_upload_runs not finished) |
| import_statuses | job flags of the old importers (server state) |
| allowed_ips | security list: never written by an unattended tool (owner's rule). `--plan` prints Likha-only IPs for the owner to add by hand |

### 1.2 Shared by natural key: MAP (7)

| Table | Size | Key | Rule |
|---|---|---|---|
| roles | S | (name, guard_name) | same name → target's id; Likha-only role → COPY |
| permissions | S | (name, guard_name) | same |
| role_has_permissions | S | (permission_id, role_id) | target's rows of a shared role stay as they are; Likha-only roles get theirs (ids mapped). `--plan` lists shared roles whose permissions differ |
| nav_links | S | key | same key → target's id; Likha-only key → COPY |
| nav_link_role_visibility | S | (nav_link_id, role) | target's rows win for shared links; rows of Likha-only links are copied. Differences listed by `--plan` |
| br_model_capabilities | S | (provider, model) | target's row wins (a model catalog); Likha-only → COPY |
| prompt_generator_settings | S | key | same value → skip; differing value → same rule as app_settings (Q3); Likha-only → COPY |

### 1.3 SPECIAL (14) – rules in section 4

users, app_settings, page_settings, address_notes, macro_output, chatbot_flows, chatbot_flow_versions, chatbot_sequences,
chatbot_sequence_steps, chatblast_messages, br_agents, br_groups, model_has_roles, model_has_permissions.

### 1.4 Per page, per host, per user and the rest: COPY / COPY+H (176)

`host` rows: COPY+H. Old host_scope tables (blacklists, whitelist, fees, finance; before 368) already hold explicit values:
only source rows with `host_scope` = `likha` or NULL are copied (as `likha`); source rows scoped `incepxion` are skipped
and counted (Incepxion's own database is the truth for them). 368's new host_scope tables are NULL on Likha's server and
become `likha`.

| Table | Size | Owner | Ids +O (besides id) | Stored ids in values | Unique keys | Strategy / collision |
|---|---|---|---|---|---|---|
| access_records | L | user | user_id | – | (user_id, path_pattern, decision, day) | COPY |
| ad_accounts | S | host | created_by, replaced_by | – | – | COPY+H |
| ad_campaign_creatives | M | page | – | – | ad_id (FB) | COPY |
| ad_catalog | M | page | – | – | ad_id (FB) | COPY |
| address_keyword_blacklist | S | host (old) | created_by | – | – | COPY+H |
| ads_manager_reports | L | page | – | – | (day, campaign_id, ad_set_id, ad_id) FB | COPY |
| ads_managers | M | page (`page`) | – | – | – | COPY |
| ai_checker_logs | L | page | user_id, macro_output_id | evidence/detail text: none | – | COPY |
| astra_attachments | M | user | user_id, conversation_id, message_id | path (file, R6) | – | COPY |
| astra_conversations | M | user | user_id | openai_last_response_id (OpenAI) | – | COPY |
| astra_messages | M | user | conversation_id, user_id | attachments JSON: astra_attachments ids (R-list 3.2) | – | COPY |
| barcode_print_logs | S | user | user_id | – | – | COPY |
| botcake_chats | XL | page | – | payload JSON (Botcake) | – | COPY |
| botcake_messages | L | page | macro_output_id, test_of, campaign_id, created_by, sent_by | dedupe_key `broadcast:<campaign id>:…` (3.2); vars/steps JSON | dedupe_key | COPY; `waybill\|kind\|day` keys cannot collide (waybills differ) |
| botcake_psid_import_events | M | none | run_id, setting_id | – | FK run_id | COPY |
| botcake_psid_import_runs | M | page/none | current_setting_id, started_by | sync_state JSON | – | COPY |
| botcake_psid_settings | S | none | – | – | – | COPY |
| botcake_psids | XL | page | setting_id | ad_ids JSON (FB) | – | COPY |
| botcake_send_requests | XL | page | chat_id, flow_id, message_id (botcake_messages) | payload/context/result JSON (3.2) | request_id (uuid) | COPY; pending rows must be 0 at the freeze |
| br_changes | M | user | user_id, target_id (by target_type), agent_id, meeting_id, message_id | before/after (encrypted for accounts, R4) | – | COPY |
| br_credentials | S | user | agent_id, updated_by | secret_encrypted (R4) | (agent_id, provider) | COPY |
| br_decisions | S | user | project_id, meeting_id, decided_by | – | – | COPY |
| br_group_agents | S | user | group_id, agent_id | – | (group_id, agent_id) | COPY (ids mapped through br_groups/br_agents) |
| br_issues | S | user | meeting_id, raised_by_agent_id, assigned_agent_id, raised_message_id | – | (meeting_id, code) | COPY |
| br_knowledge | S | user | user_id, project_id | – | – | COPY |
| br_lessons | S | user | agent_id, user_id, project_id, meeting_id, message_id, replaced_by_id | – | – | COPY |
| br_meeting_agents | S | user | meeting_id, agent_id | – | (meeting_id, agent_id) | COPY |
| br_meetings | S | user | project_id, user_id, group_id | agents_snapshot JSON (agent ids) | uuid | COPY |
| br_messages | M | user | meeting_id, turn_id, agent_id, user_id, recipient_agent_id, reply_to_message_id, issue_id | meta JSON | turn_id | COPY |
| br_payment_accounts | S | user | user_id, resource_id, agent_id, meeting_id, message_id | account_number_encrypted (R4) | – | COPY |
| br_projects | S | user | user_id | – | – | COPY |
| br_resources | S | user | user_id, project_id, parent_id, agent_id, meeting_id, message_id | – | – | COPY |
| br_rounds | S | user | meeting_id, message_id | agent_ids JSON | – | COPY |
| br_turns | M | user | meeting_id, agent_id, parent_turn_id, issue_id, reply_to_message_id, round_id | request_meta/outcome JSON | uuid; (meeting_id, dedupe_key) | COPY |
| bulk_upload_runs | S | user | user_id | – | – | COPY |
| campaign_assignments | S | page (FB campaign) | assigned_employee_id (users), assigned_by_user_id | – | campaign_id (FB) | COPY |
| campaign_assignments_log | S | page | old/new_employee_id, changed_by_user_id | – | – | COPY |
| cancel_detector_run_sheets | S | none | run_id, setting_id | – | – | COPY |
| cancel_detector_runs | S | none | – | – | – | COPY |
| cancel_detector_settings | S | none | – | – | – | COPY |
| cancel_detectors | L | page | imported_run_id | – | – | COPY |
| card_statement_lines | M | none | card_statement_id, payment_activity_id | – | – | COPY |
| card_statements | S | none | uploaded_by | – | – | COPY |
| chat_conversations | S | user | created_by | direct_key `a:b` / `ai:<name>:<uid>` (3.2) | direct_key | COPY |
| chat_members | M | user | conversation_id, user_id, last_read_message_id | – | (conversation_id, user_id) | COPY |
| chat_messages | M | user | conversation_id, sender_user_id, reply_to_id | reactions JSON keyed by user id (3.2); attachments (files, R6) | – | COPY |
| chatblast_campaigns | S | host | mode_changed_by | step_messages JSON (chatblast_messages ids), pages (names) | **kind** (needs 368b's widening, R5) | COPY+H |
| chatbot_ai_requests | XL | page | chat_id, flow_id | messages/context JSON | request_id (uuid) | COPY; pending must be 0 at the freeze |
| chatbot_comment_events | M | page | – | – | comment_id (FB) | COPY |
| chatbot_content_answers | M | page | – | – | cache_key | COPY; a cache: on a cache_key hit the target's row stays, Likha's is skipped (counted) |
| chatbot_customer_values | XL | page | – | – | (page_id, psid, key) FB | COPY |
| chatbot_events | XL | page | chat_id, flow_id | detail JSON (3.2) | – | COPY |
| chatbot_replies | XL | page | chat_id, flow_id, user_id, flow_version_id, sequence_id | client_ref (gateway ULID: unchanged), message_ids (FB mids: unchanged), content/tags JSON | – | COPY |
| chatbot_reply_tags | XL | page | reply_id, flow_id, flow_version_id, setting_id (page_settings id) | – | – | COPY |
| chatbot_sequence_subscriptions | L | page | sequence_id, enrolled_by | send_request_id (uuid) | (sequence_id, page_id, psid) | COPY |
| chatbot_waits | M | page | flow_id | – | (page_id, psid) | COPY (live state: the target's scheduler fires them after the move) |
| checker_2_settings | S | none | – | – | – | COPY |
| checklist_analysis_logs | M | user | submission_id, user_id | – | FKs | COPY |
| checklist_submission_files | M | user | checklist_submission_id | file_path (R6) | FK | COPY |
| checklist_submission_logs | M | user | checklist_submission_id, user_id | – | FKs | COPY |
| checklist_submission_values | M | user | submission_id, checklist_task_id | – | (submission_id, field_key) | COPY |
| checklist_submissions | M | user | checklist_task_id, user_id | file_path (R6) | (checklist_task_id, user_id, date) | COPY |
| checklist_task_changes | M | user | checklist_task_id, user_id | changes JSON | FKs | COPY |
| checklist_task_users | S | user | checklist_task_id, user_id | – | (checklist_task_id, user_id) | COPY |
| checklist_tasks | S | user | created_by, follows_task_id, reviewed_by, chat_message_id | extract_fields/ai_draft JSON | FK created_by | COPY |
| cogs | M | host | – | history_logs JSON | (item_name, date, host_key) | COPY+H |
| cogs_ceo | M | host | – | history_logs JSON | (item_name, date, host_key) | COPY+H |
| conversation_flow_contents | S | page | – | bubbles JSON | (page_name, flow_name) | COPY |
| conversation_tracker_run_sheets | S | none | run_id, setting_id | – | – | COPY |
| conversation_tracker_runs | S | none | – | – | – | COPY |
| conversation_tracker_settings | S | none | – | – | – | COPY |
| conversation_trackers | L | page | imported_run_id | – | – | COPY |
| cpp_snapshots | M | page | saved_by_user_id | – | (snapshot_date, snapshot_bucket, page_name) | COPY |
| daily_page_primary_item | M | page (page_key) | – | – | (ts_date, page_key) | COPY |
| downloaded_macro_output_logs | M | page | – | – | – | COPY |
| employee_profiles | S | user | user_id, supervisor_id | gov ids (copied as is) | FK user_id | COPY |
| everyday_tasks | M | user | user_id, created_by, remarks_created_by, parent_task_id | collaborators (user ids, 3.2) | FKs | COPY |
| fbname_blacklist | S | host (old) | created_by | – | – | COPY+H |
| fee_settings | S | host (old) | – | – | – | COPY+H |
| finance_balances | S | host (old) | – | – | (host_scope, year, month) | COPY+H |
| finance_capital | S | host (old) | created_by | – | – | COPY+H |
| finance_categories | S | host (old) | – | – | – | COPY+H |
| finance_payables | S | host (old) | created_by | – | – | COPY+H |
| finance_receivables | S | host (old) | created_by | – | – | COPY+H |
| finance_transactions | M | host (old) | category_id, created_by | – | FK category_id | COPY+H |
| flow_webhook_sends | L | page | macro_output_id, flow_id | – | (macro_output_id, destination) | COPY |
| from_jnts | L | sender | – | status_logs JSON | – (MySQL: index only) | COPY; a waybill_number already on the target is skipped (same J&T row imported by both; the target's row already counts for Likha through the sender), counted |
| from_jnts_2 | L | sender | last_uploaded_by_user_id, last_upload_log_id | status_logs JSON | waybill_number (MySQL-only migration 2026_05_05) | COPY; same waybill rule |
| fromgsheet | S | none | – | – | – | COPY |
| gpt_ad_generations | S | user (email) | video_analysis_id | output_variants JSON | – | COPY |
| gpt_prompts | S | user (email) | – | – | – | COPY |
| gpt_video_analyses | S | user | uploaded_by_user_id | – | file_sha256 | COPY; the same video on both sides → map to the target's row (gpt_ad_generations.video_analysis_id follows) |
| gsheet_deletion_runs | S | none | group_id, user_id | before/after/result JSON | – | COPY |
| gsheet_groups | S | none | – | sheet URLs | – | COPY |
| gsheet_settings | S | host | – | – | – | COPY+H |
| hold_snapshot_logs | S | host | – | – | – | COPY+H |
| hr_employee_schedules | S | none (zk_user_id) | – | – | – | COPY (R5) |
| item_categories | S | host | – | – | (name, host_key) | COPY+H |
| item_category_assignments | S | host | category_id, updated_by | – | (item_key, host_key) | COPY+H |
| item_class_rules | S | host | – | – | (class_key, host_key) | COPY+H (the 6 differing rules stay per company) |
| item_class_thresholds | S | host | – | – | (class_key, host_key) | COPY+H |
| item_edit_logs | M | host/page | user_id | old/new_value text | – | COPY+H |
| item_hold_snapshots | M | host | – | – | (item_key, snapshot_date, host_key) | COPY+H |
| item_images | S | host | updated_by | image_path (R6) | (item_name, host_key) | COPY+H |
| item_supplier_quote_history | S | host | quote_id, supplier_id, updated_by | – | – | COPY+H |
| item_supplier_quotes | S | host | supplier_id, updated_by | photo_path (R6) | (item_key, supplier_id) | COPY+H |
| item_type_mappings | S | host | – | – | (item_name, host_key) | COPY+H |
| jnt_accounts | S | host | – | – | – | COPY+H |
| jnt_api_logs | L | page (via order) | jnt_shipment_id, macro_output_id, jnt_batch_run_id | request/response text (txlogisticid strings: unchanged) | – | COPY |
| jnt_batch_runs | S | user | created_by | filters JSON (3.2) | – | COPY |
| jnt_chatblast_gsheet_settings | S | none | – | – | – | COPY |
| jnt_checker_run_extras | S | none | run_id | uploaded_files_json/results_json | FK run_id | COPY |
| jnt_checker_run_files | S | none | run_id | stored_path (R6) | FK run_id | COPY |
| jnt_checker_run_items | M | page | run_id, file_id, matched_id (macro_output) | api payload text | FKs | COPY |
| jnt_checker_runs | S | none | created_by | payload JSON | – | COPY |
| jnt_latest_scans | L | waybill | – | – | waybill | COPY; a waybill on both sides → the target's row stays (J&T's latest scan), counted |
| jnt_orderquery_runs | S | page | created_by | – | – | COPY |
| jnt_return_scanned | M | waybill | – | – | waybill_number | COPY; same rule as jnt_latest_scans |
| jnt_shipments | L | page (via order) | macro_output_id, jnt_batch_run_id, created_by | request/response JSON; txlogisticid `LIKHA-<old id>-<time>` / `MO-<old id>-<time>` kept as is (J&T's key) | txlogisticid | COPY |
| jnt_track_sync_runs | S | none | – | result_sample JSON | – | COPY |
| jnt_waybill_print_run_items | M | page | run_id, macro_output_id | – | (run_id, mailno) | COPY |
| jnt_waybill_print_runs | S | user | created_by | output_path (R6); pages = a count | – | COPY |
| keyword_blacklist | S | host (old) | created_by | – | – | COPY+H |
| likha_import_run_sheets | S | none | run_id, setting_id | – | FKs | COPY |
| likha_import_runs | S | none | – | – | – | COPY |
| likha_order_settings | S | host | – | – | – | COPY+H |
| likha_orders | L | page | – | – | – | COPY |
| macro_gsheet_settings | S | host | – | – | – | COPY+H |
| macro_import_run_items | M | none | run_id, setting_id | – | – | COPY |
| macro_import_runs | S | none | started_by | – | – | COPY |
| macro_output_telesms | L | page (via order) | macro_output_id (the primary key) | – | PK | COPY (PK +O) |
| nexus_stock_ins | S | host | – | – | (stock_date, name_key, host_key) | COPY+H |
| night_astra_rows | L | page (via order) | step_id, macro_output_id, log_id (ai_checker_logs) | – | (step_id, macro_output_id) | COPY |
| night_run_steps | S | none | ref_id (macro_import_runs / likha_import_runs by kind) | – | **(night_date, kind)** (R5) | COPY |
| offline_ads | M | host | – | – | – | COPY+H |
| order_encodes | L | page | chat_id, flow_id, macro_output_id | `forbeast` JSON `row` (3.2), `ref` kept; input/outputs/steps JSON | (spreadsheet_id, tab, row_number) | COPY |
| owner_private_snapshots | S | user | user_id | payload JSON (report numbers) | – | COPY |
| page_day_action_logs | M | page | edited_by | – | – | COPY |
| page_day_actions | M | page | created_by, updated_by | – | (page_key, ts_date) | COPY |
| page_day_ceo_action_logs | M | page | – | – | – | COPY |
| page_day_ceo_actions | M | page | – | – | (page_key, ts_date) | COPY |
| page_day_claude_action_logs | M | page | – | – | – | COPY |
| page_day_claude_actions | M | page | – | – | (page_key, ts_date) | COPY |
| page_item_settings | M | page | – | – | – | COPY |
| page_item_settings_log | M | page | – | – | – | COPY |
| page_jnt_mappings | S | page | jnt_account_id | – | page | COPY |
| page_sender_mappings | S | page (PAGE) | – | – | – | COPY; `company:sender-check` after (a sender on pages of both companies, expected 0) |
| pancake_conversations | M | page (pancake id) | – | – | – | COPY |
| pancake_id | S | page | – | – | pancake_page_id; pancake_page_name | COPY |
| payment_activity_ads_manager | M | host | – | – | (transaction_id, ad_account) | COPY+H |
| phone_whitelist | S | host (old) | created_by | – | (phone_number, host_scope) | COPY+H |
| playbook_attachments | S | none | playbook_problem_id | path (R6) | FK | COPY |
| playbook_checklist_items | S | none | playbook_problem_id | – | FK | COPY |
| playbook_problems | S | none | created_by, resolved_by | – | – | COPY |
| playbook_recurrences | S | none | playbook_problem_id, logged_by | – | FK | COPY |
| prompt_generations | S | user | user_id | inputs JSON | – | COPY |
| prompt_generator_prompt_versions | S | user | user_id | – | – | COPY |
| queue_manager_logs | S | user | user_id | details JSON (log; not remapped) | – | COPY |
| sender_addresses | S | none | – | – | – | COPY (R5) |
| staff_events | L | user | user_id | ref (free text ≤ 64; not remapped, 3.3) | – | COPY |
| suppliers | S | host | created_by | – | – | COPY+H |
| supply_excluded_pages | S | page | – | – | page_name | COPY |
| supply_finance_logs | S | host | user_id, entity_id (by entity), supplier_id | old/new_value text | – | COPY+H |
| supply_item_settings | S | host | – | – | (item_name, host_key) | COPY+H |
| supply_order_items | S | host (via order) | supply_order_id | – | FK | COPY |
| supply_orders | S | host | supplier_id, created_by, deleted_by | – | FK | COPY+H |
| supply_payment_receipts | S | host (via payment) | supply_payment_id, supply_order_id, uploaded_by | path (R6) | FKs | COPY |
| supply_payments | S | host (via order) | supplier_id, supply_order_id, paid_by, deleted_by | receipt_path (R6) | FK | COPY |
| supply_settings | S | host | – | – | (key, host_key) | COPY+H (the 2 differing values stay per company) |
| tasks | M | user | user_id, remarks_created_by, created_by, parent_task_id | collaborators (3.2) | – | COPY |
| upload_logs | M | user | user_id | protected_details JSON; path (R6) | – | COPY |
| upload_logs_v2 | M | user | bulk_run_id, user_id | precheck_report JSON | – | COPY |
| user_roles | S | user | user_id | role_name (string) | – | COPY |
| zk_attendance_processed | M | none (zk_user_id) | – | – | (zk_user_id, date) | COPY (R5) |
| zk_raw_attlogs | M | none | – | – | – | COPY (R5) |
| zk_raw_users | S | none | – | – | – | COPY (R5) |

Unique keys made only by MySQL-only migrations (absent from the sqlite dump, read from `information_schema` by
`--plan`): `from_jnts_2.waybill_number` (2026_05_05_060001), `jnt_shipments` unique/log keys (2026_01_27_225700),
`payment_activity_ads_manager` (2025_10_19_150654), `ads_manager_reports` keys (2025_11_07_180409), plus the index-only
migrations. Each is handled by the table's row above.

### 1.5 Counts per strategy

| Strategy | Tables |
|---|---|
| COPY (+O only) | 138 |
| COPY+H (+O and `host_scope = 'likha'`) | 38 |
| MAP (natural key) | 7 |
| SPECIAL | 14 |
| SKIP | 12 |
| **Total** | **209** |

## 2. Ids, offset and reservation

### 2.1 What gets +O
Every `id` of a copied row, every column in "Ids +O", every stored id of section 3. MAP tables give a map (source id →
target id) instead; columns pointing at a MAP table (role_id, permission_id, nav_link_id, chatblast_messages ids,
br agent/group ids, gpt video ids) are rewritten through the map, never by +O.

### 2.2 The offset must clear every table on move day
The 205,000,000 figure clears every table on 2026-12-10. Ids keep growing (chatbot_events stood at 204,969,449). `--plan`
checks per table: `target AUTO_INCREMENT + 60 days of target growth < O + source min id`, with growth from the
target's own id growth (read-only: max id now vs max id of rows 7 days old). If any table fails, the tool refuses and
prints the smallest offset that clears them all (Q1).

### 2.3 Reserving the moved range on the target (needed because the target stays live)
MySQL raises a table's AUTO_INCREMENT to `inserted id + 1` whenever an explicit id is inserted above it. Without care,
Incepxion's own new rows would take ids inside Likha's range during the copy and later Likha rows would collide.
Before the first row of a table is copied, the tool sets `ALTER TABLE t AUTO_INCREMENT = O + S + H` (in place, no rebuild;
the session's `lock_wait_timeout = 5` as in 368's migrations, retried) where S = the source's AUTO_INCREMENT and H = the
source's growth headroom until the freeze (default: 30 days of its own growth, at least 10% of S, at least 10,000).
The reserved top `O + S + H` is recorded per table. Incepxion's new rows from then on take ids above it. At the freeze
the tool refuses if any source id exceeds `S + H` (it would cross into Incepxion's new ids); `--plan` shows the margin.
After the move every table's next id is above Likha's range (new rows of both companies; cosmetic only).
Column types: every `id` and id column is checked to hold `O + S + H` (bigint everywhere it is an `id()`; an `int`
column holding a moved id must allow it, else `--plan` refuses with the column).

## 3. The remap list (every stored id)

### 3.1 Id columns
All columns in the "Ids +O" column of 1.4 and the SPECIAL rules of section 4, rewritten in PHP per batch before the
insert (`value === null ? null : value + O`, or through a MAP). 0 stays 0 where 0 means "none" (sequence_id 0 = all).

### 3.2 Ids inside values (key, JSON, text)

| # | Where | What is inside | How found | Rewrite |
|---|---|---|---|---|
| 1 | app_settings key `supply.access.user.<id>` (Support/SupplyAccess.php:25) | user id in the key | `key LIKE 'supply.access.user.%'` | key with `<id + O>`; value unchanged |
| 2 | app_settings key `meta_ads.connection.<uid>` and `.<uid>.<fb_user_id>` (MetaAds/Connections.php:13-24) | user id in the key | `key LIKE 'meta_ads.connection.%'` | the first number +O; the FB id unchanged; the value (encrypted token, R4) unchanged |
| 3 | app_settings key `company.user.<id>` (Company::USER_PREFIX) | user id | prefix | not copied from the source; the tool writes `company.user.<id + O> = likha` for every moved user |
| 4 | app_settings `ai_checker_allowed_user_ids` (Support/AiCheckerAccess.php:18) | user ids in the value | the key | target value ∪ (Likha ids + O), same format |
| 5 | app_settings `site_read.actors` (SiteRead/SiteReadActors.php:18) | user ids in the value | the key | union, same format |
| 6 | env `STAFF_FEED_BOT_USER_IDS` (services.php:425) | user ids | – | not written (env): `--plan` prints the new ids for the owner |
| 7 | page_settings `chatbot / flow_id` (ChatbotFields::RESERVED) | chatbot_flows.id | provider + key | +O (every Likha flow is copied, 4.5) |
| 8 | page_settings `adgroup / g<N>.flow_id` (Chatbot/AdGroups.php:135-145) | chatbot_flows.id | provider `adgroup`, key `/^g\d+\.flow_id$/` | +O; `<N>` is a per-page group number, unchanged |
| 9 | page_settings `created_by`, `replaced_by` | users | columns | +O |
| 10 | chatbot_flows.graph, draft_graph, chatbot_flow_versions.graph: nodes `type = sequence`, `config.sequence_id` (Chatbot/FlowGraph.php:244-248) | chatbot_sequences.id | walk nodes | +O when > 0. No other node holds one of our ids (checked: only `sequence_id`; `ad_id` is FB) |
| 11 | chatbot_events.detail JSON (written by ChatbotEvents::store/write and the runners) | keys `flow`, `sequence_id`, `reply_id`, `chat_id`, `row`, `macro_output_id`, `flow_version_id`, `setting_id`, `campaign_id`, `user_id`, `message_id` when numeric | decode per row | +O on those keys when numeric; strings (`run`, `request_id`, `send_request_id` uuids) unchanged. The build reads every writer once more and fixes the key list in a constant with a test |
| 12 | address_notes.order_ids (array of macro_output ids) and ledger (object keyed by macro_output id) (OrderEncode/NotesBuilder.php:197-207) | macro_output ids | decode | ids +O, ledger keys +O (and 4.4 for shared keys) |
| 13 | order_encodes.forbeast JSON `row` (ForbeastOrders.php:126) | macro_output.id | decode | `row` +O; `ref` unchanged (it is the ref Forbeast knows, section 5) |
| 14 | botcake_messages.dedupe_key `broadcast:<campaign id>:<page_id>:<psid>` (Services/Broadcast.php:463) | chatblast_campaigns.id | prefix `broadcast:` | the campaign id +O (else a resend of a moved broadcast would not be seen as a duplicate) |
| 15 | chatblast_campaigns.step_messages (Services/Chatblast.php:131) | chatblast_messages ids | decode | through the chatblast_messages map (4.8) |
| 16 | chat_conversations.direct_key `min:max` (ChatConversation.php:44) and `ai:<name>:<uid>` (Chat/AiPost.php:22) | user ids | pattern | both numbers +O (min/max order is kept, both moved) |
| 17 | chat_messages.reactions JSON keyed by user id (Chat/ChatMessenger.php:36) | user ids | decode | keys +O |
| 18 | users.nav_pins JSON list (Support/NavMenu.php:47-52) | nav_links ids | decode | through the nav_links map |
| 19 | tasks.collaborators, everyday_tasks.collaborators (TaskController.php:73, EverydayTaskController.php:47) | user ids when numeric | decode | numeric entries +O; names unchanged. Build confirms the format on the rehearsal copy |
| 20 | astra_messages.attachments JSON | astra_attachments ids | decode | `id` entries +O |
| 21 | br_rounds.agent_ids, br_meetings.agents_snapshot (Boardroom QuestionRounds.php:57, MeetingOrchestrator.php:118) | br_agents ids | decode | through the br_agents map |
| 22 | br_changes.target_id by target_type (Boardroom Registry.php:356) | id of the named br table | target_type | +O for our br tables |
| 23 | supply_finance_logs.entity_id by entity (Support/SupplyFinanceLog.php:34) | id of the named supply table | entity | +O |
| 24 | night_run_steps.ref_id (NightImport.php:68) | macro_import_runs / likha_import_runs | kind | +O |
| 25 | jnt_checker_run_items.matched_id | macro_output.id | column | +O |
| 26 | chatbot_reply_tags.setting_id (Chatbot/ChatbotTags.php:173) | page_settings.id | column | +O |
| 27 | botcake_send_requests.message_id (Chatbot/BotcakeSendQueue.php:101) | botcake_messages.id | column | +O |
| 28 | jnt_batch_runs.filters JSON | macro_output ids if the filter lists ids | decode | numeric `ids` entries +O (format confirmed on the copy) |
| 29 | `_all` page_settings rows (Company::ALL_PAGE) | not an id: the page name | page_name | `_all` → `_all@likha` |
| 30 | order refs `likha-mo-<id>` sent to Forbeast/TeleSMS | macro_output id | – | not rewritten anywhere: section 5 |

### 3.3 Checked and left as they are
Gateway `client_ref` (`likha-<ULID>`, `likha-p-`, `likha-fb-`: ChatbotProvider.php:103, GatewayFailover.php:48-49), AI
usage `client_ref` = request_id uuid (ChatbotAiUsage.php:123), chatbot_replies.message_ids (FB mids), botcake_psids.ad_ids
(FB), chatblast_campaigns.pages and jnt_waybill_print_runs.pages (names / a count), jnt_shipments.txlogisticid (J&T's key;
it keeps the old id inside, as J&T knows it), staff_events.ref and queue_manager_logs.details, owner_private_snapshots
payload, gsheet_deletion_runs before/after, upload_logs protected_details (history text; a stale id there only changes a
display link: listed, not rewritten). Push tag `likha-chat-<conversation id>` is not stored.

## 4. SPECIAL rules

### 4.1 users
- Every source user is copied with id +O, `created_by` +O, `nav_pins` through the nav map; password hash, remember_token
  and `password_plain` (encrypted, R4) unchanged.
- `email` is unique: the one shared address (Ai1) is renamed by hand to `+likha` / `+incepxion` before the move (spec);
  any other collision stops before the first write (`--plan` lists them, expected 0).
- For each moved user: app_settings `company.user.<id + O> = likha`.
- model_has_roles / model_has_permissions: `model_id` +O (model_type `App\Models\User` only; other types listed and
  stopped), role_id / permission_id through the MAP. user_roles: `user_id` +O, role_name as is.

### 4.2 app_settings (spec: 38 same keys, 16 differ)
Per source key, in this order:
1. `company.<slug>.name/url/mail_from_*/ref_prefix`: both servers have the same seed rows → compared, never written.
2. `company.likha.config.*` (Likha's moved env values, from its `company:import-env`): copied as is (encrypted, R4);
   a key that already exists on the target with another value stops the step.
3. Keys with ids (3.2 rows 1–5): rewritten as listed.
4. Keys in `CompanySetting::KEYS` and `meta_ads.app.*` (368 list 2.5): written as `company.likha.<key>` with Likha's
   value; the target's plain key is never touched.
5. Same key, same value on both sides: nothing written.
6. Same key, different value, not in 4: refused until the key is in the tool's committed classification list
   (`company` → write `company.likha.<key>` and add the key to `CompanySetting::KEYS` in the same release; `target` →
   Incepxion's value for both; `likha` → not allowed, it would change Incepxion). `--plan` prints them (Q3).
7. Likha-only key, not in 4: copied as the plain key (shared, the 368 default), listed by `--plan`.
Also: `company_move.*` progress rows (6.3) are the tool's own.

### 4.3 page_settings
- Every source row copied with id +O, page_name unchanged, `created_by`/`replaced_by` +O, the `flow_id` values of 3.2
  rows 7–8 +O, encrypted secret values unchanged (R4).
- `_all` rows → page_name `_all@likha` (368 1.8: `Company::allPage('likha')`).
- Company rows: one `(page_name, 'site', 'company', 'likha', active 1)` per Likha page name. The list is every distinct
  page name in Likha's page columns (page_settings.page_name, macro_output.PAGE, likha_orders/cancel_detectors/
  conversation_trackers/ads/page_day_*/page_item_settings/cpp/etc.; case-insensitive, `Company::pageKey`), so no old
  Likha row falls to Incepxion by default. `--plan` refuses if any of these names (case-insensitive) is also a page name
  in the target's data (spec: 0 shared pages; this also catches old names).
- Page ids: every page_id in Likha's chatbot/botcake tables must be in Likha's `botcake/page_id` rows, else
  `Company::ofPageId` falls to Incepxion (368 R7). `--plan` lists unmapped ids (Q7).
- `site/company` rows are system keys (`PageSettings::SYSTEM_KEYS`); the tool writes them with `source = 'company-move'`.

### 4.4 address_notes (shared library; 23,980 shared written_key)
- Likha-only written_key: COPY (id +O, order_ids and ledger keys +O, reviewed_by as is (a name)).
- Shared key: the target row stays and receives Likha's evidence through `NotesBuilder`'s own merge (the build extracts it
  as a public method; no hand-written SQL): Likha's ledger entries (keys +O, so no order is counted twice), seen and
  delivered added, order_ids joined (the builder's cap), a different answer recorded as a conflict the way the builder
  records one. Reviewed answers: the target's reviewed answer is never changed; a Likha-reviewed answer on a target row
  that is not reviewed is applied with its reviewer and date (Q4).
- Idempotent: the ledger makes a second merge a no-op.

### 4.5 chatbot_flows and chatbot_flow_versions (spec: 25 same names, all differ)
- Every Likha flow is copied with id +O (no flow is mapped, because none of the same-name flows is identical; if
  `--plan` finds an identical one it is still copied, so its versions and replies stay attached to one flow).
- Name collision → `<name> (Likha)`; if that is taken too, `(Likha 2)`, … Unique `template_code` collision → the Likha copy's
  template_code gets `-likha` (listed).
- graph/draft_graph: sequence ids +O (3.2 row 10). updated_by/published_by +O.
- chatbot_flow_versions: all copied, `flow_id` +O, graph remapped, published_by +O.

### 4.6 chatbot_sequences and chatbot_sequence_steps
Same as flows: every Likha sequence copied with +O, name collision → ` (Likha)`. Steps: `sequence_id` +O, `flow_id` +O.
Subscriptions (1.4) follow.

### 4.7 macro_output
COPY with id +O (XL; no column holds another of our ids). Its old refs: section 5. Its id range is recorded as
`company.likha.moved.macro_output` = `{"offset": O, "top": O + max source id}` for the ref rule.

### 4.8 chatblast_messages (spec: 15 identical)
Same name and same `versions` → MAP to the target's row. Same name, different content → copy as `<name> (Likha)`.
Likha-only → COPY. Every reference (chatblast_campaigns.step_messages, botcake_messages through campaigns) uses the map.

### 4.9 br_agents and br_groups
br_agents: same `handle` and same settings → MAP; same handle, different → copy with handle `<handle>-likha`; Likha-only
→ COPY. br_groups (no unique key): copied; `is_default = 1` only kept when the target has no default group (listed).
br_credentials, br_group_agents, br_meeting_agents follow the agent/group maps.

### 4.10 model_has_roles, model_has_permissions
See 4.1. A role that exists only on Likha is created first (MAP's COPY branch), with its role_has_permissions.

## 5. Old order refs (`likha-mo-<old id>`)

Facts from the code: refs are only sent, never parsed from an inbound call. `ForbeastOrders::ref()` (ForbeastOrders.php:83-86)
builds `<site>-mo-<row id>` for Forbeast (queued with the row's id and a version, so every later update of the same
order replaces it there) and TeleSMS uses the same ref as `external_id` (TelesmsOrders.php:514). So "keep resolving" means:
after the move, any update or resend of a moved order must carry the old ref, or Forbeast/TeleSMS would see a new order.

Rule (built in the build run, tested):
- `ForbeastOrders::ref($id)`: when the row's company has `company.<co>.moved.macro_output` and `offset < id <= top`, the
  ref uses `id - offset`. New Likha rows (ids above the reserved top) use their own id; they can never equal an old ref
  (old ids are below O, new ids above O + S).
- `ForbeastOrders::rowIdOfRef('likha-mo-<n>')`: the reverse (`n + offset` when `n <= top - offset` for that company),
  used by the Forbeast/TeleSMS status screens (OrderEncodeForbeastController.php:42, OrderEncodeTelesmsController.php:47)
  and by any future inbound callback.
- order_encodes.forbeast `ref` is copied unchanged (3.2 row 13), so the resume/probe jobs (`order-encode:forbeast-resume`,
  `telesms:orders-resume`) continue the same orders.
- J&T: `txlogisticid` keeps the old id inside (J&T's own key); the shipment row points at the new macro_output id.
Tests: a moved row sends `likha-mo-<old>`; a new Likha row sends its id; an Incepxion row is unchanged; the reverse
lookup finds the moved row; a TeleSMS resend of a moved order carries the old external_id.

## 6. Order, batches, resume, idempotence, live guard

### 6.1 Commands
`php artisan company:move --plan` (read-only on both sides), `company:move --copy [--table=…]`, `company:move --delta`
(the freeze pass), `company:move --verify`, all with `--from=likha` (the company whose source is moved). Writes need the
live guard (6.5).

### 6.2 Table order (parents first; real foreign keys exist on checklist_*, finance_transactions, supply_*, playbook_*,
jnt_checker_*, likha_import_run_sheets, nav_link_role_visibility, model_has_*, role_has_permissions, page_jnt_mappings,
item_category_assignments, botcake_psid_import_events, chatbot_sequence_*, employee_profiles, everyday_tasks)
1. Preflight: guard, schema equality, offset and reservation checks, collision counts (refuses on any blocker).
2. MAP tables: roles, permissions, role_has_permissions (Likha-only roles), nav_links, nav_link_role_visibility,
   br_model_capabilities, prompt_generator_settings.
3. users → model_has_roles, model_has_permissions, user_roles, employee_profiles.
4. app_settings (4.2).
5. Shared library: chatbot_sequences → chatbot_flows → chatbot_flow_versions → chatbot_sequence_steps; chatblast_messages.
6. page_settings (+ company rows, `_all@likha`).
7. host tables, parents first: suppliers → supply_orders → supply_order_items, supply_payments → supply_payment_receipts,
   supply_finance_logs; item_categories → item_category_assignments; item_supplier_quotes → item_supplier_quote_history;
   finance_categories → finance_transactions; jnt_accounts → page_jnt_mappings; chatblast_campaigns; the rest.
8. Small user/none tables (checklist, tasks, chat, astra, br_*, playbook, runs and settings of the importers).
9. Orders: macro_output → macro_output_telesms, order_encodes, ai_checker_logs, flow_webhook_sends, jnt_batch_runs →
   jnt_shipments → jnt_api_logs, jnt_waybill_print_runs → items, jnt_checker_*, night_run_steps → night_astra_rows,
   likha_orders, cancel_detectors, conversation_trackers, upload/bulk runs → from_jnts, from_jnts_2, J&T scans.
10. Chat: botcake_chats → chatbot_replies → chatbot_reply_tags; chatbot_events; botcake_messages → botcake_send_requests;
    chatbot_ai_requests, chatbot_waits, chatbot_sequence_subscriptions, chatbot_customer_values, chatbot_comment_events,
    chatbot_content_answers, botcake_psid_* and botcake_psids.
11. Ads and page reports (ads_manager_reports, ad_*, page_day_*, cpp, daily_page_primary_item, page_item_settings*).
12. address_notes (4.4) last (it only adds evidence).

### 6.3 Batches
- Source reads are plain id-range SELECTs: `WHERE id > :last AND id <= :upper ORDER BY id LIMIT :n`, with
  `MAX_EXECUTION_TIME` 15 s and the source session `READ ONLY` (no CTAS, no temporary tables on the source, nothing
  that locks). `:upper` = the table's watermark W (the source max id when its copy started).
- Batch size per table from the row width: 5,000 rows for wide/JSON tables, 20,000 for narrow ones; halved
  automatically when a batch takes > 10 s.
- Target writes: one transaction per batch: multi-row INSERT with explicit ids + the progress row
  `app_settings company_move.likha.<table>` = `{"phase":…, "w":W, "last":…, "rows":…, "secs":…}` in the same
  transaction, so a stop at any point resumes at the last committed batch.
- Throttle: `--sleep-ms` between batches and a stop when the target's replication/IO lag or the process list shows
  long waits (rehearsal decides the defaults).

### 6.4 Resume and idempotence
- Resume: read the progress row, continue after `last`.
- Running twice adds nothing: before each batch insert, the tool reads which target ids of the batch already exist
  (`WHERE id IN (…)` inside the moved range) and inserts only the missing ones; a row that exists but differs is reported
  by `--verify`, not overwritten. Map tables, settings and page rows are upserts by key with "already equal → no write".
- No INSERT IGNORE: a unique-key collision is an error that stops the table with the rows listed.

### 6.5 Live guard and safety
- Writing commands refuse unless `--target-is-copy` or `--confirm-live=<token>`.
- `--target-is-copy` also needs the marker row `company_move.is_copy = 1` on the target (written by the rehearsal setup,
  never on the live database), so a mistaken flag against the live target fails.
- `--plan` prints the token = a short hash of (source host+database, target host+database, O, every table's source max
  id and reserved top, the date). It is valid for that day and only while those inputs match, so a token from a
  rehearsal or from yesterday does not open a live run.
- The source connection: a separate MySQL user with SELECT only (recommended; the deployer sets it up), plus
  `SET SESSION TRANSACTION READ ONLY`; the tool refuses if source and target are the same server and database.
- One writer class does every target write and asserts: an insert's id is in the table's moved range; an update or
  delete touches only ids in the moved range; a settings/page write uses only the keys of section 4 (`company.likha.*`,
  `company.user.<moved id>`, `company_move.*`, the listed id-bearing keys, `site/company` rows of Likha pages,
  `_all@likha`). S-372.F tests drive it with out-of-range writes and expect refusals.

### 6.6 The freeze pass (`--delta`)
*Superseded by section 10 (no long write freeze): the commands are `--phase=setup|recent|history|resync`, and the
freeze pass became `--phase=resync --since=…`.*

Run during the Likha write freeze (7.3):
1. Rows with id > W: copied as in 6.3.
2. Updated rows: tables with `updated_at`: source rows with `updated_at >= copy start − 10 min` and id ≤ W are re-read
   and written over their moved copy (UPDATE by moved id; only moved ids).
3. Small tables (S, and every table without `updated_at` that changes: model_has_roles, chatbot_waits, …): full diff by
   id → insert missing, update different, delete moved copies whose source row is gone.
4. Big insert-only tables (chatbot_events, botcake_chats, staff_events): deletions on the source are prunes; mirrored by
   chunk counts (100,000 ids): a chunk whose counts differ is diffed by id and the moved copies of gone rows are deleted.
5. Settings, page rows, address_notes and the user company rows are re-run (idempotent).

## 7. Verification, rehearsal, timing

### 7.1 Verification per table (`--verify`, also run after each table in `--copy`)
- **Count**: source rows that the strategy copies (e.g. host tables without `incepxion` rows, minus the counted skips)
  = target rows in the moved range.
- **Id range**: source min/max + O = target min/max in the moved range.
- **Checksum**: per 100,000-id chunk, `SUM(CRC32(CONCAT_WS('|', cols)))` on the source and the same on the target with
  the remapped columns turned back (`col - O`, map reversed, host_scope ignored). JSON columns with remapped paths are
  excluded from the SQL checksum and checked in PHP on a sample of 1,000 rows per table (decode, reverse the remap,
  compare).
- **References**: for every id column pointing into a moved table, the count of moved rows whose reference is missing on
  the target = 0.
- **Company**: every Likha page name has its `site/company = likha` row; every moved page id maps; every moved user has
  `company.user.<id> = likha`; every COPY+H row is `likha`.
- **Others untouched**: on a copy, a before/after checksum of every target row outside the moved ranges (all tables);
  live, the writer's range assertions (6.5) plus the counts of target rows below O for small tables before and after.
- **Encrypted values** (R4): every encrypted column decrypts on the target for a sample of each table.
- MAP/SPECIAL tables: every Likha natural key has its target row; the differences `--plan` listed are unchanged.

### 7.2 Rehearsal on copies of both databases
Needs from the owner/deployer (out of this spec's scope): two MySQL 8 copies from snapshots taken close together
(Likha → "source copy", Incepxion → "target copy") on a server like the live target (same instance class and disk), a
SELECT-only user on the source copy, and the marker row on the target copy.
1. `company:move --plan` → save the output (counts, collisions, blockers, estimates). Fix blockers (Q answers, renames).
2. `--copy --target-is-copy` for all tables; the progress rows record seconds and rows per table.
3. Stop it mid-way in a big table (kill), run again: it resumes; the final counts are the same.
4. Run `--copy` again: "inserted 0" on every table.
5. Simulate the live gap: a script writes on the source copy (inserts in every table kind, updates of rows with
   updated_at, deletes in small tables, a prune in chatbot_events), then `--delta`, then `--verify`: all match.
6. App check on the target copy (APP_COMPANY=incepxion, APP_COMPANY_ROWS=true, outbound calls off): a moved Likha user
   signs in and sees Likha pages, orders, COGS, settings; an Incepxion user sees none of them; a moved order's ref is
   `likha-mo-<old id>`; a new Likha order gets a new id above the reserve; Likha flows and sequences open and run in the
   flow builder test.
7. Redo 2–5 once from fresh copies with the final settings: this is the timing run.

### 7.3 Measuring the live run and the freeze window
- Copy time T_copy = Σ (rows_t / rate_t) from the timing run (rate per table, rows/s on the live-like server).
  Likha stays live during it.
- Live write rates: read-only counts on Likha (the diagnostician, bounded queries): per table, new ids per hour and
  rows with `updated_at` in the last hour, at the busiest hour of a normal day.
- Freeze window ≈ (new + updated rows during T_gap) / rate_t + the small-table diffs + `--verify` + the app checks,
  where T_gap is the time since the last delta pass. Plan two passes: a `--delta` while Likha is still live (right
  after the bulk copy) shrinks T_gap to the time of that pass; then the freeze and a final `--delta`. The rehearsal's
  step 5 measures the delta rate.
- The freeze itself (cutover spec owns the steps): Likha in maintenance mode, its scheduler and pools stopped, queues
  drained (jobs, pending botcake_send_requests and chatbot_ai_requests = 0), final `--delta`, `--verify`, then the
  cutover. Target writes go on; Incepxion is never frozen.

## 8. Risks

- R1 **Offset too small on move day** (chatbot_events near 205M). Checked per table by `--plan` (2.2); Q1.
- R2 **Incepxion's own inserts inside Likha's range** during the copy. Prevented by the AUTO_INCREMENT reservation
  (2.3); the ALTER waits at most 5 s for a lock and retries; tested on the rehearsal while the copy app writes.
- R3 **Silent loss on unique keys**: no IGNORE anywhere; every expected collision class has a written rule above, every
  other one stops the table.
- R4 **Values encrypted with Likha's APP_KEY** (page_settings secrets, `company.likha.config.*`, meta_ads connections
  and app values, users.password_plain, br credentials/payment accounts/changes, webhook destinations, table sources,
  Botcake accounts): copied byte for byte, so the target must be able to decrypt them (Q6).
- R5 **Tables with no company key** (settings and run tables of the sheet importers, zk_*/hr_employee_schedules,
  sender_addresses, playbook_*, gsheet_groups, card_statements, from_jnts by sender) show both companies' rows on one
  server until 368b filters them; two unique keys block a second company's future rows: `chatblast_campaigns.kind` (368b
  widens it) and `night_run_steps (night_date, kind)` (not in 368). The tool refuses until both include the company.
- R6 **Files**: rows point to files on Likha's disk (astra, checklist, supply receipts, item images, playbook, J&T labels,
  upload logs, chat attachments). The move copies rows only; `--plan` prints every path column with the paths that exist
  in both companies' rows (same relative path = a collision on one disk). Copying the files is a cutover step.
- R7 **Load on live databases**: source reads are id-range SELECTs with a time cap; target inserts append at the end of
  each primary key; the throttle and the timing run set the pace. Disk: the target grows by Likha's size plus indexes
  (spec: about 300 GB combined, the volume grows to 500 GB by itself); `--plan` prints the source's data+index size.

## 9. Questions (recommended answer in brackets)

1. **Offset.** Keep +205,000,000, with `--plan` refusing when any target table (with 60 days of growth) reaches
   `O + source min id`? chatbot_events stood at 204,969,449 on Dec 10, so it may already fail. [Make O a tool option,
   default 1,000,000,000: it clears every table for years, fits a signed int column (≤ 2,147,483,647 with Likha's
   ids added) and changes nothing else in this plan.]
2. **Old refs.** Moved orders keep sending `likha-mo-<old id>` (ref = id − O inside the recorded moved range) and a
   reverse lookup is added for any inbound or screen use; no change on Forbeast or TeleSMS. [Yes]
3. **Differing app_settings keys outside 368's per-company list** (and prompt_generator_settings): the tool refuses
   until each key is classified once in a committed list: `company` (becomes per company; the key joins
   `CompanySetting::KEYS` in this release) or `target` (Incepxion's value for both). [Yes; `--plan` on the rehearsal
   prints them and the owner classifies them in one list.]
4. **address_notes shared keys.** Target row stays; Likha's evidence merged through the builder (no double count);
   the target's reviewed answer is never changed, a Likha-reviewed answer fills a target note that is not reviewed. [Yes]
5. **Same-name shared items.** Every Likha flow and sequence is copied (` (Likha)` on a name clash, template_code
   `-likha`); chatblast messages and Boardroom agents map when identical and are copied with the suffix when not; roles
   and nav links map by name/key with Incepxion's permissions and visibility winning (differences listed). [Yes]
6. **Likha's encrypted values.** Add Likha's APP_KEY to the target's `APP_PREVIOUS_KEYS` (Laravel 12, `config/app.php`
   `previous_keys`) before the move, so the copied values decrypt unchanged; re-encrypting with the target key can be a
   later, separate command. The owner edits the env. [Yes; the tool refuses to start when a sample encrypted value
   from the source does not decrypt on the target.]
7. **Page names and ids without a company row.** The move writes `site/company = likha` for every Likha page name found
   in any page column (not only the active pages), and refuses while a Likha page id in the chat tables has no
   `botcake/page_id` row; 368b makes `Company::ofPageId` read inactive `botcake/page_id` rows too, so old ids map. [Yes]

**Answers (reviewer, 2026-12-11).** 1–5 and 7: yes as recommended. 6 changed: no key in env. Spec 371 delivers the
source server's APP_KEY sealed to the target as a file under `storage/app/company-transfer/` (mode 600); the tool reads
it through 371's reader `App\Support\CompanyTransfer\SourceAppKey::for($slug)` (file `source-app-key-<slug>`; a stub
with that signature until 371 is merged) and `App\Support\CompanyMove\SourceAppKey`, decrypts
source-encrypted values with it and encrypts them again with the target's key while copying, never printing them, and
refuses to copy encrypted columns while the file is missing or unusable.

## 10. Phases and switch (owner, 2026-12-11: no long write freeze)

Replaces the freeze of 6.6 and 7.3. Likha's pages switch to the target early, the bot keeps replying there, and
Likha's history is backfilled while both servers are live. Every phase is `php artisan company:move --from=likha
--phase=<name>` with the live guard of 6.5 (`--target-is-copy` on a copy, `--confirm-live=<token>` on the live target;
the token is printed by `--plan` and covers both databases, the company, the offset and the day). Before each phase the
plan runs again and any blocker stops it.

| Step | What | Who | Runs for |
|---|---|---|---|
| 0 | `--plan`: tables, phases, row estimates, new AUTO_INCREMENT per table, blockers | tool (read-only) | minutes |
| 1 | `--phase=setup`: everything the bot, encode and screens need from minute one; writes `company.likha.active = 0` | tool | minutes |
| 2 | `--phase=recent --days=60`: the rows that decide replies and checks right after the switch | tool | minutes |
| 3 | Switch: incepxionbot and DNS pointed at the target by hand, then `php artisan company:activate likha` (spec 368c) and a restart of the scheduler and workers | owner | minutes |
| 4 | `--phase=history [--max-rows-per-second=N]`: everything else, all ids, resumable | tool | hours |
| 5 | `--phase=resync --since=<time step 4 started>`: rows changed or deleted on the source since, and new ones | tool | minutes to an hour |
| 6 | `--verify` | tool (read-only) | as history |

### 10.1 Inactive company (built by spec 368c, slice 1)
368c owns `app/Support/Company*.php` and the schedule loop. Its contract: the row `company.<slug>.active` in app_settings
(`'1'`/`'0'`). A missing row means active for the server's default company and inactive for any other company.
`Company::active(): array` and `Company::served()` return only active companies. The commands are
`company:activate <slug>` and `company:deactivate <slug>`.
372's only part: `--phase=setup` writes `company.<slug>.active = '0'` when the row is missing. The move never writes
`'1'`, never changes an existing row, and never copies the source's own `company.*.active` rows.

### 10.2 Reservation before the first row
`start()` of each table runs before its first moved row lands in any phase: it records the table's watermark and top
(`offset + max(source max id, source AUTO_INCREMENT − 1) + max(10 % of that, 10,000)`) in the progress row and moves
the target's AUTO_INCREMENT to top + 1 (MySQL `ALTER TABLE … AUTO_INCREMENT`, lock_wait_timeout 5 s; sqlite
`sqlite_sequence`). `macro_output_telesms` (key = order id) uses the range of `macro_output`. `--plan` prints the new
AUTO_INCREMENT per table and refuses when the target already has ids in the range, when the target's AUTO_INCREMENT is
already past the offset, or when the top (or a moved id stored in another table's id column) would overflow the
column type (int 2,147,483,647; unsigned 4,294,967,295; bigint). A source row above the top (more growth than the
margin) stops its table with a message; raise `COMPANY_MOVE_HEADROOM_*` before the first run on the live target.

### 10.3 Tables per phase (209 tables: 12 skipped)

**setup (in copy order):** the 6 map tables (roles, permissions, nav_links, br_model_capabilities,
prompt_generator_settings, gpt_video_analyses) and the special map tables (chatblast_messages, br_agents); the user
tables (users, model_has_roles, model_has_permissions, role_has_permissions, user_roles, employee_profiles,
nav_link_role_visibility); app_settings (4.2, with the user company rows and `company.likha.active = 0`); flows and
sequences (chatbot_flows, chatbot_flow_versions, chatbot_sequences, chatbot_sequence_steps, conversation_flow_contents);
page_settings (with the page company rows); every host table except the 7 logs below (items, categories, class rules,
images, quotes, type mappings, COGS, stock-ins, suppliers and supply rows, finance categories and balances, fees,
whitelists and blacklists, ad and J&T accounts, sheet settings, chatblast_campaigns); the setup copies of the 25 plain
tables in `Phases::SETUP_COPY` (supply order items and payments, page J&T and sender mappings, sender addresses,
checker/tracker/detector/PSID settings, page item settings, primary items, schedules, sheet groups, campaign
assignments, pancake ids, br_groups and br_group_agents). About 90 tables, all S or M.

**recent (`Phases::RECENT`, cutoff = now − N days, default 60):**

| Table | Rows | Why |
|---|---|---|
| macro_output | ids from the first created_at ≥ cutoff | the orders the bot, encode, J&T and TeleSMS act on now |
| macro_output_telesms | order ids ≥ the first recent order | TeleSMS state of those orders (no double send) |
| order_encodes | from the first created_at ≥ cutoff | encode state and compare of open chats; Forbeast sends |
| jnt_shipments | from created_at ≥ cutoff, order ≥ first recent order | waybills of those orders (no second booking) |
| likha_orders | from created_at ≥ cutoff | the import's dedupe of recent orders |
| from_jnts | from created_at ≥ cutoff | J&T status of recent waybills (chatblast status checks, RTS screens) |
| botcake_messages | from created_at ≥ cutoff | one message per waybill per day, broadcast dedupe keys |
| botcake_chats | from received_at ≥ cutoff | the conversation the AI and flows read back |
| chatbot_customer_values | updated_at ≥ cutoff (id-window scan) | botfields of the conversations that are open |
| botcake_psids | updated_at ≥ cutoff (id-window scan) | customer and PSID lookups of recent buyers |
| chatbot_waits | dispatched_at is null (scan) | waits still open: resumed on the target |
| chatbot_sequence_subscriptions | status active or paused (scan) | sequence runs still open |
| address_notes | all | the encode's address library (merge rule 4.4) |

The id of "the first row on or after the cutoff" is found by binary search on the primary key (about 30 point reads
per table), so the copy reads only that id range; scanned tables are read in id windows of 50,000. Rows are not
picked again by history (same moved id).

**history:** every moved table in copy order, all ids from the source's min to its current max; rows that setup or
recent wrote are left alone (the moved id exists). This includes the 7 host logs (item_edit_logs,
item_hold_snapshots, hold_snapshot_logs, night_run_steps, offline_ads, payment_activity_ads_manager,
finance_transactions) and every chat, ads, Boardroom, checklist, HR, import and J&T table.

**resync:** the same tables; per id chunk of 10,000: moved rows whose source row is gone are deleted, source rows with
`updated_at ≥ --since` (every row of S/M tables without updated_at) that differ are written over their moved copy,
new source rows are copied. A moved row the target changed after `--since` (its updated_at is later) is neither
overwritten nor deleted: the target's version wins and the row is counted as a conflict. app_settings adds missing
keys only (no overwrite of settings the target may have changed after the switch).

### 10.4 Row estimates (`--plan`)
"source rows": MySQL `information_schema.TABLES.TABLE_ROWS` (the server's own estimate, no scan; InnoDB is within
about 10 %), count(*) on other drivers. "recent rows" for the `since` tables: source max id − the first recent id + 1
(an upper bound; gaps from deletes make it smaller). Scanned tables show `scan` (their count needs a scan; take the
rehearsal's number), address_notes `all`. Time per phase = rows ÷ the rows per second the rehearsal measured per
table (progress rows keep `rows` and `secs`).

### 10.5 Both servers live: what keeps history safe
- **Unique keys held by the target's own new rows.** After the switch the bot writes Likha rows on the target (a
  botfield, a wait, a sequence run, a page setting) that can share a unique key with an older source row. In history and
  resync a batch that hits a unique key is retried row by row; a row whose key is held by a target row outside the moved
  range is left out and counted as `kept` (the target's newer row wins); a hit on a moved row stops the table.
  `--verify` reports such rows as kept, not missing.
- **Throttle:** `--max-rows-per-second=N` sleeps after each batch to keep the rate.
- **Lock waits:** a batch that waits on a lock (MySQL 1205/1213) is retried after 2, 4, 8, 16 and 32 s, then the run
  stops cleanly (rerun to resume). Each batch is one short transaction.
- **Stop and resume:** `company:move --from=likha --stop` sets `company_move.likha.stop = 1`; the running copy ends
  after its current batch. Every run clears the flag and continues after the last committed batch.
- **Order of history:** copy order (parents first), so foreign keys hold; recent copies only children whose parents
  (users, flows, sequences) are setup tables.
