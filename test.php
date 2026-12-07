<?php

/*
 * abot-client: klien uji berbasis CLI.
 *
 * Interaktif:
 *   php test.php
 *
 * Sekali jalan:
 *   php test.php "halo"
 *   php test.php --json "apa kabar"
 *
 * Perintah di mode interaktif:
 *   /help              tampilkan bantuan
 *   /stats             info basis pengetahuan
 *   /dump <teks>       lihat skor semua pola (10 teratas)
 *   /teach <t> => <j>  tambah/ubah jawaban, pisahkan variasi dengan " | "
 *   /reload            muat ulang data.json
 *   /exit              keluar
 */

$config = require __DIR__ . '/config.php';
require_once __DIR__ . '/funcs.php';

function load_knowledge_or_die($file)
{
    $data = load_data($file);
    if ($data === false || !validate_knowledge($data)) {
        fwrite(STDERR, "Gagal memuat basis pengetahuan: " . $file . PHP_EOL);
        exit(1);
    }
    return $data;
}

function format_match($match)
{
    if (!empty($match['fallback'])) {
        return $match['response'] . '  [fallback, skor ' . $match['score'] . '%]';
    }
    return $match['response'] . '  [pola "' . $match['matched'] . '", skor ' . $match['score'] . '%]';
}

function print_help_lines()
{
    echo "Perintah:" . PHP_EOL;
    echo "  /help              bantuan ini" . PHP_EOL;
    echo "  /stats             info basis pengetahuan" . PHP_EOL;
    echo "  /dump <teks>       lihat skor kemiripan" . PHP_EOL;
    echo "  /teach <t> => <j>  tambah/ubah jawaban (variasi dipisah ' | ')" . PHP_EOL;
    echo "  /reload            muat ulang data.json" . PHP_EOL;
    echo "  /exit              keluar" . PHP_EOL;
}

function handle_dump($text, $knowledge)
{
    $rows = array();
    foreach ($knowledge as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $rows[] = array(
            'input' => isset($entry['input']) ? $entry['input'] : '',
            'score' => round(entry_score($text, $entry), 2),
        );
    }

    usort($rows, function ($a, $b) {
        return $b['score'] <=> $a['score'];
    });

    foreach (array_slice($rows, 0, 10) as $row) {
        echo str_pad((string) $row['score'], 7, ' ', STR_PAD_LEFT) . '%  ' . $row['input'] . PHP_EOL;
    }
}

$args = array_slice($argv, 1);

if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    echo "Pakai: php test.php [--json] [--dump] [\"teks\"]" . PHP_EOL;
    print_help_lines();
    exit(0);
}

$json_mode = false;
$dump_mode = false;
$one_shot = array();

foreach ($args as $arg) {
    if ($arg === '--json') {
        $json_mode = true;
    } elseif ($arg === '--dump') {
        $dump_mode = true;
    } else {
        $one_shot[] = $arg;
    }
}

$knowledge = load_knowledge_or_die($config['data_file']);

/* ------------------------------------------------------------------ */
/* Mode sekali jalan                                                  */
/* ------------------------------------------------------------------ */

if (count($one_shot) > 0) {
    $text = implode(' ', $one_shot);

    if ($dump_mode) {
        handle_dump($text, $knowledge);
        exit(0);
    }

    $match = get_match($text, $knowledge, $config['matching']);

    if ($json_mode) {
        echo json_encode($match, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    } else {
        echo format_match($match) . PHP_EOL;
    }
    exit(0);
}

/* ------------------------------------------------------------------ */
/* Mode interaktif                                                    */
/* ------------------------------------------------------------------ */

echo "abot-client (ketik /help untuk bantuan, /exit untuk keluar)" . PHP_EOL;

while (true) {
    $line = readline("Me: ");
    if ($line === false) {
        echo PHP_EOL;
        exit(0);
    }

    $text = trim($line);
    if ($text === '') {
        continue;
    }

    if ($text === '/exit' || $text === '/quit') {
        exit(0);
    }

    if ($text === '/help') {
        print_help_lines();
        continue;
    }

    if ($text === '/reload') {
        $knowledge = load_knowledge_or_die($config['data_file']);
        echo "Bot: data.json dimuat ulang (" . count($knowledge) . " entri)." . PHP_EOL;
        continue;
    }

    if ($text === '/stats') {
        echo "Bot: " . count($knowledge) . " entri, skor minimum "
            . $config['matching']['min_score'] . "%." . PHP_EOL;
        continue;
    }

    if (strpos($text, '/dump ') === 0) {
        handle_dump(trim(substr($text, 6)), $knowledge);
        continue;
    }

    if (strpos($text, '/teach ') === 0) {
        $payload = trim(substr($text, 7));
        $parts = explode('=>', $payload, 2);
        if (count($parts) !== 2 || trim($parts[0]) === '' || trim($parts[1]) === '') {
            echo "Bot: format /teach <pertanyaan> => <jawaban1 | jawaban2>" . PHP_EOL;
            continue;
        }

        $new_input = trim($parts[0]);
        $new_responses = array_map('trim', explode('|', $parts[1]));
        $result = teach_entry($config['data_file'], $new_input, $new_responses);

        if (empty($result['ok'])) {
            echo "Bot: gagal menyimpan data (" . $result['error'] . ")." . PHP_EOL;
            continue;
        }

        $knowledge = load_knowledge_or_die($config['data_file']);
        echo "Bot: " . (!empty($result['updated']) ? 'entri diperbarui' : 'entri ditambahkan')
            . ". Total " . $result['total'] . " entri." . PHP_EOL;
        continue;
    }

    $match = get_match($text, $knowledge, $config['matching']);
    echo "Bot: " . format_match($match) . PHP_EOL;
}
