<?php

/*
 * Konfigurasi terpusat untuk abot.
 *
 * Semua nilai bisa diubah lewat environment variable supaya aman dipakai
 * di server tanpa mengedit file ini. Contoh:
 *
 *   ABOT_API_KEY=rahasia-sekali php -S localhost:8080
 *
 * Nilai default sengaja dipertahankan sama dengan versi lama supaya
 * kompatibel: key "qna-st407".
 */

$storage_dir = getenv('ABOT_STORAGE_DIR') !== false
    ? getenv('ABOT_STORAGE_DIR')
    : __DIR__ . '/logs';

$data_file = getenv('ABOT_DATA_FILE') !== false
    ? getenv('ABOT_DATA_FILE')
    : __DIR__ . '/data.json';

return array(
    // Key untuk client biasa (chat, health, stats).
    'api_key' => getenv('ABOT_API_KEY') !== false ? getenv('ABOT_API_KEY') : 'qna-st407',

    // Key khusus untuk menambah/mengubah data lewat endpoint "teach".
    'admin_key' => getenv('ABOT_ADMIN_KEY') !== false ? getenv('ABOT_ADMIN_KEY') : 'qna-st407-admin',

    // Lokasi file.
    'data_file' => $data_file,
    'log_file' => $storage_dir . '/requests.log',
    'stats_file' => $storage_dir . '/stats.json',
    'rate_file' => $storage_dir . '/ratelimit.json',

    // Batas panjang input supaya server tidak dibanjiri teks raksasa.
    'max_input_length' => (int) (getenv('ABOT_MAX_INPUT') !== false ? getenv('ABOT_MAX_INPUT') : 1000),

    'cors' => array(
        'allow_origin' => getenv('ABOT_CORS_ORIGIN') !== false ? getenv('ABOT_CORS_ORIGIN') : '*',
        'allow_methods' => 'GET, POST, OPTIONS',
        'allow_headers' => 'Content-Type, X-API-Key, X-Admin-Key, Authorization',
        'max_age' => 86400,
    ),

    'matching' => array(
        // Skor minimum (0-100). Di bawah ini dianggap tidak cocok.
        'min_score' => (float) (getenv('ABOT_MIN_SCORE') !== false ? getenv('ABOT_MIN_SCORE') : 45),

        // Jawaban cadangan kalau tidak ada pola yang cukup mirip.
        'fallbacks' => array(
            'Maaf, aku belum paham pertanyaan itu. Coba pakai kata lain ya.',
            'Hmm, aku belum punya jawaban untuk itu. Boleh dijelaskan dengan cara lain?',
            'Aku belum menemukan jawaban yang cocok. Coba tanyakan hal lain dulu, ya.',
            'Sepertinya itu di luar pengetahuanku. Mau tanya soal vibe coding atau sapaan?',
        ),
    ),

    'rate_limit' => array(
        'enabled' => filter_var(
            getenv('ABOT_RATE_LIMIT') !== false ? getenv('ABOT_RATE_LIMIT') : 'true',
            FILTER_VALIDATE_BOOL
        ),
        'max_requests' => (int) (getenv('ABOT_RATE_MAX') !== false ? getenv('ABOT_RATE_MAX') : 60),
        'window_seconds' => (int) (getenv('ABOT_RATE_WINDOW') !== false ? getenv('ABOT_RATE_WINDOW') : 60),
    ),

    'logging' => array(
        'enabled' => filter_var(
            getenv('ABOT_LOG') !== false ? getenv('ABOT_LOG') : 'true',
            FILTER_VALIDATE_BOOL
        ),
    ),
);
