-- !!! THROWAWAY PERF DATABASE ONLY: this file EMPTIES macro_output, from_jnts, ads_manager_reports, cogs and more.
-- The next statement stops the mysql client unless the current database's name contains 'perf'.
DO IF(DATABASE() LIKE '%perf%', 0, (SELECT 1 UNION ALL SELECT 2));
-- Spec 395 timing: made-up data sized like live (spec 388's sizes): 100 pages, 120 days to 2026-12-15,
-- 13,000 orders a day (1.56 M), J&T rows for the shipped ones, 600 ad rows a day, a primary row per page and day.
SET SESSION cte_max_recursion_depth = 2000000;
DROP TABLE IF EXISTS perf_digits; CREATE TABLE perf_digits (d INT PRIMARY KEY);
INSERT INTO perf_digits VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9);
DROP TABLE IF EXISTS perf_nums; CREATE TABLE perf_nums (n INT PRIMARY KEY);
INSERT INTO perf_nums SELECT a.d + 10*b.d + 100*c.d + 1000*e.d + 10000*f.d + 100000*g.d + 1000000*h.d
  FROM perf_digits a, perf_digits b, perf_digits c, perf_digits e, perf_digits f, perf_digits g, perf_digits h WHERE h.d < 2;
TRUNCATE macro_output; TRUNCATE from_jnts; TRUNCATE ads_manager_reports; TRUNCATE daily_page_primary_item;
TRUNCATE page_sender_mappings; TRUNCATE page_item_settings; TRUNCATE cogs; TRUNCATE cogs_ceo; TRUNCATE supply_excluded_pages;
DELETE FROM fee_settings WHERE description = 'perf';

-- orders: n -> day n div 13000, page n mod 100, item by page (7 items), status cycle, price strings.
INSERT INTO macro_output (`PAGE`, ITEM_NAME, `STATUS`, COD, waybill, ts_date, `TIMESTAMP`, fb_name, created_at, updated_at)
SELECT CONCAT('Perf Page ', LPAD(n % 100, 2, '0'), IF(n % 13 = 0, ' ', '')),
       CONCAT(IF(n % 17 = 0, '2', '1'), ' x Perf Item ', CHAR(65 + (n % 100) % 7)),
       ELT(1 + n % 10, 'Proceed','Proceed','PROCEED','Proceed','Pending','Proceed','Hold','Proceed','Cancelled','Proceed'),
       IF(n % 6 = 1, CONCAT('₱', 399 + ((n % 100) % 7) * 100), CAST(399 + ((n % 100) % 7) * 100 AS CHAR)),
       IF(n % 10 IN (4, 6, 8), NULL, CONCAT('PW', n)),
       DATE_ADD('2026-08-18', INTERVAL n DIV 13000 DAY),
       CONCAT(LPAD(8 + n % 12, 2, '0'), ':', LPAD(n % 60, 2, '0'), ' ', DATE_FORMAT(DATE_ADD('2026-08-18', INTERVAL n DIV 13000 DAY), '%d-%m-%Y')),
       CONCAT('Buyer ', n), NOW(), NOW()
  FROM perf_nums WHERE n < 1560000;

-- J&T: the shipped orders (waybill set) up to 2 days before the end, 9 in 10 found.
INSERT INTO from_jnts (waybill_number, sender, item_name, cod, `status`, rts_reason, submission_time, created_at, updated_at)
SELECT CONCAT('PW', n), CONCAT(IF(n % 3 = 0, 'SENDER ', 'Sender '), LPAD(n % 100, 2, '0')),
       CONCAT('1 x Perf Item ', CHAR(65 + (n % 100) % 7)), CAST(399 + ((n % 100) % 7) * 100 AS CHAR),
       ELT(1 + n % 10, 'Delivered','Delivered','Returned','In Transit','x','Delivered','x','For Return','x','Delivering'),
       IF(n % 20 = 3, 'Refused', NULL),
       DATE_ADD(DATE_ADD('2026-08-19 09:00:00', INTERVAL n DIV 13000 DAY), INTERVAL n % 8 HOUR), NOW(), NOW()
  FROM perf_nums WHERE n < 1560000 - 2 * 13000 AND n % 10 NOT IN (4, 6, 8) AND n % 11 <> 0;

-- ads: 600 a day, 6 ads per page.
INSERT INTO ads_manager_reports (`day`, page_name, campaign_name, ad_id, ad_set_id, ad_set_name, campaign_id, amount_spent_php, impressions, reach, results, created_at, updated_at)
SELECT DATE_ADD('2026-08-18', INTERVAL n DIV 600 DAY), CONCAT('Perf Page ', LPAD((n % 600) % 100, 2, '0')),
       CONCAT('Perf Page ', LPAD((n % 600) % 100, 2, '0'), ' | SALES | ITEM'), CONCAT('ad', n % 600), CONCAT('set', n % 600), CONCAT('Set ', n % 600),
       CONCAT('camp', (n % 600) % 200), 150 + (n * 37) % 900 + 0.25, 1000 + n % 5000, 800 + n % 4000, 5 + n % 40, NOW(), NOW()
  FROM perf_nums WHERE n < 120 * 600;

