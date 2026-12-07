<?php

/*
 * Uji cepat logika inti tanpa HTTP.
 *
 * Jalankan:
 *   php tests/smoke.php
 */

$config = require __DIR__ . '/../config.php';
require_once __DIR__ . '/../funcs.php';

$passed = 0;
$failed = 0;

function check($name, $condition, $detail = '')
{
    global $passed, $failed;

    if ($condition) {
        $passed++;
        echo "[PASS] " . $name . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] " . $name;
        if ($detail !== '') {
            echo " -> " . $detail;
        }
        echo PHP_EOL;
    }
}

function tmp_file($name)
{
    $dir = sys_get_temp_dir() . '/abot-tests-' . getmypid();
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    return $dir . '/' . $name;
}

/* ------------------------------------------------------------------ */
/* Normalisasi                                                        */
/* ------------------------------------------------------------------ */

check(
    'normalize mempertahankan spasi tunggal',
    normalize('  Halo,   apa kabar? ') === 'halo apa kabar',
    normalize('  Halo,   apa kabar? ')
);

check(
    'compact_text menghapus spasi',
    compact_text(' Halo, apa kabar? ') === 'haloapakabar',
    compact_text(' Halo, apa kabar? ')
);

check(
    'tokenize memecah kata',
    tokenize('apa kabar dunia') === array('apa', 'kabar', 'dunia')
);

/* ------------------------------------------------------------------ */
/* Pencocokan                                                         */
/* ------------------------------------------------------------------ */

$knowledge = load_data($config['data_file']);
check('data.json valid', validate_knowledge($knowledge));

$match = get_match('halo', $knowledge, $config['matching']);
check('pertanyaan "halo" tidak fallback', $match['fallback'] === false);
check('pertanyaan "halo" cocok dengan pola halo', $match['matched'] === 'halo');
check('pertanyaan "halo" skor 100', $match['score'] == 100.0, (string) $match['score']);

$match = get_match('halo apa kabar', $knowledge, $config['matching']);
check('pertanyaan "halo apa kabar" cocok dengan pola yang tepat', $match['matched'] === 'halo apa kabar');

$match = get_match('kamu bisa apa aja', $knowledge, $config['matching']);
check('variasi kalimat tetap dapat jawaban', $match['fallback'] === false);

$match = get_match('zzzqqqwww', $knowledge, $config['matching']);
check('teks tidak dikenal menjadi fallback', $match['fallback'] === true);

$match = get_match('jam berapa sekarang', $knowledge, $config['matching']);
check('pertanyaan jam cocok', $match['matched'] === 'jam berapa sekarang');
check('placeholder {time} diganti', strpos($match['response'], '{time}') === false);

/* ------------------------------------------------------------------ */
/* Teach (tambah/ubah data)                                           */
/* ------------------------------------------------------------------ */

$data_file = tmp_file('data.json');
copy($config['data_file'], $data_file);

$result = teach_entry($data_file, 'apa itu unit test', array('Unit test adalah uji otomatis untuk kode.', 'Tes kecil untuk memastikan kode bekerja.'));
check('teach menambah entri', !empty($result['ok']) && empty($result['updated']));

$new_knowledge = load_data($data_file);
$match = get_match('apa itu unit test', $new_knowledge, $config['matching']);
check('entri hasil teach bisa dicari', $match['fallback'] === false && $match['matched'] === 'apa itu unit test');

$result = teach_entry($data_file, 'apa itu unit test', 'Jawaban tambahan.', array(), true);
check('teach merge memperbarui entri', !empty($result['ok']) && !empty($result['updated']));

$new_knowledge = load_data($data_file);
$match = get_match('apa itu unit test', $new_knowledge, $config['matching']);
check('jawaban hasil merge bertambah', strpos(implode(' ', $new_knowledge[count($new_knowledge) - 1]['response']), 'Jawaban tambahan.') !== false);

/* ------------------------------------------------------------------ */
/* Rate limit & statistik                                             */
/* ------------------------------------------------------------------ */

$rate_file = tmp_file('rate.json');
$id = 'tester';
$r1 = check_rate_limit($rate_file, $id, 2, 60);
$r2 = check_rate_limit($rate_file, $id, 2, 60);
$r3 = check_rate_limit($rate_file, $id, 2, 60);
check('rate limit mengizinkan request ke-1', $r1['allowed'] === true);
check('rate limit mengizinkan request ke-2', $r2['allowed'] === true);
check('rate limit memblokir request ke-3', $r3['allowed'] === false && $r3['retry_after'] > 0);

$stats_file = tmp_file('stats.json');
bump_stats($stats_file, 'chat', true, false);
bump_stats($stats_file, 'chat', false, false);
bump_stats($stats_file, 'teach', false, true);
$stats = read_json_file($stats_file, array());
check('statistik total request', isset($stats['total_requests']) && $stats['total_requests'] === 3, json_encode($stats));
check('statistik fallback', isset($stats['fallback_count']) && $stats['fallback_count'] === 1);
check('statistik teach', isset($stats['teach_count']) && $stats['teach_count'] === 1);
check('statistik per action', isset($stats['by_action']['chat']) && $stats['by_action']['chat'] === 2);

/* ------------------------------------------------------------------ */
/* Ringkasan                                                          */
/* ------------------------------------------------------------------ */

echo PHP_EOL;
echo "Hasil: " . $passed . " lulus, " . $failed . " gagal." . PHP_EOL;
exit($failed === 0 ? 0 : 1);
