<?php

/*
 * Logika inti abot.
 *
 * Fungsi utama yang dipertahankan dari versi lama:
 *   - load_data($file)              -> baca data.json
 *   - normalize($input)             -> normalisasi teks
 *   - get_response($input, $qna)    -> ambil satu jawaban (string)
 *
 * Tambahan:
 *   - get_match()                   -> hasil lengkap (jawaban + skor + pola)
 *   - text_similarity()             -> kemiripan berbasis similar_text + token
 *   - render_response()             -> placeholder dinamis {time}, {date}, dll.
 *   - check_rate_limit()            -> pembatas jumlah request
 *   - bump_stats() / read_json_file()
 *   - teach_entry()                 -> tambah/ubah data lewat API
 */

/* ------------------------------------------------------------------ */
/* Data                                                               */
/* ------------------------------------------------------------------ */

function load_data($file_name)
{
    if (!is_file($file_name)) {
        return false;
    }

    $json_data = file_get_contents($file_name);
    if ($json_data === false) {
        return false;
    }

    return json_decode($json_data, true);
}

function validate_knowledge($data)
{
    if (!is_array($data) || count($data) === 0) {
        return false;
    }

    foreach ($data as $entry) {
        if (!is_array($entry) || !isset($entry['input']) || !is_string($entry['input'])) {
            return false;
        }
        if (!array_key_exists('response', $entry)) {
            return false;
        }

        $responses = is_array($entry['response']) ? $entry['response'] : array($entry['response']);
        if (count($responses) === 0) {
            return false;
        }
        foreach ($responses as $response) {
            if (!is_string($response)) {
                return false;
            }
        }
    }

    return true;
}

function ensure_dir($file)
{
    $dir = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
}

function write_json_file($file, $data)
{
    ensure_dir($file);

    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }

    $tmp = $file . '.tmp.' . getmypid();
    if (file_put_contents($tmp, $json . PHP_EOL, LOCK_EX) === false) {
        return false;
    }

    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }

    return true;
}

function read_json_file($file, $default = array())
{
    if (!is_file($file)) {
        return $default;
    }

    $raw = file_get_contents($file);
    if ($raw === false || trim($raw) === '') {
        return $default;
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : $default;
}

/* ------------------------------------------------------------------ */
/* Teks & pencocokan                                                  */
/* ------------------------------------------------------------------ */

function normalize($input)
{
    $clean = trim((string) $input);
    $clean = function_exists('mb_strtolower')
        ? mb_strtolower($clean, 'UTF-8')
        : strtolower($clean);

    // Ganti semua tanda baca / karakter aneh dengan spasi.
    $replaced = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $clean);
    if ($replaced === null) {
        // Fallback kalau input bukan UTF-8 yang valid.
        $replaced = preg_replace('/[^a-z0-9]+/i', ' ', $clean);
    }
    $clean = $replaced;

    $clean = preg_replace('/\s+/u', ' ', $clean);
    if ($clean === null) {
        $clean = preg_replace('/\s+/', ' ', (string) $replaced);
    }

    return trim($clean);
}

function compact_text($input)
{
    return str_replace(' ', '', normalize($input));
}

function tokenize($input)
{
    $normalized = normalize($input);
    if ($normalized === '') {
        return array();
    }

    $tokens = preg_split('/\s+/u', $normalized);
    if (!is_array($tokens)) {
        return array();
    }

    return array_values(array_unique($tokens));
}

/**
 * Skor kemiripan 0-100 dari dua teks.
 *
 * Gabungan tiga pendekatan supaya lebih tahan terhadap variasi:
 *   1. similar_text pada teks tanpa spasi
 *   2. Jaccard similarity pada token/kata
 *   3. bonus kalau salah satu teks mengandung teks lainnya
 */
function text_similarity($a, $b)
{
    $ca = compact_text($a);
    $cb = compact_text($b);

    if ($ca === '' || $cb === '') {
        return 0.0;
    }
    if ($ca === $cb) {
        return 100.0;
    }

    $contain = 0.0;
    $len_a = strlen($ca);
    $len_b = strlen($cb);
    if ($len_a >= 3 && $len_b >= 3) {
        $is_contained = (strpos($ca, $cb) !== false) || (strpos($cb, $ca) !== false);
        if ($is_contained) {
            $ratio = min($len_a, $len_b) / max($len_a, $len_b);
            $contain = 80.0 + (20.0 * $ratio);
        }
    }

    similar_text($ca, $cb, $percent);

    $tokens_a = tokenize($a);
    $tokens_b = tokenize($b);
    $jaccard = 0.0;
    if (count($tokens_a) > 0 && count($tokens_b) > 0) {
        $intersection = count(array_intersect($tokens_a, $tokens_b));
        $union = count(array_unique(array_merge($tokens_a, $tokens_b)));
        $jaccard = $union > 0 ? ($intersection / $union) * 100.0 : 0.0;
    }

    $score = ($percent * 0.55) + ($jaccard * 0.45);
    return max($score, $contain);
}

