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
];
