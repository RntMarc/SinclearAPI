<?php

$settings = [];

$settings['app'] = [
    'env' => $_ENV['APP_ENV'] ?? 'production',
    'debug' => filter_var($_ENV['APP_DEBUG'] ?? false, FILTER_VALIDATE_BOOLEAN),
    'url' => rtrim($_ENV['APP_URL'] ?? 'https://api.example.com', '/'),
];

$settings['db'] = [
    'host' => $_ENV['DB_HOST'] ?? '127.0.0.1',
    'port' => $_ENV['DB_PORT'] ?? '3306',
    'name' => $_ENV['DB_NAME'] ?? '',
    'user' => $_ENV['DB_USER'] ?? '',
    'password' => $_ENV['DB_PASSWORD'] ?? '',
];

$settings['jwt'] = [
    'private_key' => $_ENV['JWT_PRIVATE_KEY'] ?? '',
    'public_key' => $_ENV['JWT_PUBLIC_KEY'] ?? '',
    'issuer' => $_ENV['JWT_ISSUER'] ?? 'sinclear-api',
    'access_ttl' => (int)($_ENV['JWT_ACCESS_TTL'] ?? 900),
    'refresh_ttl' => (int)($_ENV['JWT_REFRESH_TTL'] ?? 7776000),
    // Kulanzfenster (Sekunden), in dem ein bereits rotierter Refresh-Token
    // noch einmal akzeptiert wird, bevor die Familie als kompromittiert gilt.
    'refresh_reuse_grace' => (int)($_ENV['JWT_REFRESH_REUSE_GRACE'] ?? 60),
];

$settings['discord'] = [
    'client_id' => $_ENV['DISCORD_CLIENT_ID'] ?? '',
    'client_secret' => $_ENV['DISCORD_CLIENT_SECRET'] ?? '',
    'redirect_uri' => $_ENV['DISCORD_REDIRECT_URI'] ?? '',
    'relink_redirect_uri' => $_ENV['DISCORD_RELINK_REDIRECT_URI'] ?? $_ENV['DISCORD_REDIRECT_URI'] ?? '',
    'register_redirect_uri' => $_ENV['DISCORD_REGISTER_REDIRECT_URI'] ?? $_ENV['DISCORD_REDIRECT_URI'] ?? '',
    'guild_id' => $_ENV['DISCORD_GUILD_ID'] ?? '',
];

$settings['smtp'] = [
    'host' => $_ENV['SMTP_HOST'] ?? '',
    'port' => (int)($_ENV['SMTP_PORT'] ?? 587),
    'user' => $_ENV['SMTP_USER'] ?? '',
    'password' => $_ENV['SMTP_PASSWORD'] ?? '',
    'from' => $_ENV['SMTP_FROM'] ?? 'noreply@sinclear.app',
    'admin_email' => $_ENV['SMTP_ADMIN_EMAIL'] ?? '',
];

$settings['cors'] = [
    'allowed_origins' => explode(',', $_ENV['CORS_ALLOWED_ORIGINS'] ?? ''),
];

// Rate-Limits sind bewusst pro Endpunkt umgesetzt (OTP-Login, Chat/Centrifugo).
// Ein globaler, IP-basierter Limiter ist NICHT aktiv: hinter einem Reverse
// Proxy wuerde REMOTE_ADDR alle Nutzer gemeinsam treffen und so selbst
// Blockaden erzeugen. Globale Limits gehoeren auf die Infrastruktur-Ebene.
$settings['rate_limit'] = [
    'auth_requests' => (int)($_ENV['AUTH_RATE_LIMIT_REQUESTS'] ?? 10),
    'auth_window' => (int)($_ENV['AUTH_RATE_LIMIT_WINDOW'] ?? 60),
];

$settings['pagination'] = [
    'default_limit' => 20,
    'max_limit' => 100,
];

