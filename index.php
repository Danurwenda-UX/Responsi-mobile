<?php

/*
 * abot API server.
 *
 * Endpoint utama tetap sama seperti versi lama:
 *   GET index.php?key=qna-st407&input=halo
 *
 * Fitur tambahan:
 *   - POST + JSON body
 *   - action=health | stats | teach
 *   - API key lewat ?key=, X-API-Key, atau Authorization: Bearer
 *   - rate limit, logging, statistik, CORS
 */

$config = require __DIR__ . '/config.php';
require_once __DIR__ . '/funcs.php';

$started_at = microtime(true);
$request_id = bin2hex(random_bytes(8));

/* ------------------------------------------------------------------ */
/* CORS                                                               */
/* ------------------------------------------------------------------ */

header('Access-Control-Allow-Origin: ' . $config['cors']['allow_origin']);
header('Access-Control-Allow-Methods: ' . $config['cors']['allow_methods']);
header('Access-Control-Allow-Headers: ' . $config['cors']['allow_headers']);
header('Access-Control-Max-Age: ' . $config['cors']['max_age']);
header('X-Request-Id: ' . $request_id);

$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/* ------------------------------------------------------------------ */
/* Baca parameter (GET + body POST)                                   */
/* ------------------------------------------------------------------ */

$params = array_merge($_GET, $_POST);

