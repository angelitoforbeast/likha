<?php

return [
    // Pag-pause ng bot kada customer mula sa /chatbot/inbox. Off: nakatago ang mga control at hindi pinapansin ang
    // pause (ang unpause ay gumagana pa rin). On: gaya ng dati.
    'inbox_bot_pause' => (bool) env('CHATBOT_INBOX_BOT_PAUSE', false),

    // Spec 401: the 30-day clean-up of chatbot_events (botcake:prune-chats, hourly). Each run stops after budget_seconds
    // (the --budget option overrides it), pauses pause_ms between batches, deletes up to `batch` rows per batch and reads
    // one window_minutes stretch of created_at per batch at most.
    'events_prune' => [
        'budget_seconds' => (int) env('CHATBOT_EVENTS_PRUNE_BUDGET_SECONDS', 600),
        'pause_ms' => (int) env('CHATBOT_EVENTS_PRUNE_PAUSE_MS', 500),
        'batch' => (int) env('CHATBOT_EVENTS_PRUNE_BATCH', 5000),
        'window_minutes' => (int) env('CHATBOT_EVENTS_PRUNE_WINDOW_MINUTES', 10),
    ],
];
