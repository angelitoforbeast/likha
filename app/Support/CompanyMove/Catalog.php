<?php

namespace App\Support\CompanyMove;

/**
 * Spec 372: every table of the schema, in copy order (parents first), with its strategy. The plan
 * (docs/plans/372-company-data-move.md, section 1) explains each row; CatalogTest keeps this list equal to the schema.
 *
 * Entry: [strategy, size, ids, options]
 * - strategy: copy (ids + offset), host (copy + host_scope = the moved company), map (same thing on both sides: the
 *   target's row; others copied), special (own code in Specials), skip (never copied).
 * - size: S, M, L, XL (rows; L and XL are read in id ranges only and skip the slow checks).
 * - ids: [column => table it points at]. A column pointing at a map table is rewritten through the map, else + offset.
 * - options: pk (primary key, default id), json ([column => JsonRemaps method]), rows ([Rows method]), enc (columns
 *   that may hold values encrypted with the source app key), keep (integer columns that are not our ids: FB, Botcake,
 *   J&T, counters), skip_on ([columns]: a source row whose value already exists on the target is skipped, the
 *   target's row stays), key / same / differ (map tables: natural key, the columns that must match, what to do when
 *   they do not), keep_moved (only rows whose column points at a copied row), insert_only (rows are never updated),
 *   pages ([page name columns]), page_ids ([Facebook page id columns]), shared_pages ([page name columns]: page-level
 *   rows with no company column; a source row on a shared channel name (SharedChannels) is left out and the target's
 *   rows for that name stay), drop_empty ([columns] only the source may have, that no code reads: left out when the
 *   target has no such column, and only while every source value is NULL; --plan refuses otherwise), report_unmoved
 *   (with keep_moved: the source rows whose column points at a row the target shares are left out and counted in --plan
 *   and in the phase output: "<table>: N left out (<ref> shared with <target company>)"). never ([columns] always
 *   written as NULL on the target, whatever the source holds: users.password_plain, as no password copy is kept, spec 379).
 */
class Catalog
{
    public const STRATEGIES = ['copy', 'host', 'map', 'special', 'skip'];

