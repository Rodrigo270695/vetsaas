<?php

return [

    /*
    |--------------------------------------------------------------------------
    | OpenWA (WhatsApp gateway self-hosted)
    |--------------------------------------------------------------------------
    |
    | API: https://wa.vetsaas.orvae.pe/api (p. ej. Docker openwa-legacy-cpu — motor Baileys).
    | Admin/dashboard: https://wa-admin.vetsaas.orvae.pe
    |
    | Cada tenant (clínica) tiene una sesión OpenWA nombrada con su slug.
    | VetSaaS envía mensajes vía X-API-Key hacia esa sesión.
    |
    */
    'enabled' => (bool) env('OPENWA_ENABLED', false),

    'api_url' => rtrim((string) env('OPENWA_API_URL', 'https://wa.vetsaas.orvae.pe'), '/'),

    'api_key' => env('OPENWA_API_KEY'),

    'admin_url' => rtrim((string) env('OPENWA_ADMIN_URL', 'https://wa-admin.vetsaas.orvae.pe'), '/'),

    'timeout_seconds' => (int) env('OPENWA_TIMEOUT_SECONDS', 12),

    'document_timeout_seconds' => (int) env('OPENWA_DOCUMENT_TIMEOUT_SECONDS', 90),

    'document_max_bytes' => (int) env('OPENWA_DOCUMENT_MAX_BYTES', 16 * 1024 * 1024),

    'max_attempts' => (int) env('OPENWA_QUEUE_MAX_ATTEMPTS', 3),

    /*
    | Sesión OpenWA para mensajes de plataforma (avisos de renovación a clínicas).
    | Crear y escanear QR en wa-admin con este nombre (ej. vetsaas-platform).
    */
    'platform_session_name' => env('OPENWA_PLATFORM_SESSION_NAME', 'vetsaas-platform'),

    /*
    | Segundos de espera entre reintentos al reconectar una sesión caída.
    | En tests se puede poner 0.
    */
    'reconnect_poll_seconds' => (int) env('OPENWA_RECONNECT_POLL_SECONDS', 3),

    'lookup_timeout_seconds' => (int) env('OPENWA_LOOKUP_TIMEOUT_SECONDS', 8),

    'ping_timeout_seconds' => (int) env('OPENWA_PING_TIMEOUT_SECONDS', 4),

    /*
    | Cron: lista estados y encola reconexiones. Poner false si OpenWA se
    | congela (504 / event loop) al llamar GET /api/sessions.
    */
    'sync_enabled' => filter_var(env('OPENWA_SYNC_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    /*
    | refresh: list = GET /api/sessions (pesado con ~15 motores en legacy-cpu).
    |           per_session = GET /api/sessions/{id} por fila en BD (recomendado legacy).
    */
    'sync_refresh_mode' => env('OPENWA_SYNC_REFRESH_MODE', 'per_session'),

    'list_sessions_cache_seconds' => (int) env('OPENWA_LIST_SESSIONS_CACHE_SECONDS', 45),

    /*
    | Segundos entre starts en la cola serial (~15 clínicas → 50s ≈ uno cada minuto).
    */
    'reconnect_stagger_seconds' => (int) env('OPENWA_RECONNECT_STAGGER_SECONDS', 50),

    /*
    | Mutex global: solo un POST /start a la vez (evita 504 en openwa-legacy-cpu).
    */
    'start_gate_ttl_seconds' => (int) env('OPENWA_START_GATE_TTL_SECONDS', 180),

    /*
    | Tras un start automático, no volver a encolar la misma sesión durante N minutos.
    */
    'reconnect_backoff_minutes' => (int) env('OPENWA_RECONNECT_BACKOFF_MINUTES', 20),

    'rate_limit_cooldown_seconds' => (int) env('OPENWA_RATE_LIMIT_COOLDOWN', 240),

    /*
    | Máximo de sesiones caídas que se encolan por corrida del cron (el resto, en el siguiente ciclo).
    */
    'sync_max_reconnects_per_run' => max(1, (int) env('OPENWA_SYNC_MAX_RECONNECTS', 1)),

    /** @deprecated sin efecto; usar sync_max_reconnects_per_run */
    'sync_max_tenants_per_run' => (int) env('OPENWA_SYNC_MAX_TENANTS', 2),

    'sync_pause_ms' => (int) env('OPENWA_SYNC_PAUSE_MS', 700),

];