/**
 * Helper debug lama: cetak skor kemiripan semua entri.
 * Dipertahankan agar kode lama yang memanggilnya tetap jalan.
 */
function scoredump($input, $qna)
{
    foreach ($qna as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $pattern = isset($entry['input']) ? $entry['input'] : '';
        echo $input . ' <> ' . $pattern . "\t" . round(entry_score($input, $entry), 2) . PHP_EOL;
    }
}

function entry_score($input, $entry)
{
    $score = text_similarity($input, isset($entry['input']) ? $entry['input'] : '');

    // "keywords" adalah alias opsional supaya satu entri bisa cocok
    // dengan banyak variasi pertanyaan.
    if (isset($entry['keywords']) && is_array($entry['keywords'])) {
        foreach ($entry['keywords'] as $keyword) {
            if (!is_string($keyword) || trim($keyword) === '') {
                continue;
            }
            $keyword_score = text_similarity($input, $keyword);
            if ($keyword_score > $score) {
                $score = $keyword_score;
            }
        }
    }

    return $score;
}

/* ------------------------------------------------------------------ */
/* Placeholder dinamis                                                */
/* ------------------------------------------------------------------ */

function indonesian_day_name($timestamp = null)
{
    $timestamp = $timestamp === null ? time() : $timestamp;
    $days = array(
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu',
    );
    return $days[(int) date('N', $timestamp)];
}

function indonesian_month_name($timestamp = null)
{
    $timestamp = $timestamp === null ? time() : $timestamp;
    $months = array(
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    );
    return $months[(int) date('n', $timestamp)];
}

function greeting_by_hour($timestamp = null)
{
    $timestamp = $timestamp === null ? time() : $timestamp;
    $hour = (int) date('G', $timestamp);
    if ($hour < 11) {
        return 'Selamat pagi';
    }
    if ($hour < 15) {
        return 'Selamat siang';
    }
    if ($hour < 18) {
        return 'Selamat sore';
    }
    return 'Selamat malam';
}

/**
 * Mengganti placeholder di jawaban data.json.
 * Contoh: "Sekarang jam {time}." -> "Sekarang jam 14:05."
 */
function render_response($text)
{
    $now = time();
    $replacements = array(
        '{time}' => date('H:i', $now),
        '{date}' => date('j', $now) . ' ' . indonesian_month_name($now) . ' ' . date('Y', $now),
        '{day}' => indonesian_day_name($now),
        '{month}' => indonesian_month_name($now),
        '{year}' => date('Y', $now),
        '{datetime}' => date('Y-m-d H:i:s', $now),
        '{greeting}' => greeting_by_hour($now),
    );

    return strtr((string) $text, $replacements);
}

/* ------------------------------------------------------------------ */
/* Pencarian jawaban                                                  */
/* ------------------------------------------------------------------ */

function pick_random($items)
{
    $items = array_values($items);
    if (count($items) === 0) {
        return null;
    }
    return $items[random_int(0, count($items) - 1)];
}

/**
 * Cari jawaban terbaik dan kembalikan detail lengkap.
 *
 * @return array{response:string|null, matched:string|null, score:float, index:int|null, fallback:bool}
 */
function get_match($input, $qna, $options = array())
{
    $min_score = isset($options['min_score']) ? (float) $options['min_score'] : 45.0;
    $fallbacks = isset($options['fallbacks']) && is_array($options['fallbacks'])
        ? $options['fallbacks']
        : array('Maaf, aku belum paham pertanyaan itu.');

    if (!is_array($qna) || count($qna) === 0) {
        return array(
            'response' => render_response(pick_random($fallbacks)),
            'matched' => null,
            'score' => 0.0,
            'index' => null,
            'fallback' => true,
        );
    }

    $best_index = null;
    $best_score = -1.0;

    foreach ($qna as $index => $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $score = entry_score($input, $entry);
        if ($score > $best_score) {
            $best_score = $score;
            $best_index = $index;
        }
    }

    if ($best_index === null || $best_score < $min_score) {
        return array(
            'response' => render_response(pick_random($fallbacks)),
            'matched' => null,
            'score' => round(max(0.0, $best_score), 2),
            'index' => null,
            'fallback' => true,
        );
    }

    $entry = $qna[$best_index];
    $responses = isset($entry['response']) ? $entry['response'] : array();
    if (!is_array($responses)) {
        $responses = array($responses);
    }

    $responses = array_values(array_filter($responses, 'is_string'));
    if (count($responses) === 0) {
        return array(
            'response' => render_response(pick_random($fallbacks)),
            'matched' => null,
            'score' => round($best_score, 2),
            'index' => null,
            'fallback' => true,
        );
    }

    return array(
        'response' => render_response(pick_random($responses)),
        'matched' => isset($entry['input']) ? $entry['input'] : null,
        'score' => round($best_score, 2),
        'index' => $best_index,
        'fallback' => false,
    );
}