$settings['unsplash'] = [
    'base_url' => $_ENV['UNSPLASH_BASE_URL'] ?? 'https://api.unsplash.com',
    'access_key' => $_ENV['UNSPLASH_ACCESS_KEY'] ?? '',
    'per_user_limit' => (int)($_ENV['UNSPLASH_PER_USER_LIMIT'] ?? 30),
    'cache_ttl' => (int)($_ENV['UNSPLASH_CACHE_TTL'] ?? 21600),
];

$settings['centrifugo'] = [
    'api_url' => $_ENV['CENTRIFUGO_API_URL'] ?? '',
    'api_key' => $_ENV['CENTRIFUGO_API_KEY'] ?? '',
    'hmac_secret' => $_ENV['CENTRIFUGO_HMAC_SECRET'] ?? '',
    'token_ttl' => (int)($_ENV['CENTRIFUGO_TOKEN_TTL'] ?? 900),
    'ws_url' => $_ENV['CENTRIFUGO_WS_URL'] ?? '',
    'timeout' => (int)($_ENV['CENTRIFUGO_TIMEOUT'] ?? 2),
    'enabled' => filter_var($_ENV['CENTRIFUGO_ENABLED'] ?? false, FILTER_VALIDATE_BOOLEAN),
    'issuer' => $_ENV['CENTRIFUGO_ISSUER'] ?? 'sinclear-api',
    'audience' => $_ENV['CENTRIFUGO_AUDIENCE'] ?? 'centrifugo',
    'proxy_key' => $_ENV['CENTRIFUGO_PROXY_KEY'] ?? '',
];

$settings['downloads'] = [
    'base_url' => $_ENV['DOWNLOADS_BASE_URL'] ?? 'https://sinclear.de/downloads',
];

$settings['vapid'] = [
    'public_key' => $_ENV['VAPID_PUBLIC_KEY'] ?? '',
    'private_key' => $_ENV['VAPID_PRIVATE_KEY'] ?? '',
    'subject' => $_ENV['VAPID_SUBJECT'] ?? 'mailto:contact@sinclear.de',
];

$settings['fcm'] = [
    'project_id' => $_ENV['FCM_PROJECT_ID'] ?? '',
    'client_email' => $_ENV['FCM_CLIENT_EMAIL'] ?? '',
    'private_key' => $_ENV['FCM_PRIVATE_KEY'] ?? '',
];

$settings['polls'] = [
    'anonymity_secret' => $_ENV['POLL_ANONYMITY_SECRET'] ?? '',
];

$settings['games'] = [
    'deadlock_base_url' => $_ENV['DEADLOCK_BASE_URL'] ?? 'https://api.deadlock-api.com',
    'deadlock_api_key' => $_ENV['DEADLOCK_API_KEY'] ?? '',
    'siege_base_url' => $_ENV['SIEGE_BASE_URL'] ?? 'https://api.stats.cc/siege',
    'siege_api_key' => $_ENV['SIEGE_API_KEY'] ?? '',
    'siege_refresh_interval' => (int)($_ENV['SIEGE_REFRESH_INTERVAL'] ?? 10800),
    'siege_daily_budget' => (int)($_ENV['SIEGE_DAILY_BUDGET'] ?? 155),
    'siege_quota_reserve' => (int)($_ENV['SIEGE_QUOTA_RESERVE'] ?? 25),
    'cache_ttl' => (int)($_ENV['GAMES_CACHE_TTL'] ?? 3600),
];

$settings['arcade'] = [
    'session_ttl' => (int)($_ENV['ARCADE_SESSION_TTL'] ?? 900),
    'plate_recognizer_api_key' => $_ENV['PLATE_RECOGNIZER_API_KEY'] ?? '',
    'plate_recognizer_base_url' => $_ENV['PLATE_RECOGNIZER_BASE_URL'] ?? 'https://api.platerecognizer.com/v1/plate-reader/',
];