$raw_body = file_get_contents('php://input');
$body_is_invalid_json = false;
if (is_string($raw_body) && trim($raw_body) !== '') {
    $content_type = isset($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : '';
    $decoded = json_decode($raw_body, true);

    if (is_array($decoded)) {
        $params = array_merge($params, $decoded);
    } elseif (stripos($content_type, 'application/json') !== false) {
        $body_is_invalid_json = true;
    } else {
        $form = array();
        parse_str($raw_body, $form);
        if (is_array($form)) {
            $params = array_merge($params, $form);
        }
    }
}

$action = isset($params['action']) && is_string($params['action'])
    ? strtolower(trim($params['action']))
    : 'chat';
if ($action === '') {
    $action = 'chat';
}

/* ------------------------------------------------------------------ */
/* Helper output                                                      */
/* ------------------------------------------------------------------ */

$finish = function ($status_code, $payload, $context = array()) use (
    $config,
    $started_at,
    $request_id,
    $method,
    $action
) {
    $latency_ms = round((microtime(true) - $started_at) * 1000, 2);
    $payload['request_id'] = $request_id;
    $payload['action'] = $action;
    $payload['latency_ms'] = $latency_ms;

    if (!empty($config['logging']['enabled'])) {
        append_json_line($config['log_file'], array(
            'time' => date('Y-m-d H:i:s'),
            'request_id' => $request_id,
            'method' => $method,
            'action' => $action,
            'ip' => client_ip(),
            'status' => $status_code,
            'message' => isset($payload['message']) ? $payload['message'] : null,
            'input' => isset($payload['input']) ? $payload['input'] : null,
            'matched' => isset($payload['matched']) ? $payload['matched'] : null,
            'score' => isset($payload['score']) ? $payload['score'] : null,
            'fallback' => isset($payload['fallback']) ? $payload['fallback'] : null,
            'latency_ms' => $latency_ms,
        ));
    }

    if (!empty($context['count_stats'])) {
        bump_stats(
            $config['stats_file'],
            $action,
            !empty($payload['fallback']),
            !empty($context['teach'])
        );
    }

    http_response_code($status_code);
    header('Content-Type: application/json; charset=utf-8');

    if (!empty($context['headers']) && is_array($context['headers'])) {
        foreach ($context['headers'] as $header) {
            header($header);
        }
    }

    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

$base = array(
    'timestamp' => date('Y-m-d H:i:s'),
    'status' => 'OK',
    'message' => 'OK',
    'input' => null,
    'response' => null,
);

/* ------------------------------------------------------------------ */
/* Validasi method & body                                             */
/* ------------------------------------------------------------------ */

if (!in_array($method, array('GET', 'POST'), true)) {
    $payload = $base;
    $payload['status'] = 'error';
    $payload['message'] = 'Method not allowed. Use GET or POST.';
    $finish(405, $payload);
}

if ($body_is_invalid_json) {
    $payload = $base;
    $payload['status'] = 'error';
    $payload['message'] = 'Invalid JSON body.';
    $finish(400, $payload);
}

/* ------------------------------------------------------------------ */
/* action=health (publik)                                             */
/* ------------------------------------------------------------------ */

if ($action === 'health') {
    $knowledge = load_data($config['data_file']);
    $valid = is_array($knowledge) && validate_knowledge($knowledge);

    $payload = $base;
    $payload['message'] = 'OK';
    $payload['php_version'] = PHP_VERSION;
    $payload['knowledge'] = array(
        'file' => basename($config['data_file']),
        'exists' => is_file($config['data_file']),
        'writable' => is_writable($config['data_file']),
        'valid' => $valid,
        'entries' => $valid ? count($knowledge) : 0,
    );
    $payload['rate_limit'] = array(
        'enabled' => !empty($config['rate_limit']['enabled']),
        'max_requests' => (int) $config['rate_limit']['max_requests'],
        'window_seconds' => (int) $config['rate_limit']['window_seconds'],
    );

    $finish(200, $payload, array('count_stats' => true));
}

/* ------------------------------------------------------------------ */
/* action=stats                                                       */
/* ------------------------------------------------------------------ */

if ($action === 'stats') {
    $key = request_key($params);
    if (!key_matches($key, $config['api_key'])) {
        $payload = $base;
        $payload['status'] = 'error';
        $payload['message'] = 'API Key is not valid.';
        $finish(401, $payload);
    }

    $knowledge = load_data($config['data_file']);
    $valid = is_array($knowledge) && validate_knowledge($knowledge);

    $payload = $base;
    $payload['message'] = 'OK';
    $payload['stats'] = read_json_file($config['stats_file'], array(
        'started_at' => null,
        'total_requests' => 0,
        'by_action' => array(),
        'fallback_count' => 0,
        'teach_count' => 0,
        'last_request_at' => null,
    ));
    $payload['knowledge'] = array(
        'file' => basename($config['data_file']),
        'valid' => $valid,
        'entries' => $valid ? count($knowledge) : 0,
    );

    $finish(200, $payload, array('count_stats' => true));
}

/* ------------------------------------------------------------------ */
/* action=teach (POST + admin key)                                    */
/* ------------------------------------------------------------------ */

if ($action === 'teach') {
    if ($method !== 'POST') {
        $payload = $base;
        $payload['status'] = 'error';
        $payload['message'] = 'Method not allowed. Use POST for action=teach.';
        $finish(405, $payload);
    }

    $admin_key = admin_request_key($params);
    if (!key_matches($admin_key, $config['admin_key'])) {
        $payload = $base;
        $payload['status'] = 'error';
        $payload['message'] = 'Admin Key is not valid.';
        $finish(401, $payload);
    }

    $new_input = isset($params['input']) && is_string($params['input']) ? trim($params['input']) : '';
    $new_responses = isset($params['response']) ? $params['response'] : null;
    $new_keywords = isset($params['keywords']) ? $params['keywords'] : array();
    $merge = !empty($params['merge']);

    if ($new_input === '' || $new_responses === null) {
        $payload = $base;
        $payload['status'] = 'error';
        $payload['message'] = "Missing required parameters: 'input' and 'response'.";
        $finish(422, $payload);
    }

    if (strlen($new_input) > (int) $config['max_input_length']) {
        $payload = $base;
        $payload['status'] = 'error';
        $payload['message'] = 'Input is too long.';
        $finish(422, $payload);
    }

    $result = teach_entry(
        $config['data_file'],
        $new_input,
        $new_responses,
        $new_keywords,
        $merge
    );

    if (empty($result['ok'])) {
        $payload = $base;
        $payload['status'] = 'error';
        $payload['message'] = $result['error'] === 'payload'
            ? 'Invalid payload. Provide input and at least one non-empty response.'
            : 'Failed to save knowledge base.';
        $finish($result['error'] === 'payload' ? 422 : 500, $payload);
    }

    $payload = $base;
    $payload['status'] = 'OK';
    $payload['message'] = !empty($result['updated']) ? 'Entry updated.' : 'Entry added.';
    $payload['input'] = $new_input;
    $payload['entry'] = $result['entry'];
    $payload['total_entries'] = $result['total'];

    $finish(200, $payload, array('count_stats' => true, 'teach' => true));
}

/* ------------------------------------------------------------------ */
/* action tidak dikenal                                                */
/* ------------------------------------------------------------------ */

if ($action !== 'chat') {
    $payload = $base;
    $payload['status'] = 'error';
    $payload['message'] = 'Unknown action: ' . $action;
    $finish(404, $payload);
}

/* ------------------------------------------------------------------ */
/* action=chat (default, GET atau POST)                               */
/* ------------------------------------------------------------------ */

$key = request_key($params);
$input = isset($params['input']) && is_string($params['input'])
    ? $params['input']
    : (isset($params['q']) && is_string($params['q']) ? $params['q'] : null);

if ($key === null || $input === null) {
    $payload = $base;
    $payload['status'] = 'error';
    $payload['message'] = "Missing required parameters: 'key' and 'input'.";
    $finish(400, $payload);
}

if (!key_matches($key, $config['api_key'])) {
    $payload = $base;
    $payload['status'] = 'error';
    $payload['message'] = 'API Key is not valid.';
    $finish(401, $payload);
}

$input = trim($input);
if ($input === '') {
    $payload = $base;
    $payload['status'] = 'error';
    $payload['message'] = "Parameter 'input' must not be empty.";
    $finish(400, $payload);
}

if (strlen($input) > (int) $config['max_input_length']) {
    $payload = $base;
    $payload['status'] = 'error';
    $payload['message'] = 'Input is too long.';
    $finish(422, $payload);
}

$rate_headers = array();
if (!empty($config['rate_limit']['enabled'])) {
    $identifier = substr(hash('sha256', $key . '|' . client_ip()), 0, 16);
    $rate = check_rate_limit(
        $config['rate_file'],
        $identifier,
        (int) $config['rate_limit']['max_requests'],
        (int) $config['rate_limit']['window_seconds']
    );

    $rate_headers[] = 'X-RateLimit-Limit: ' . $rate['limit'];
    $rate_headers[] = 'X-RateLimit-Remaining: ' . $rate['remaining'];
    $rate_headers[] = 'X-RateLimit-Window: ' . $rate['window'];

    if (empty($rate['allowed'])) {
        $payload = $base;
        $payload['status'] = 'error';
        $payload['message'] = 'Too many requests. Please slow down.';
        $payload['input'] = $input;
        $payload['retry_after'] = $rate['retry_after'];
        $rate_headers[] = 'Retry-After: ' . $rate['retry_after'];
        $finish(429, $payload, array('headers' => $rate_headers));
    }
}

$knowledge = load_data($config['data_file']);
if ($knowledge === false || !is_array($knowledge) || !validate_knowledge($knowledge)) {
    $payload = $base;
    $payload['status'] = 'error';
    $payload['message'] = 'Failed to load knowledge base.';
    $finish(500, $payload, array('headers' => $rate_headers));
}

$match = get_match($input, $knowledge, $config['matching']);

$payload = $base;
$payload['status'] = 'OK';
$payload['message'] = 'OK';
$payload['input'] = $input;
$payload['response'] = $match['response'];
$payload['matched'] = $match['matched'];
$payload['score'] = $match['score'];
$payload['fallback'] = $match['fallback'];

if (isset($params['session_id']) && is_string($params['session_id'])) {
    $payload['session_id'] = $params['session_id'];
}

$finish(200, $payload, array(
    'headers' => $rate_headers,
    'count_stats' => true,
));