/**
 * Versi lama: hanya mengembalikan string jawaban.
 */
function get_response($input, $qna, $options = array())
{
    $match = get_match($input, $qna, $options);
    return $match['response'];
}

/* ------------------------------------------------------------------ */
/* Statistik, log, rate limit                                         */
/* ------------------------------------------------------------------ */

function append_json_line($file, $record)
{
    ensure_dir($file);

    $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($line === false) {
        return false;
    }

    return file_put_contents($file, $line . PHP_EOL, FILE_APPEND | LOCK_EX) !== false;
}

function bump_stats($file, $action, $is_fallback = false, $is_teach = false)
{
    ensure_dir($file);

    $handle = @fopen($file, 'c+');
    if ($handle === false) {
        return false;
    }
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        return false;
    }

    $raw = stream_get_contents($handle);
    $stats = array();
    if ($raw !== false && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $stats = $decoded;
        }
    }

    if (!isset($stats['started_at'])) {
        $stats['started_at'] = date('Y-m-d H:i:s');
    }
    if (!isset($stats['total_requests']) || !is_int($stats['total_requests'])) {
        $stats['total_requests'] = 0;
    }
    if (!isset($stats['by_action']) || !is_array($stats['by_action'])) {
        $stats['by_action'] = array();
    }
    if (!isset($stats['fallback_count']) || !is_int($stats['fallback_count'])) {
        $stats['fallback_count'] = 0;
    }
    if (!isset($stats['teach_count']) || !is_int($stats['teach_count'])) {
        $stats['teach_count'] = 0;
    }

    $stats['total_requests']++;
    $stats['by_action'][$action] = isset($stats['by_action'][$action])
        ? $stats['by_action'][$action] + 1
        : 1;
    if ($is_fallback) {
        $stats['fallback_count']++;
    }
    if ($is_teach) {
        $stats['teach_count']++;
    }
    $stats['last_request_at'] = date('Y-m-d H:i:s');

    rewind($handle);
    ftruncate($handle, 0);
    fwrite(
        $handle,
        json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL
    );
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);

    return true;
}

/**
 * Sliding-window rate limit sederhana berbasis file.
 *
 * @return array{allowed:bool, remaining:int, retry_after:int, limit:int, window:int}
 */
function check_rate_limit($file, $identifier, $max, $window)
{
    $now = time();
    $result = array(
        'allowed' => true,
        'remaining' => $max,
        'retry_after' => 0,
        'limit' => $max,
        'window' => $window,
    );

    if ($max <= 0 || $window <= 0) {
        return $result;
    }

    ensure_dir($file);

    $handle = @fopen($file, 'c+');
    if ($handle === false) {
        // Kalau file tidak bisa ditulis, jangan blokir pengguna.
        return $result;
    }
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        return $result;
    }

    $raw = stream_get_contents($handle);
    $store = array('hits' => array());
    if ($raw !== false && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && isset($decoded['hits']) && is_array($decoded['hits'])) {
            $store = $decoded;
        }
    }

    $cutoff = $now - $window;
    $hits = array();
    foreach ($store['hits'] as $id => $timestamps) {
        if (!is_array($timestamps)) {
            continue;
        }
        $kept = array();
        foreach ($timestamps as $timestamp) {
            if (is_int($timestamp) && $timestamp > $cutoff) {
                $kept[] = $timestamp;
            }
        }
        if (count($kept) > 0) {
            $hits[$id] = $kept;
        }
    }

    $current = isset($hits[$identifier]) ? $hits[$identifier] : array();
    $allowed = count($current) < $max;
    $retry_after = 0;

    if ($allowed) {
        $current[] = $now;
        $hits[$identifier] = $current;
    } else {
        $oldest = min($current);
        $retry_after = max(1, ($oldest + $window) - $now);
    }

    $store['hits'] = $hits;

    rewind($handle);
    ftruncate($handle, 0);
    fwrite(
        $handle,
        json_encode($store, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL
    );
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);

    $result['allowed'] = $allowed;
    $result['remaining'] = $allowed ? max(0, $max - count($current)) : 0;
    $result['retry_after'] = $retry_after;

    return $result;
}