    /** @return array<string, array{0: string, 1: string, 2: array<string, string>, 3: array<string, mixed>}> */
    public static function tables(): array
    {
        $u = 'users';

        return [
            // ---- server-only and work tables: never copied
            'cache' => ['skip', 'S', [], []],
            'cache_locks' => ['skip', 'S', [], []],
            'jobs' => ['skip', 'M', [], []],
            'job_batches' => ['skip', 'S', [], []],
            'failed_jobs' => ['skip', 'M', [], []],
            'migrations' => ['skip', 'S', [], []],
            'sessions' => ['skip', 'M', ['user_id' => $u], []],
            'password_reset_tokens' => ['skip', 'S', [], []],
            'from_jnts_2_staging' => ['skip', 'L', ['bulk_run_id' => 'bulk_upload_runs', 'upload_log_id' => 'upload_logs_v2'], []],
            'from_jnts_2_winners' => ['skip', 'L', ['bulk_run_id' => 'bulk_upload_runs'], []],
            'import_statuses' => ['skip', 'S', [], []],
            // security list: never written by an unattended tool (owner's rule). 368e-1 made it per company (host_scope,
            // unique (ip_address, host_key)); --plan lists the moved company's IPs for the owner to add on the per-company screen.
            'allowed_ips' => ['skip', 'S', ['created_by' => $u], []],

            // ---- shared by a natural key
            'roles' => ['map', 'S', [], ['key' => ['name', 'guard_name']]],
            'permissions' => ['map', 'S', [], ['key' => ['name', 'guard_name']]],
            'nav_links' => ['map', 'S', [], ['key' => ['key']]],
            'br_model_capabilities' => ['map', 'S', [], ['key' => ['provider', 'model']]],
            'prompt_generator_settings' => ['map', 'S', [], ['key' => ['key'], 'same' => ['value'], 'differ' => 'classify']],
            'chatblast_messages' => ['special', 'S', [], ['key' => ['name'], 'same' => ['versions'], 'differ' => 'suffix:name']],
            'br_agents' => ['special', 'S', [], ['key' => ['handle'], 'same' => ['display_name', 'role_type', 'description', 'instructions', 'provider', 'model', 'settings', 'enabled', 'archived_at'], 'differ' => 'suffix:handle']],
            'gpt_video_analyses' => ['host', 'S', ['uploaded_by_user_id' => $u], []], // 368c-s4: unique (file_sha256, host_key), one row per company: no longer mapped
            'role_has_permissions' => ['special', 'S', ['permission_id' => 'permissions', 'role_id' => 'roles'], ['pk' => null]],
            'nav_link_role_visibility' => ['copy', 'S', ['nav_link_id' => 'nav_links'], ['keep_moved' => 'nav_link_id']],

            // ---- users and what hangs on them
            'users' => ['special', 'S', ['created_by' => $u], ['json' => ['nav_pins' => 'navPins'], 'never' => ['password_plain']]], // spec 379: no password copy is carried
            'model_has_roles' => ['special', 'S', ['role_id' => 'roles', 'model_id' => $u], ['pk' => null]],
            'model_has_permissions' => ['special', 'S', ['permission_id' => 'permissions', 'model_id' => $u], ['pk' => null]],
            'user_roles' => ['copy', 'S', ['user_id' => $u], ['keep' => ['role_level']]],
            'employee_profiles' => ['copy', 'S', ['user_id' => $u, 'supervisor_id' => $u], []],
            'app_settings' => ['special', 'S', [], []],

            // ---- the shared flow library
            'chatbot_sequences' => ['special', 'S', [], ['differ' => 'suffix:name']],
            'chatbot_flows' => ['special', 'S', ['updated_by' => $u, 'published_by' => $u], ['json' => ['graph' => 'flowGraph', 'draft_graph' => 'flowGraph'], 'keep' => ['draft_version'], 'differ' => 'suffix:name']],
            'chatbot_flow_versions' => ['copy', 'M', ['flow_id' => 'chatbot_flows', 'published_by' => $u], ['json' => ['graph' => 'flowGraph']]],
            'chatbot_sequence_steps' => ['copy', 'S', ['sequence_id' => 'chatbot_sequences', 'flow_id' => 'chatbot_flows'], []],

            // ---- page settings
            'page_settings' => ['special', 'M', ['created_by' => $u, 'replaced_by' => $u], ['rows' => ['pageSettingValue'], 'enc' => ['value'], 'pages' => ['page_name'], 'shared_pages' => ['page_name']]],

            // ---- per-company small tables (host_scope)
            'suppliers' => ['host', 'S', ['created_by' => $u], []],
            'supply_orders' => ['host', 'S', ['supplier_id' => 'suppliers', 'created_by' => $u, 'deleted_by' => $u], []],
            'supply_order_items' => ['copy', 'S', ['supply_order_id' => 'supply_orders'], []],
            'supply_payments' => ['copy', 'S', ['supplier_id' => 'suppliers', 'supply_order_id' => 'supply_orders', 'paid_by' => $u, 'deleted_by' => $u], []],
            'supply_payment_receipts' => ['copy', 'S', ['supply_payment_id' => 'supply_payments', 'supply_order_id' => 'supply_orders', 'uploaded_by' => $u], []],
            'supply_finance_logs' => ['host', 'S', ['user_id' => $u, 'supplier_id' => 'suppliers', 'entity_id' => 'supply_orders'], []], // entity_id: a supply row of any kind, all + offset
            'supply_item_settings' => ['host', 'S', [], ['keep' => ['palugit_override']]],
            'supply_settings' => ['host', 'S', [], []],
            'supply_excluded_pages' => ['copy', 'S', [], ['pages' => ['page_name'], 'shared_pages' => ['page_name']]],
            'item_categories' => ['host', 'S', [], []],
            'item_category_assignments' => ['host', 'S', ['category_id' => 'item_categories', 'updated_by' => $u], []],
            'item_class_rules' => ['host', 'S', [], []],
            'item_class_thresholds' => ['host', 'S', [], []],
            'item_edit_logs' => ['host', 'M', ['user_id' => $u], ['pages' => ['page_name']]],
            // Spec 419 amendment 3: the org chart and role history (its company column names the company).
            'org_change_logs' => ['copy', 'S', ['actor_id' => $u, 'user_id' => $u], ['insert_only' => true]],
            'item_hold_snapshots' => ['host', 'M', [], []],
            'item_images' => ['host', 'S', ['updated_by' => $u], []],
            'item_supplier_quotes' => ['host', 'S', ['supplier_id' => 'suppliers', 'updated_by' => $u], []],
            'item_supplier_quote_history' => ['host', 'S', ['quote_id' => 'item_supplier_quotes', 'supplier_id' => 'suppliers', 'updated_by' => $u], []],
            'item_type_mappings' => ['host', 'S', [], []],
            'hold_snapshot_logs' => ['host', 'S', [], []],
            'nexus_stock_ins' => ['host', 'S', [], []],
            'cogs' => ['host', 'M', [], []],
            'cogs_ceo' => ['host', 'M', [], []],
            'finance_categories' => ['host', 'S', [], []],
            'finance_transactions' => ['host', 'M', ['category_id' => 'finance_categories', 'created_by' => $u], []],
            'finance_balances' => ['host', 'S', [], []],
            'finance_capital' => ['host', 'S', ['created_by' => $u], []],
            'finance_payables' => ['host', 'S', ['created_by' => $u], []],
            'finance_receivables' => ['host', 'S', ['created_by' => $u], []],
            'fee_settings' => ['host', 'S', [], []],
            'phone_whitelist' => ['host', 'S', ['created_by' => $u], []],
            'keyword_blacklist' => ['host', 'S', ['created_by' => $u], []],
            'address_keyword_blacklist' => ['host', 'S', ['created_by' => $u], []],
            'fbname_blacklist' => ['host', 'S', ['created_by' => $u], []],
            'ad_accounts' => ['host', 'S', ['created_by' => $u, 'replaced_by' => $u], []],
            'jnt_accounts' => ['host', 'S', [], ['keep' => ['pickup_days_offset']]],
            'page_jnt_mappings' => ['host', 'S', ['jnt_account_id' => 'jnt_accounts'], ['pages' => ['page']]],
            'likha_order_settings' => ['host', 'S', [], []],
            'macro_gsheet_settings' => ['host', 'S', [], []],
            'gsheet_settings' => ['host', 'S', [], []],
            'offline_ads' => ['host', 'M', [], []],
            'payment_activity_ads_manager' => ['host', 'M', [], []],
            'chatblast_campaigns' => ['host', 'S', ['mode_changed_by' => $u], ['json' => ['step_messages' => 'stepMessages'], 'keep' => ['window_days', 'daily_cap']]],

            // ---- small tables of users and of the importers
            'access_records' => ['copy', 'L', ['user_id' => $u], ['keep' => ['hits']]],
            'astra_conversations' => ['copy', 'M', ['user_id' => $u], ['keep' => ['max_output_tokens']]],
            'astra_messages' => ['copy', 'M', ['conversation_id' => 'astra_conversations', 'user_id' => $u], ['json' => ['attachments' => 'astraAttachments'], 'keep' => ['duration_ms']]],
            'astra_attachments' => ['copy', 'M', ['user_id' => $u, 'conversation_id' => 'astra_conversations', 'message_id' => 'astra_messages'], ['keep' => ['size']]],
            'barcode_print_logs' => ['copy', 'S', ['user_id' => $u], ['keep' => ['bundle_count', 'waybill_count']]],
            'br_groups' => ['special', 'S', [], ['rows' => ['brGroupDefault']]],
            'br_group_agents' => ['copy', 'S', ['group_id' => 'br_groups', 'agent_id' => 'br_agents'], ['keep' => ['sort_order']]],
            // a credential never attaches to an agent shared with the target (the target's agent keeps its own keys);
            // report_unmoved (owner, 2026-12-14, "1 muna": the boardroom stays global for the move): such a row is left out
            // and counted, the target's agent and its credentials serve both companies; a per-company boardroom is its own spec
            'br_credentials' => ['copy', 'S', ['agent_id' => 'br_agents', 'updated_by' => $u], ['enc' => ['secret_encrypted'], 'keep_moved' => 'agent_id', 'report_unmoved' => true]],
            'br_projects' => ['copy', 'S', ['user_id' => $u], []],
            'br_meetings' => ['copy', 'S', ['project_id' => 'br_projects', 'user_id' => $u, 'group_id' => 'br_groups'], ['json' => ['agents_snapshot' => 'agentsSnapshot'], 'keep' => ['cycle', 'max_cycles', 'max_calls', 'calls_used', 'reserved_calls', 'max_total_output_tokens', 'tokens_in', 'tokens_out', 'unpriced_calls', 'question_calls', 'question_tokens_in', 'question_tokens_out', 'question_unpriced_calls']]],
            'br_meeting_agents' => ['copy', 'S', ['meeting_id' => 'br_meetings', 'agent_id' => 'br_agents'], ['keep' => ['sort_order']]],
            'br_messages' => ['copy', 'M', ['meeting_id' => 'br_meetings', 'turn_id' => 'br_turns', 'agent_id' => 'br_agents', 'user_id' => $u, 'recipient_agent_id' => 'br_agents', 'reply_to_message_id' => 'br_messages', 'issue_id' => 'br_issues'], ['keep' => ['cycle']]],
            'br_turns' => ['copy', 'M', ['meeting_id' => 'br_meetings', 'agent_id' => 'br_agents', 'parent_turn_id' => 'br_turns', 'issue_id' => 'br_issues', 'reply_to_message_id' => 'br_messages', 'round_id' => 'br_rounds'], ['keep' => ['cycle', 'seq', 'attempts', 'requests', 'tokens_in', 'tokens_out', 'tokens_reasoning']]],
            'br_rounds' => ['copy', 'S', ['meeting_id' => 'br_meetings', 'message_id' => 'br_messages'], ['json' => ['agent_ids' => 'agentIds'], 'keep' => ['max_cycles', 'cycle', 'calls_used']]],
            'br_issues' => ['copy', 'S', ['meeting_id' => 'br_meetings', 'raised_by_agent_id' => 'br_agents', 'assigned_agent_id' => 'br_agents', 'raised_message_id' => 'br_messages'], ['keep' => ['cycle']]],
            'br_decisions' => ['copy', 'S', ['project_id' => 'br_projects', 'meeting_id' => 'br_meetings', 'decided_by' => $u], []],
            'br_knowledge' => ['copy', 'S', ['user_id' => $u, 'project_id' => 'br_projects'], []],
            'br_lessons' => ['copy', 'S', ['agent_id' => 'br_agents', 'user_id' => $u, 'project_id' => 'br_projects', 'meeting_id' => 'br_meetings', 'message_id' => 'br_messages', 'replaced_by_id' => 'br_lessons'], []],
            'br_resources' => ['copy', 'S', ['user_id' => $u, 'project_id' => 'br_projects', 'parent_id' => 'br_resources', 'agent_id' => 'br_agents', 'meeting_id' => 'br_meetings', 'message_id' => 'br_messages'], []],
            'br_payment_accounts' => ['copy', 'S', ['user_id' => $u, 'resource_id' => 'br_resources', 'agent_id' => 'br_agents', 'meeting_id' => 'br_meetings', 'message_id' => 'br_messages'], ['enc' => ['account_number_encrypted']]],
            'br_changes' => ['copy', 'M', ['user_id' => $u, 'target_id' => 'br_resources', 'agent_id' => 'br_agents', 'meeting_id' => 'br_meetings', 'message_id' => 'br_messages'], ['enc' => ['before', 'after']]],
            'chat_conversations' => ['copy', 'S', ['created_by' => $u], ['rows' => ['directKey']]],
            'chat_messages' => ['copy', 'M', ['conversation_id' => 'chat_conversations', 'sender_user_id' => $u, 'reply_to_id' => 'chat_messages'], ['json' => ['reactions' => 'reactionKeys']]],
            'chat_members' => ['copy', 'M', ['conversation_id' => 'chat_conversations', 'user_id' => $u, 'last_read_message_id' => 'chat_messages'], []],
            'checklist_tasks' => ['copy', 'S', ['created_by' => $u, 'follows_task_id' => 'checklist_tasks', 'reviewed_by' => $u, 'chat_message_id' => 'chat_messages'], ['keep' => ['sort_order', 'required_photos', 'frequency_day']]],
            'checklist_task_users' => ['copy', 'S', ['checklist_task_id' => 'checklist_tasks', 'user_id' => $u], []],
            'checklist_task_changes' => ['copy', 'M', ['checklist_task_id' => 'checklist_tasks', 'user_id' => $u], []],
            'checklist_submissions' => ['copy', 'M', ['checklist_task_id' => 'checklist_tasks', 'user_id' => $u], []],
            'checklist_submission_files' => ['copy', 'M', ['checklist_submission_id' => 'checklist_submissions'], ['keep' => ['sort_order']]],
            'checklist_submission_logs' => ['copy', 'M', ['checklist_submission_id' => 'checklist_submissions', 'user_id' => $u], ['keep' => ['file_count']]],
            'checklist_submission_values' => ['copy', 'M', ['submission_id' => 'checklist_submissions', 'checklist_task_id' => 'checklist_tasks'], []],
            'checklist_analysis_logs' => ['copy', 'M', ['submission_id' => 'checklist_submissions', 'user_id' => $u], []],
            'tasks' => ['copy', 'M', ['user_id' => $u, 'remarks_created_by' => $u, 'created_by' => $u, 'parent_task_id' => 'tasks'], ['json' => ['collaborators' => 'userIdList'], 'keep' => ['priority_score']]],
            'everyday_tasks' => ['copy', 'M', ['user_id' => $u, 'created_by' => $u, 'remarks_created_by' => $u, 'parent_task_id' => 'everyday_tasks'], ['json' => ['collaborators' => 'userIdList'], 'keep' => ['priority_score']]],
            'playbook_problems' => ['copy', 'S', ['created_by' => $u, 'resolved_by' => $u], ['keep' => ['times_seen']]],
            'playbook_attachments' => ['copy', 'S', ['playbook_problem_id' => 'playbook_problems'], []],
            'playbook_checklist_items' => ['copy', 'S', ['playbook_problem_id' => 'playbook_problems'], ['keep' => ['sort_order']]],
            'playbook_recurrences' => ['copy', 'S', ['playbook_problem_id' => 'playbook_problems', 'logged_by' => $u], []],
            'prompt_generations' => ['copy', 'S', ['user_id' => $u], []],
            'prompt_generator_prompt_versions' => ['copy', 'S', ['user_id' => $u], []],
            'gpt_prompts' => ['host', 'S', [], []],
            'gpt_ad_generations' => ['host', 'S', ['video_analysis_id' => 'gpt_video_analyses'], ['keep' => ['variants_requested']]],
            'owner_private_snapshots' => ['copy', 'S', ['user_id' => $u], ['keep' => ['rows_count', 'skipped_count']]],
            'queue_manager_logs' => ['copy', 'S', ['user_id' => $u], []],
            'staff_events' => ['copy', 'L', ['user_id' => $u], ['keep' => ['status'], 'insert_only' => true]],
            'campaign_assignments' => ['host', 'S', ['assigned_employee_id' => $u, 'assigned_by_user_id' => $u], []],
            'campaign_assignments_log' => ['host', 'S', ['old_employee_id' => $u, 'new_employee_id' => $u, 'changed_by_user_id' => $u], []],
            'card_statements' => ['host', 'S', ['uploaded_by' => $u], ['keep' => ['lines_count', 'ads_count', 'matched_count', 'no_meta_count', 'no_card_count', 'groups_tallied', 'groups_untallied']]],
            'card_statement_lines' => ['copy', 'M', ['card_statement_id' => 'card_statements', 'payment_activity_id' => 'payment_activity_ads_manager'], ['keep' => ['line_no', 'match_days']]],
            'gsheet_groups' => ['host', 'S', [], ['keep' => ['sort_order']]],
            'gsheet_deletion_runs' => ['host', 'S', ['group_id' => 'gsheet_groups', 'user_id' => $u], ['keep' => ['end_row', 'deleted_total']]],
            'checker_2_settings' => ['host', 'S', [], []],
            'jnt_chatblast_gsheet_settings' => ['host', 'S', [], []],
            'sender_addresses' => ['host', 'S', [], []],
            'fromgsheet' => ['copy', 'S', [], []],
            'hr_employee_schedules' => ['copy', 'S', [], ['keep' => ['grace_period_minutes']]],
            'zk_raw_users' => ['copy', 'S', [], []],
            'zk_raw_attlogs' => ['copy', 'M', [], []],
            'zk_attendance_processed' => ['copy', 'M', [], ['keep' => ['sched_grace_minutes', 'late_minutes', 'undertime_minutes']]],
            'cancel_detector_settings' => ['host', 'S', [], []],
            'cancel_detector_runs' => ['host', 'S', [], ['keep' => ['total_settings', 'total_processed', 'total_inserted', 'total_updated', 'total_skipped', 'total_failed']]],
            'cancel_detector_run_sheets' => ['copy', 'S', ['run_id' => 'cancel_detector_runs', 'setting_id' => 'cancel_detector_settings'], ['keep' => ['processed_count', 'inserted_count', 'updated_count', 'skipped_count']]],
            'conversation_tracker_settings' => ['host', 'S', [], []],
            'conversation_tracker_runs' => ['host', 'S', [], ['keep' => ['total_settings', 'total_processed', 'total_inserted', 'total_updated', 'total_skipped', 'total_failed']]],
            'conversation_tracker_run_sheets' => ['copy', 'S', ['run_id' => 'conversation_tracker_runs', 'setting_id' => 'conversation_tracker_settings'], ['keep' => ['processed_count', 'inserted_count', 'updated_count', 'skipped_count']]],
            'likha_import_runs' => ['copy', 'S', [], ['keep' => ['total_settings', 'total_processed', 'total_inserted', 'total_updated', 'total_skipped', 'total_failed']]],
            'likha_import_run_sheets' => ['copy', 'S', ['run_id' => 'likha_import_runs', 'setting_id' => 'likha_order_settings'], ['keep' => ['processed_count', 'inserted_count', 'updated_count', 'skipped_count']]],
            'macro_import_runs' => ['host', 'S', ['started_by' => $u], ['keep' => ['total_settings', 'processed_settings', 'total_processed', 'total_inserted', 'total_updated', 'total_skipped']]],
            'macro_import_run_items' => ['copy', 'M', ['run_id' => 'macro_import_runs', 'setting_id' => 'macro_gsheet_settings'], ['keep' => ['processed', 'inserted', 'updated', 'skipped']]],
            'botcake_psid_settings' => ['host', 'S', [], []],
            'botcake_psid_import_runs' => ['copy', 'M', ['current_setting_id' => 'botcake_psid_settings', 'started_by' => $u], ['keep' => ['k1_value', 'seed_row', 'selected_start_row', 'batch_no', 'batch_start_row', 'batch_end_row', 'next_scan_from', 'total_imported', 'total_not_existing', 'total_skipped', 'total_waiting', 'total_matched_from_waiting', 'total_expired', 'total_conflicts', 'total_reorder_copies', 'total_deleted_rows', 'batches_read', 'customers_new', 'customers_updated', 'seconds', 'matched_by_name', 'matched_by_phone', 'ambiguous', 'no_match', 'start_batch', 'ad_filled', 'page_index']]],
            'botcake_psid_import_events' => ['copy', 'M', ['run_id' => 'botcake_psid_import_runs', 'setting_id' => 'botcake_psid_settings'], ['keep' => ['batch_no', 'start_row', 'end_row', 'rows_in_batch', 'imported', 'not_existing', 'skipped']]],
            'bulk_upload_runs' => ['copy', 'S', ['user_id' => $u], ['keep' => ['total_files', 'files_done', 'files_failed', 'files_skipped', 'total_processed', 'total_inserted', 'total_updated', 'total_skipped', 'total_errors', 'consolidate_total', 'consolidate_processed', 'last_batch_duration_ms']]],
            'upload_logs' => ['host', 'M', ['user_id' => $u], ['keep' => ['size', 'total_rows', 'processed_rows', 'inserted', 'updated', 'skipped', 'error_rows']]],
            'upload_logs_v2' => ['copy', 'M', ['bulk_run_id' => 'bulk_upload_runs', 'user_id' => $u], ['keep' => ['size', 'total_rows', 'processed_rows', 'inserted', 'updated', 'skipped', 'error_rows']]],
            // 368b: the kind carries the company ('auto@<co>', 'manual@<co>'); no host_scope (Rows::trackSyncKind)
            'jnt_track_sync_runs' => ['copy', 'S', [], ['rows' => ['trackSyncKind'], 'keep' => ['total', 'processed', 'updated', 'unchanged', 'skipped', 'unmapped', 'failed']]],
            'jnt_checker_runs' => ['copy', 'S', ['created_by' => $u], ['keep' => ['matched_count', 'not_matched_count', 'not_in_excel_count', 'mapping_missing_count', 'skipped_cancel_count', 'processed_files_count', 'updatable_count']]],
            'jnt_checker_run_files' => ['copy', 'S', ['run_id' => 'jnt_checker_runs'], ['keep' => ['size', 'processed_rows', 'skipped_cancel_rows']]],
            'jnt_checker_run_extras' => ['copy', 'S', ['run_id' => 'jnt_checker_runs'], []],
            'night_run_steps' => ['host', 'S', ['ref_id' => 'macro_import_runs'], ['keep' => ['rows_found', 'rows_over_max', 'consecutive_failures']]],

            // ---- orders
            'macro_output' => ['special', 'XL', [], ['pages' => ['PAGE']]],
            'macro_output_telesms' => ['copy', 'L', ['macro_output_id' => 'macro_output'], ['pk' => 'macro_output_id']],
            // 368c-5: the company of every order. Written with each moved macro_output batch (Copier::orderPages), host_scope = the
            // moved company, so tag-own and the reports never give a moved order to the target's company; never copied on its own.
            'macro_output_pages' => ['special', 'XL', ['macro_output_id' => 'macro_output'], ['pk' => 'macro_output_id']],
            'order_encodes' => ['copy', 'L', ['chat_id' => 'botcake_chats', 'flow_id' => 'chatbot_flows', 'macro_output_id' => 'macro_output'], ['json' => ['forbeast' => 'forbeastRow'], 'keep' => ['psid', 'row_number', 'forbeast_version'], 'pages' => ['page']]],
            'ai_checker_logs' => ['copy', 'L', ['user_id' => $u, 'macro_output_id' => 'macro_output'], ['keep' => ['batch_total', 'duration_ms', 'searches', 'tokens_in', 'tokens_out'], 'pages' => ['page'], 'insert_only' => true]],
            'night_astra_rows' => ['copy', 'L', ['step_id' => 'night_run_steps', 'macro_output_id' => 'macro_output', 'log_id' => 'ai_checker_logs'], ['keep' => ['attempts', 'duration_ms']]],
            'flow_webhook_sends' => ['copy', 'L', ['macro_output_id' => 'macro_output', 'flow_id' => 'chatbot_flows'], ['keep' => ['http_code']]],
            'jnt_batch_runs' => ['copy', 'S', ['created_by' => $u], ['json' => ['filters' => 'jntFilters'], 'keep' => ['total', 'processed', 'success_count', 'fail_count']]],
            'jnt_shipments' => ['copy', 'L', ['macro_output_id' => 'macro_output', 'jnt_batch_run_id' => 'jnt_batch_runs', 'created_by' => $u], ['keep' => ['create_success', 'cancel_success', 'last_action_success']]],
            'jnt_api_logs' => ['copy', 'L', ['jnt_shipment_id' => 'jnt_shipments', 'macro_output_id' => 'macro_output', 'jnt_batch_run_id' => 'jnt_batch_runs'], ['keep' => ['success', 'http_status'], 'insert_only' => true]],
            'jnt_waybill_print_runs' => ['copy', 'S', ['created_by' => $u], ['keep' => ['total', 'processed', 'ok_count', 'fail_count', 'pages']]],
            'jnt_waybill_print_run_items' => ['copy', 'M', ['run_id' => 'jnt_waybill_print_runs', 'macro_output_id' => 'macro_output'], ['keep' => ['seq']]],
            'jnt_checker_run_items' => ['copy', 'M', ['run_id' => 'jnt_checker_runs', 'file_id' => 'jnt_checker_run_files', 'matched_id' => 'macro_output'], ['pages' => ['page']]],
            'jnt_orderquery_runs' => ['copy', 'S', ['created_by' => $u], ['keep' => ['total', 'processed', 'ok', 'missing', 'failed'], 'pages' => ['page']]],
            'likha_orders' => ['copy', 'L', [], ['pages' => ['page_name']]],
            'cancel_detectors' => ['copy', 'L', ['imported_run_id' => 'cancel_detector_runs'], ['pages' => ['page_name']]],
            'conversation_trackers' => ['copy', 'L', ['imported_run_id' => 'conversation_tracker_runs'], ['pages' => ['page_name']]],
            'downloaded_macro_output_logs' => ['host', 'M', [], ['pages' => ['page']]],
            'from_jnts' => ['host', 'L', [], ['skip_on' => ['waybill_number']]],
            // drop_empty: the first version of 2026_09_25_100000 added these to from_jnts_2 too (Likha ran it); 0d8d2545 took
            // them back to from_jnts only and no code reads them on from_jnts_2
            'from_jnts_2' => ['host', 'L', ['last_uploaded_by_user_id' => $u, 'last_upload_log_id' => 'upload_logs_v2'], ['skip_on' => ['waybill_number'],
                'drop_empty' => ['address', 'sender_phone', 'item_weight', 'valuation_fee', 'payment_method']]],
            'jnt_latest_scans' => ['copy', 'L', [], ['skip_on' => ['waybill']]],
            'jnt_return_scanned' => ['host', 'M', [], ['skip_on' => ['waybill_number']]],
            'page_sender_mappings' => ['host', 'S', [], ['pages' => ['PAGE']]],

            // ---- chat
            'botcake_chats' => ['copy', 'XL', [], ['keep' => ['page_id'], 'insert_only' => true, 'pages' => ['page_name'], 'page_ids' => ['page_id']]],
            'chatbot_replies' => ['copy', 'XL', ['chat_id' => 'botcake_chats', 'flow_id' => 'chatbot_flows', 'user_id' => $u, 'flow_version_id' => 'chatbot_flow_versions', 'sequence_id' => 'chatbot_sequences'], ['keep' => ['page_id', 'psid', 'http', 'sequence_step', 'reply_seconds', 'error_code'], 'page_ids' => ['page_id']]],
            'chatbot_reply_tags' => ['copy', 'XL', ['reply_id' => 'chatbot_replies', 'flow_id' => 'chatbot_flows', 'flow_version_id' => 'chatbot_flow_versions', 'setting_id' => 'page_settings'], ['keep' => ['page_id', 'message'], 'insert_only' => true, 'page_ids' => ['page_id']]],
            'chatbot_events' => ['copy', 'XL', ['chat_id' => 'botcake_chats', 'flow_id' => 'chatbot_flows'], ['json' => ['detail' => 'eventDetail'], 'keep' => ['page_id', 'psid'], 'insert_only' => true, 'page_ids' => ['page_id']]],
            'botcake_messages' => ['copy', 'L', ['macro_output_id' => 'macro_output', 'test_of' => 'botcake_messages', 'created_by' => $u, 'sent_by' => $u, 'campaign_id' => 'chatblast_campaigns'], ['rows' => ['broadcastDedupe'], 'keep' => ['day', 'attempts', 'last_http'], 'pages' => ['page_name']]],
            'botcake_send_requests' => ['copy', 'XL', ['chat_id' => 'botcake_chats', 'flow_id' => 'chatbot_flows', 'message_id' => 'botcake_messages'], ['keep' => ['page_id', 'priority', 'attempts', 'http'], 'pages' => ['page_name'], 'page_ids' => ['page_id']]],
            'chatbot_ai_requests' => ['copy', 'XL', ['chat_id' => 'botcake_chats', 'flow_id' => 'chatbot_flows'], ['keep' => ['page_id', 'psid', 'max_tokens', 'attempts', 'http', 'latency_ms', 'prompt_tokens', 'completion_tokens', 'cost_micros'], 'pages' => ['page_name'], 'page_ids' => ['page_id']]],
            'chatbot_waits' => ['copy', 'M', ['flow_id' => 'chatbot_flows'], ['keep' => ['page_id', 'psid'], 'page_ids' => ['page_id']]],
            'chatbot_sequence_subscriptions' => ['copy', 'L', ['sequence_id' => 'chatbot_sequences', 'enrolled_by' => $u], ['keep' => ['page_id', 'psid', 'current_step'], 'page_ids' => ['page_id']]],
            'chatbot_customer_values' => ['copy', 'XL', [], ['keep' => ['page_id', 'psid'], 'page_ids' => ['page_id']]],
            'chatbot_comment_events' => ['copy', 'M', [], ['keep' => ['page_id'], 'page_ids' => ['page_id']]],
            'chatbot_content_answers' => ['copy', 'M', [], ['keep' => ['tokens_in', 'tokens_out'], 'skip_on' => ['cache_key'], 'pages' => ['page_name']]],
            'botcake_psids' => ['copy', 'XL', ['setting_id' => 'botcake_psid_settings'], ['keep' => ['matched_rows'], 'pages' => ['page']]],
            'conversation_flow_contents' => ['copy', 'S', [], ['pages' => ['page_name'], 'shared_pages' => ['page_name']]],
            'pancake_id' => ['copy', 'S', [], ['shared_pages' => ['pancake_page_name']]],
            'pancake_conversations' => ['copy', 'M', [], []],

            // ---- bookings (spec 412): per company and page; custom field answers are rows of appointment_fields
            'booking_services' => ['host', 'S', ['created_by' => $u, 'updated_by' => $u], ['pages' => ['page_name']]],
            'booking_staff' => ['host', 'S', ['user_id' => $u], ['json' => ['services' => 'bookingServiceIds'], 'pages' => ['page_name']]],
            'staff_hours' => ['copy', 'S', ['staff_id' => 'booking_staff'], []],
            'appointments' => ['host', 'M', ['service_id' => 'booking_services', 'staff_id' => 'booking_staff', 'created_by' => $u, 'updated_by' => $u], ['keep' => ['slot_hold'], 'pages' => ['page_name'], 'page_ids' => ['page_id']]],
            'appointment_fields' => ['copy', 'M', ['appointment_id' => 'appointments'], []],
            // spec 444: the booking history, append-only; its company is its appointment's
            'appointment_history' => ['copy', 'M', ['appointment_id' => 'appointments', 'by_user_id' => $u], ['insert_only' => true]],

            // ---- ads and page reports
            'ads_manager_reports' => ['host', 'L', [], ['keep' => ['reach', 'impressions', 'results', 'messaging_conversations_started', 'purchases', 'link_clicks', 'video_plays_3s', 'video_thruplays', 'video_p50'], 'pages' => ['page_name']]],
            'ad_campaign_creatives' => ['host', 'M', [], ['pages' => ['page_name']]],
            'ad_catalog' => ['host', 'M', [], ['pages' => ['page_name']]],
            'ads_managers' => ['copy', 'M', [], ['pages' => ['page']]],
            'page_day_actions' => ['copy', 'M', ['created_by' => $u, 'updated_by' => $u], ['shared_pages' => ['page_key']]],
            'page_day_action_logs' => ['copy', 'M', ['edited_by' => $u], ['shared_pages' => ['page_key']]],
            'page_day_ceo_actions' => ['copy', 'M', [], ['shared_pages' => ['page_key']]],
            'page_day_ceo_action_logs' => ['copy', 'M', [], ['shared_pages' => ['page_key']]],
            'page_day_claude_actions' => ['copy', 'M', [], ['shared_pages' => ['page_key']]],
            'page_day_claude_action_logs' => ['copy', 'M', [], ['shared_pages' => ['page_key']]],
            'cpp_snapshots' => ['copy', 'M', ['saved_by_user_id' => $u], ['keep' => ['orders', 'proceed_orders'], 'pages' => ['page_name'], 'shared_pages' => ['page_name']]],
            'daily_page_primary_item' => ['copy', 'M', [], ['keep' => ['primary_orders', 'total_orders_all', 'second_orders'], 'shared_pages' => ['page_key']]],
            'page_item_settings' => ['copy', 'M', [], ['keep' => ['mode_cod_int'], 'pages' => ['page_name'], 'shared_pages' => ['page_name']]],
            'page_item_settings_log' => ['host', 'M', [], ['pages' => ['page_name']]],

            // ---- the shared address library, last
            // 368c-s3 (D4): one note per written place per company, unique (written_key, host_key): Likha's notes are its own
            'address_notes' => ['host', 'M', [], ['json' => ['order_ids' => 'orderIds', 'ledger' => 'ledger']]],
        ];
    }

    /** @return array{0: string, 1: string, 2: array<string, string>, 3: array<string, mixed>} */
    public static function get(string $table): array
    {
        $t = self::tables()[$table] ?? null;
        if ($t === null) throw new \InvalidArgumentException('Unknown table ' . $table);

        return $t;
    }

    public static function strategy(string $table): string
    {
        return self::get($table)[0];
    }

    public static function pk(string $table): ?string
    {
        $o = self::get($table)[3];

        return array_key_exists('pk', $o) ? $o['pk'] : 'id';
    }

    /** Tables whose rows are matched by a natural key, so references to them go through a map. */
    public static function mapped(string $table): bool
    {
        return in_array($table, ['roles', 'permissions', 'nav_links', 'br_model_capabilities', 'prompt_generator_settings', 'chatblast_messages', 'br_agents'], true);
    }

    /** @return array<string, int> strategy => number of tables */
    public static function counts(): array
    {
        $out = array_fill_keys(self::STRATEGIES, 0);
        foreach (self::tables() as $t) $out[$t[0]]++;

        return $out;
    }
}
