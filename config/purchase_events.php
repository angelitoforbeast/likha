<?php

return [
    // Spec 327: ang bawat bagong order ng chat ay ipinapadala sa gateway ng page bilang Purchase. Ang address at key ay ang sa
    // mga message (Gateways, ang token ng page). Ang go-live (ISO 8601, hal. 2026-12-15T00:00:00+08:00): ang row na nagawa mula
    // noon lang. Walang laman, hindi mabasa, o sa hinaharap = nakapatay, kahit naka-on ang page (meta.purchase_events).
    'since' => env('PURCHASE_EVENTS_SINCE'),
    // Ang database queue ng padala. Ang "default" ay iisa ang worker; bago buksan sa maraming page, sariling queue at worker.
    'queue' => env('PURCHASE_EVENTS_QUEUE', 'default'),
];