$settings['minecraft'] = [
    'ingest_key'                       => $_ENV['MINECRAFT_INGEST_KEY'] ?? '',
    'max_body_bytes'                   => (int)($_ENV['MINECRAFT_MAX_BODY_BYTES'] ?? 2097152),
    'max_players'                      => (int)($_ENV['MINECRAFT_MAX_PLAYERS'] ?? 200),
    'max_stats_per_player'             => (int)($_ENV['MINECRAFT_MAX_STATS_PER_PLAYER'] ?? 10000),
    'rate_limit_per_minute'            => (int)($_ENV['MINECRAFT_RATE_LIMIT_PER_MINUTE'] ?? 30),
    'invalid_key_rate_limit_per_minute' => (int)($_ENV['MINECRAFT_INVALID_KEY_RATE_LIMIT_PER_MINUTE'] ?? 10),
    // DM-Bridge (eigenes Shared Secret, kurzlebige Centrifugo-Connection-JWTs).
    'chat_key'                         => $_ENV['MINECRAFT_CHAT_KEY'] ?? '',
    'chat_token_ttl'                   => (int)($_ENV['MINECRAFT_CHAT_TOKEN_TTL'] ?? 300),
    'chat_session_rate_limit_per_minute' => (int)($_ENV['MINECRAFT_CHAT_SESSION_RATE_LIMIT_PER_MINUTE'] ?? 30),
    'chat_rate_limit_per_minute'       => (int)($_ENV['MINECRAFT_CHAT_RATE_LIMIT_PER_MINUTE'] ?? 240),
    'version_manifest_url'             => $_ENV['MINECRAFT_VERSION_MANIFEST_URL'] ?? 'https://piston-meta.mojang.com/mc/game/version_manifest_v2.json',
    'profile_api_base_url'             => $_ENV['MINECRAFT_PROFILE_API_BASE_URL'] ?? 'https://api.mojang.com',
    'session_api_base_url'             => $_ENV['MINECRAFT_SESSION_API_BASE_URL'] ?? 'https://sessionserver.mojang.com',
    'avatar_base_url'                  => $_ENV['MINECRAFT_AVATAR_BASE_URL'] ?? 'https://mc-heads.net/avatar',
    // Oeffentliche Adresse je Server-ID (Format: `ServerId=host[:port],...`).
    // Nur Metadaten fuer den Live-Status im Client; die API fragt sie nie ab.
    'server_addresses'                 => $_ENV['MINECRAFT_SERVER_ADDRESSES'] ?? '',
];

$settings['external_data'] = [
    'infranode_base_url' => $_ENV['INFRANODE_BASE_URL'] ?? 'https://infranode.dev/api/v1',
    'open_meteo_base_url' => $_ENV['OPEN_METEO_BASE_URL'] ?? 'https://api.open-meteo.com/v1',
    'brightsky_base_url' => $_ENV['BRIGHTSKY_BASE_URL'] ?? 'https://api.brightsky.dev',
    'cache_ttl' => [
        'weather' => (int)($_ENV['EXTERNAL_DATA_CACHE_WEATHER'] ?? 600),
        'weather_warnings' => (int)($_ENV['EXTERNAL_DATA_CACHE_WARNINGS'] ?? 300),
        'pollen_uv' => (int)($_ENV['EXTERNAL_DATA_CACHE_POLLEN'] ?? 1800),
        'air_quality' => (int)($_ENV['EXTERNAL_DATA_CACHE_AIR'] ?? 600),
        'traffic' => (int)($_ENV['EXTERNAL_DATA_CACHE_TRAFFIC'] ?? 300),
        'holidays' => (int)($_ENV['EXTERNAL_DATA_CACHE_HOLIDAYS'] ?? 604800),
        'demographics' => (int)($_ENV['EXTERNAL_DATA_CACHE_DEMOGRAPHICS'] ?? 86400),
        'events' => (int)($_ENV['EXTERNAL_DATA_CACHE_EVENTS'] ?? 3600),
        'default' => (int)($_ENV['EXTERNAL_DATA_CACHE_DEFAULT'] ?? 1800),
    ],
];

return $settings;
