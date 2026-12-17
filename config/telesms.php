<?php

return [
    // Spec 314: ang bagong order sa macro_output ay ipinapadala sa TeleSMS (ang confirmation call sa customer). Ang URL at
    // ang key ay nasa services.telesms (secret, galing env); dito ang mga oras at ang queue.
    'order_feed' => [
        // Ang go-live (ISO 8601, hal. 2026-12-01T00:00:00+08:00): ang row na nagawa (created_at) mula noon lang ang ipinapadala.
        // Walang laman = nakapatay, kahit naka-on ang page: walang backlog na matatawagan.
        'since' => env('TELESMS_ORDER_FEED_SINCE'),
        // Ang order na mas luma sa ganitong oras (TIMESTAMP, Manila) ay hindi ipinapadala, kahit bagong row (hal. backfill ng sheet).
        'max_age_hours' => (int) env('TELESMS_ORDER_FEED_MAX_AGE_HOURS', 24),
        // Ilang oras mula sa pagkagawa ng row inuulit ang padalang hindi dumarating (408/429/5xx/timeout) bago gave_up.
        'retry_hours' => (int) env('TELESMS_ORDER_FEED_RETRY_HOURS', 6),
        // Ilang minuto walang tawag sa TeleSMS pagkatapos ng 401/403 (key), bago ang probe ng telesms:orders-resume.
        'pause_minutes' => (int) env('TELESMS_ORDER_FEED_PAUSE_MINUTES', 15),
        // Ang database queue ng padala ("default", gaya ng padala sa Forbeast), hindi ang mga queue ng chatbot.
        'queue' => env('TELESMS_ORDER_FEED_QUEUE', 'default'),
        // Spec 319: segundo mula sa pagkagawa ng row bago ipadala ang order ng encode flow na walang final na resulta ng encode
        // (Astra busy o pumalya, nawalang job). Karaniwang tapos ang encode at si Astra sa loob ng 1 minuto.
        'backstop_seconds' => (int) env('TELESMS_ORDER_FEED_BACKSTOP_SECONDS', 300),
        // Spec 320: segundo mula sa insert ng import ng sheet bago ipadala ang row (napupunan o naaayos ang phone pagkatapos ng
        // insert, kaya hinuhusgahan ito sa padala). Mula 30 hanggang sa backstop_seconds.
        'import_wait_seconds' => (int) env('TELESMS_ORDER_FEED_IMPORT_WAIT_SECONDS', 90),
        // Ilang naka-pause ang ipinapadala ulit sa bawat tinanggap na padala pagkatapos ng pause (hanggang maubos).
        'resume_batch' => (int) env('TELESMS_ORDER_FEED_RESUME_BATCH', 500),
        // Segundo ng isang tawag (ang kontrata: 10).
        'timeout' => 10,
    ],

    // Spec 422: the J&T waybills (from_jnts) copied to the company's TeleSMS (POST /api/v1/jnt-waybills) by
    // telesms:send-waybills every 5 minutes. On/off is a per-company setting on /order-encode/telesms (default off);
    // these are the limits.
    'waybill_feed' => [
        // Turning the feed on the first time starts the copy this many days back (by the rows' updated_at).
        'start_days' => (int) env('TELESMS_WAYBILL_FEED_START_DAYS', 60),
        // Rows per POST (the contract: at most 500) and POSTs per run (a backlog drains over a few runs).
        'batch' => 500,
        'batches_per_run' => 20,
        // A body never reaches the contract's 2 MB: a batch over this many bytes is sent as smaller batches.
        'max_bytes' => 1_900_000,
        // Rows written in the last this-many seconds wait for the next run (an import may still be committing rows
        // with an earlier updated_at beside them).
        'settle_seconds' => (int) env('TELESMS_WAYBILL_FEED_SETTLE_SECONDS', 120),
        // Seconds of one POST; no new batch is started after max_run_seconds (the next run is 5 minutes later).
        'timeout' => 30,
        'max_run_seconds' => 240,
    ],
];