-- primary item per page and day.
INSERT INTO daily_page_primary_item (ts_date, page_label, page_key, primary_item, primary_item_key, primary_orders, total_orders_all, primary_mode_cod, is_tie, created_at, updated_at)
SELECT DATE_ADD('2026-08-18', INTERVAL n DIV 100 DAY), CONCAT('Perf Page ', LPAD(n % 100, 2, '0')), CONCAT('perf page ', LPAD(n % 100, 2, '0')),
       CONCAT('1 x Perf Item ', CHAR(65 + (n % 100) % 7)), CONCAT('1 x perf item ', LOWER(CHAR(65 + (n % 100) % 7))),
       120, 130, 399 + ((n % 100) % 7) * 100, 0, NOW(), NOW()
  FROM perf_nums WHERE n < 120 * 100;

INSERT INTO page_sender_mappings (`PAGE`, SENDER_NAME, created_at, updated_at)
SELECT CONCAT('Perf Page ', LPAD(n, 2, '0')), CONCAT('Sender ', LPAD(n, 2, '0')), NOW(), NOW() FROM perf_nums WHERE n < 100;

-- RTS settings: two per page (a change mid-range); COGS per item; one excluded page; fees.
INSERT INTO page_item_settings (page_name, item_name, rts_pct, mode_cod_int, promo, effective_date, comment, item_value_comment, created_at, updated_at)
SELECT CONCAT('Perf Page ', LPAD(n % 100, 2, '0')), CONCAT('1 x Perf Item ', CHAR(65 + (n % 100) % 7)), 20 + n % 15, 399 + ((n % 100) % 7) * 100,
       IF(n % 9 = 0, 'B1T1', ''), IF(n < 100, '2026-08-01', '2026-11-20'), 'perf', '', NOW(), NOW()
  FROM perf_nums WHERE n < 200;
INSERT INTO cogs (`date`, item_name, unit_cost, created_at, updated_at)
SELECT '2026-08-01', CONCAT('1 x Perf Item ', CHAR(65 + n)), 120 + n * 40, NOW(), NOW() FROM perf_nums WHERE n < 7;
INSERT INTO cogs_ceo (`date`, item_name, unit_cost, created_at, updated_at)
SELECT '2026-08-01', CONCAT('1 x Perf Item ', CHAR(65 + n)), 130 + n * 40, NOW(), NOW() FROM perf_nums WHERE n < 7;
INSERT INTO supply_excluded_pages (page_name, created_at, updated_at) VALUES ('perf page 99', NOW(), NOW());
INSERT INTO fee_settings (setting_key, setting_value, effective_date, description, host_scope, created_at, updated_at)
VALUES ('shipping_fee_per_order', 35, '2026-08-01', 'perf', 'likha', NOW(), NOW());

-- the CEO who reads.
DELETE FROM employee_profiles WHERE user_id = 900001; DELETE FROM users WHERE id = 900001;
INSERT INTO users (id, name, email, password, created_at, updated_at) VALUES (900001, 'Perf CEO', 'perf-ceo@example.test', 'x', NOW(), NOW());
INSERT INTO employee_profiles (user_id, name, role, status, created_at, updated_at) VALUES (900001, 'Perf CEO', 'CEO', 'Active', NOW(), NOW());
ANALYZE TABLE macro_output, from_jnts, ads_manager_reports, daily_page_primary_item;
SELECT (SELECT COUNT(*) FROM macro_output) orders, (SELECT COUNT(*) FROM from_jnts) jnt, (SELECT COUNT(*) FROM ads_manager_reports) ads, (SELECT COUNT(*) FROM daily_page_primary_item) dppi;
-- 60,000 edit-log rows (RTS, COGS, promo) over the 120 days, and the read API on for actor 42.
TRUNCATE page_item_settings_log;
INSERT INTO page_item_settings_log (user_email, action, page_name, item_name, effective_date, old_rts_pct, new_rts_pct, old_item_value, new_item_value,
  old_promo, new_promo, old_item_value_ceo, new_item_value_ceo, comment, created_at, updated_at, source)
SELECT CONCAT('staff', n % 20, '@example.test'), ELT(1 + n % 3, 'rts', 'cogs', 'promo'), CONCAT('Perf Page ', LPAD(n % 100, 2, '0')),
       CONCAT('1 x Perf Item ', CHAR(65 + (n % 100) % 7)), DATE_ADD('2026-08-18', INTERVAL n % 120 DAY),
       20 + n % 10, 21 + n % 10, 120 + n % 50, 121 + n % 50, '', IF(n % 9 = 0, 'B1T1', ''), 130 + n % 50, 131 + n % 50, 'perf',
       DATE_ADD('2026-08-18 08:00:00', INTERVAL n * 170 SECOND), NOW(), ELT(1 + n % 3, 'owner_private', 'item_cogs', 'cogs_sync')
  FROM perf_nums WHERE n < 60000;
DELETE FROM app_settings WHERE `key` = 'site_read.actors';
INSERT INTO app_settings (`key`, value, created_at, updated_at) VALUES ('site_read.actors', 'forbeast:42', NOW(), NOW());
SELECT COUNT(*) FROM page_item_settings_log;
