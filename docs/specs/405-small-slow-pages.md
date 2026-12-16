# 405 J&T status, saved field keys and staff status read only what they need

Changes (same results per company as today):

1. /jnt/status (JntStatusController ~58) and ExportJntStatusToGsheet (~120): the derived table
   `SELECT waybill, MAX(botcake_psid) FROM macro_output GROUP BY waybill` reads all ~2.87M orders on every request
   (max 625 s). Look up MAX(botcake_psid) only for the waybills on the page/export (waybill IN (...) on the waybill
   index, in chunks).
2. ChatbotPageCheck ~441: DISTINCT key over chatbot_customer_values walks the whole 14.6M-row index (max 434 s). Add an
   online index (page_id, key) and query so it uses it (e.g. DISTINCT page_id, key with page_id IN (...), or per page).
3. StaffFeedController ~85 (/api/staff-status): `id IN (SELECT MAX(id) ... GROUP BY user_id)` becomes a full scan of
   ~1.6M rows. Add an online index (user_id, id) on staff_events and rewrite as a join to the derived table of MAX(id)
   per user.
4. RealSendTime is NOT part of this spec (another fix owns it).

Stories:

- S-405.1 each changed page returns the same data as today (tests with rows of both companies).
- S-405.2 each new query's shape uses an index (no full GROUP BY over macro_output; no DISTINCT key over the whole
  table).
- S-405.3 migrations are online and idempotent.

Risk: low-medium. Way back: revert; indexes can stay.