/* ------------------------------------------------------------------ */
/* "Teach" (tambah/ubah pengetahuan lewat API)                        */
/* ------------------------------------------------------------------ */

function clean_response_list($responses)
{
    if (is_string($responses)) {
        $responses = array($responses);
    }
    if (!is_array($responses)) {
        return array();
    }

    $clean = array();
    foreach ($responses as $response) {
        if (!is_string($response)) {
            continue;
        }
        $response = trim($response);
        if ($response !== '') {
            $clean[] = $response;
        }
    }

    return array_values(array_unique($clean));
}

function clean_keyword_list($keywords)
{
    if (is_string($keywords)) {
        $keywords = explode(',', $keywords);
    }
    if (!is_array($keywords)) {
        return array();
    }

    $clean = array();
    foreach ($keywords as $keyword) {
        if (!is_string($keyword)) {
            continue;
        }
        $keyword = trim($keyword);
        if ($keyword !== '') {
            $clean[] = $keyword;
        }
    }

    return array_values(array_unique($clean));
}

/**
 * Tambah entri baru atau ubah entri yang sudah ada (dicocokkan dari input).
 *
 * @return array{ok:bool, error?:string, entry?:array, total?:int, updated?:bool}
 */
function teach_entry($file, $input, $responses, $keywords = array(), $merge = false)
{
    $data = load_data($file);
    if ($data === false || !is_array($data)) {
        return array('ok' => false, 'error' => 'data');
    }

    $input = trim((string) $input);
    $responses = clean_response_list($responses);
    $keywords = clean_keyword_list($keywords);

    if ($input === '' || count($responses) === 0) {
        return array('ok' => false, 'error' => 'payload');
    }

    $target = normalize($input);
    $found_index = -1;

    foreach ($data as $index => $entry) {
        if (!is_array($entry) || !isset($entry['input']) || !is_string($entry['input'])) {
            continue;
        }
        if (normalize($entry['input']) === $target) {
            $found_index = $index;
            break;
        }
    }

    $updated = $found_index >= 0;
    $entry = array(
        'input' => $input,
        'response' => $responses,
    );

    if ($updated && $merge) {
        $existing_responses = isset($data[$found_index]['response'])
            ? clean_response_list($data[$found_index]['response'])
            : array();
        $entry['response'] = array_values(array_unique(array_merge($existing_responses, $responses)));

        if (count($keywords) === 0 && isset($data[$found_index]['keywords'])) {
            $keywords = clean_keyword_list($data[$found_index]['keywords']);
        }
    }

    if (count($keywords) > 0) {
        $entry['keywords'] = $keywords;
    }

    if ($updated) {
        $data[$found_index] = $entry;
    } else {
        $data[] = $entry;
    }

    if (!write_json_file($file, $data)) {
        return array('ok' => false, 'error' => 'write');
    }

    return array(
        'ok' => true,
        'entry' => $entry,
        'total' => count($data),
        'updated' => $updated,
    );
}

/* ------------------------------------------------------------------ */
/* Helper request                                                     */
/* ------------------------------------------------------------------ */

function client_ip()
{
    return isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown';
}

function request_key($params)
{
    if (isset($params['key']) && is_string($params['key']) && $params['key'] !== '') {
        return $params['key'];
    }

    if (isset($_SERVER['HTTP_X_API_KEY']) && is_string($_SERVER['HTTP_X_API_KEY'])) {
        return $_SERVER['HTTP_X_API_KEY'];
    }

    $authorization = isset($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '';
    if (is_string($authorization) && stripos($authorization, 'Bearer ') === 0) {
        return trim(substr($authorization, 7));
    }

    return null;
}

function admin_request_key($params)
{
    if (isset($params['admin_key']) && is_string($params['admin_key']) && $params['admin_key'] !== '') {
        return $params['admin_key'];
    }

    if (isset($_SERVER['HTTP_X_ADMIN_KEY']) && is_string($_SERVER['HTTP_X_ADMIN_KEY'])) {
        return $_SERVER['HTTP_X_ADMIN_KEY'];
    }

    return null;
}

function key_matches($given, $expected)
{
    if (!is_string($given) || !is_string($expected) || $expected === '') {
        return false;
    }

    return hash_equals($expected, $given);
}
