# abot

Server chatbot sederhana untuk pembelajaran (PHP). Client mengirim pertanyaan lewat
parameter `input` beserta API key, lalu server membalas JSON berisi jawaban yang
paling mirip dari basis pengetahuan `data.json`.

Versi ini adalah pengembangan dari versi awal: tetap kompatibel dengan pemanggilan
lama (`GET index.php?key=...&input=...`), tetapi sekarang punya pencocokan yang lebih
baik, endpoint tambahan, keamanan dasar, dan UI chat.

## Fitur

| Fitur | Keterangan |
| --- | --- |
| Chat GET / POST | Bisa lewat query string atau body JSON |
| Pencocokan lebih pintar | Gabungan `similar_text`, kemiripan token (Jaccard), dan alias `keywords` |
| Fallback | Kalau tidak ada pola yang cukup mirip, bot menjawab dengan kalimat cadangan |
| Skor kemiripan | Respons menyertakan `score`, `matched`, dan `fallback` |
| Placeholder dinamis | Jawaban bisa memakai `{time}`, `{date}`, `{day}`, `{greeting}`, dll. |
| Multi API key | Key lewat `?key=`, header `X-API-Key`, atau `Authorization: Bearer` |
| `action=health` | Cek status server dan validitas basis pengetahuan |
| `action=stats` | Statistik pemakaian dan jumlah entri |
| `action=teach` | Tambah/ubah jawaban lewat API (butuh admin key) |
| Rate limit | Pembatas request per key + IP berbasis file |
| Logging | Semua request dicatat ke `logs/requests.log` |
| UI chat | Halaman `ui.html` siap pakai tanpa build tool |
| CLI client | `test.php` dengan mode interaktif, one-shot, dan JSON |

## Struktur file

| File | Peran |
| --- | --- |
| `index.php` | Endpoint HTTP (API server): routing action, validasi, auth, rate limit, log |
| `funcs.php` | Logika inti: baca data, normalisasi, pencocokan, statistik, rate limit, teach |
| `config.php` | Konfigurasi terpusat (API key, path file, rate limit, CORS) |
| `data.json` | Basis pengetahuan: daftar `input` → beberapa `response` (+ `keywords` opsional) |
| `test.php` | Klien uji CLI, bukan bagian dari server |
| `ui.html` | UI chat sederhana yang memanggil `index.php` |
| `tests/smoke.php` | Uji logika inti tanpa HTTP |
| `tests/http.sh` | Uji endpoint HTTP dengan `curl` + `jq` |

## Kebutuhan

- PHP 7.4 atau lebih baru (diuji di PHP 8.3)
- Ekstensi bawaan: `json`, `pcre`, `hash` (umumnya sudah aktif)
- Untuk `tests/http.sh`: `curl` dan `jq`

## Cara menjalankan

Dari folder proyek:

```bash
php -S localhost:8080
```

Buka:

- API: <http://localhost:8080/index.php?key=qna-st407&input=halo>
- UI chat: <http://localhost:8080/ui.html>

Atau taruh folder ini di document root Apache/Nginx dan akses `index.php` seperti biasa.

### Mengganti API key

Jangan pakai key default di produksi. Set environment variable sebelum server jalan:

```bash
ABOT_API_KEY=key-rahasia \
ABOT_ADMIN_KEY=admin-rahasia \
php -S localhost:8080
```

Kalau memakai Apache, set lewat `SetEnv`, atau ubah nilai default di `config.php`.

## Endpoint

### 1. Chat (default)

`GET` atau `POST` ke `index.php`, dengan `action` kosong atau `action=chat`.

Parameter:

| Parameter | Wajib | Keterangan |
| --- | --- | --- |
| `key` | Ya* | API key. Bisa juga lewat header `X-API-Key` atau Bearer token |
| `input` | Ya | Pertanyaan dari user (alias: `q`) |
| `session_id` | Tidak | Akan dikembalikan apa adanya di respons |

\* Tidak wajib kalau key dikirim lewat header.

Contoh GET:

```bash
curl "http://localhost:8080/index.php?key=qna-st407&input=halo"
```

Contoh POST JSON:

```bash
curl -X POST "http://localhost:8080/index.php" \
  -H "Content-Type: application/json" \
  -H "X-API-Key: qna-st407" \
  -d '{"input":"jam berapa sekarang"}'
```

Contoh respons sukses:

```json
{
  "timestamp": "2026-12-07 10:00:00",
  "status": "OK",
  "message": "OK",
  "input": "jam berapa sekarang",
  "response": "Sekarang jam 10:00.",
  "matched": "jam berapa sekarang",
  "score": 100,
  "fallback": false,
  "request_id": "04b0a74889fc9d40",
  "action": "chat",
  "latency_ms": 1.77
}
```

Kalau tidak ada pola yang cocok:

```json
{
  "status": "OK",
  "response": "Hmm, aku belum punya jawaban untuk itu...",
  "matched": null,
  "score": 13.75,
  "fallback": true
}
```

### 2. Health (publik)

```bash
curl "http://localhost:8080/index.php?action=health"
```

Mengembalikan versi PHP, status `data.json` (ada/tidak, valid/tidak, bisa ditulis/tidak),
jumlah entri, dan konfigurasi rate limit. Tidak butuh API key.

### 3. Stats

```bash
curl "http://localhost:8080/index.php?action=stats&key=qna-st407"
```

Berisi total request, jumlah per action, jumlah fallback, jumlah teach, dan waktu request
terakhir.

### 4. Teach (tambah/ubah pengetahuan)

`POST` + admin key. Key admin bisa lewat `admin_key`, header `X-Admin-Key`, atau body JSON.

```bash
curl -X POST "http://localhost:8080/index.php?action=teach" \
  -H "Content-Type: application/json" \
  -H "X-Admin-Key: qna-st407-admin" \
  -d '{
    "input": "apa itu Docker",
    "response": [
      "Docker adalah platform untuk menjalankan aplikasi dalam container.",
      "Container membungkus aplikasi beserta dependensinya."
    ],
    "keywords": ["docker", "container"]
  }'
```

Field:

| Field | Wajib | Keterangan |
| --- | --- | --- |
| `input` | Ya | Pola pertanyaan |
| `response` | Ya | String atau array string jawaban |
| `keywords` | Tidak | Array alias, atau string dipisah koma |
| `merge` | Tidak | `true` untuk menambah variasi jawaban pada entri yang sudah ada |

Kalau `input` sudah ada (setelah normalisasi), entri akan diperbarui. Secara default
daftar `response` diganti; pakai `"merge": true` kalau ingin menambahkan variasi.

### Ringkasan error

| Kondisi | HTTP | `message` |
| --- | --- | --- |
| Method bukan GET/POST | 405 | `Method not allowed. Use GET or POST.` |
| `key`/`input` tidak dikirim | 400 | `Missing required parameters: 'key' and 'input'.` |
| Body JSON rusak | 400 | `Invalid JSON body.` |
| `input` kosong | 400 | `Parameter 'input' must not be empty.` |
| API key salah | 401 | `API Key is not valid.` |
| Admin key salah / teach tanpa admin key | 401 | `Admin Key is not valid.` |
| Action tidak dikenal | 404 | `Unknown action: ...` |
| Input terlalu panjang | 422 | `Input is too long.` |
| Payload teach tidak valid | 422 | `Invalid payload...` |
| Rate limit terlampaui | 429 | `Too many requests. Please slow down.` |
| `data.json` gagal dimuat | 500 | `Failed to load knowledge base.` |

## Konfigurasi

Semua ada di `config.php` dan bisa dioverride lewat environment variable:

| Env | Default | Keterangan |
| --- | --- | --- |
| `ABOT_API_KEY` | `qna-st407` | Key client |
| `ABOT_ADMIN_KEY` | `qna-st407-admin` | Key untuk `action=teach` |
| `ABOT_DATA_FILE` | `./data.json` | Path basis pengetahuan |
| `ABOT_STORAGE_DIR` | `./logs` | Folder log, statistik, dan rate limit |
| `ABOT_MAX_INPUT` | `1000` | Panjang maksimum `input` (byte) |
| `ABOT_MIN_SCORE` | `45` | Skor minimum agar dianggap cocok (0–100) |
| `ABOT_RATE_LIMIT` | `true` | Aktif/nonaktifkan rate limit |
| `ABOT_RATE_MAX` | `60` | Maksimum request per window |
| `ABOT_RATE_WINDOW` | `60` | Panjang window (detik) |
| `ABOT_LOG` | `true` | Aktif/nonaktifkan logging |
| `ABOT_CORS_ORIGIN` | `*` | Origin yang diizinkan |

## Cara kerja pencocokan

`get_match()` menilai setiap entri di `data.json` lalu mengambil skor tertinggi:

1. **Normalisasi** — trim, huruf kecil, tanda baca jadi spasi.
2. **Kemiripan karakter** — `similar_text()` pada teks tanpa spasi.
3. **Kemiripan kata** — Jaccard similarity antar token.
4. **Bonus containment** — kalau salah satu teks memuat teks lainnya.
5. **Alias `keywords`** — skor terbaik dari pola utama atau keyword.
6. **Threshold** — kalau skor < `min_score`, pakai jawaban fallback.
7. **Placeholder** — jawaban terpilih di-render (`{time}`, `{date}`, dst.).

Skor akhir = `0.55 × skorKarakter + 0.45 × skorToken`, lalu diambil nilai terbaik
dengan bonus containment/alias.

### Placeholder yang tersedia

| Placeholder | Contoh hasil |
| --- | --- |
| `{time}` | `14:05` |
| `{date}` | `7 Desember 2026` |
| `{day}` | `Senin` |
| `{month}` | `Desember` |
| `{year}` | `2026` |
| `{datetime}` | `2026-12-07 14:05:00` |
| `{greeting}` | `Selamat siang` |

## Format `data.json`

Array objek. `keywords` opsional:

```json
{
  "input": "halo",
  "keywords": ["hai", "hey", "hello"],
  "response": [
    "Halo! Ada yang bisa aku bantu?",
    "Hai!",
    "Halo, senang bertemu denganmu."
  ]
}
```

Satu pola punya beberapa variasi jawaban agar bot tidak monoton; satu dipilih acak
dengan `random_int()`.

## UI chat

Buka `ui.html` di browser (lewat server yang sama). Fitur:

- Input API key (disimpan di `localStorage`)
- Indikator status server (memanggil `action=health`)
- Bubble chat, badge skor/pola/fallback/latency
- Tombol saran pertanyaan dan tombol bersihkan

`ui.html` memanggil `index.php` lewat `fetch` dengan POST JSON.

## CLI client

```bash
php test.php
```

Mode sekali jalan:

```bash
php test.php "halo"
php test.php --json "apa kabar"
php test.php --dump "jam berapa"
```

Perintah interaktif:

| Perintah | Fungsi |
| --- | --- |
| `/help` | Bantuan |
| `/stats` | Jumlah entri & skor minimum |
| `/dump <teks>` | Lihat 10 skor kemiripan teratas |
| `/teach <t> => <j>` | Tambah/ubah jawaban, variasi dipisah `\|` |
| `/reload` | Muat ulang `data.json` |
| `/exit` | Keluar |

## Testing

Uji logika tanpa HTTP:

```bash
php tests/smoke.php
```

Uji HTTP (server harus jalan):

```bash
# disarankan pakai salinan data agar data asli tidak berubah
cp data.json /tmp/abot-data.json
ABOT_DATA_FILE=/tmp/abot-data.json ABOT_STORAGE_DIR=/tmp/abot-logs \
  php -S localhost:8080

./tests/http.sh http://localhost:8080
```

## Catatan keamanan

- Ganti `ABOT_API_KEY` dan terutama `ABOT_ADMIN_KEY` sebelum dipakai di publik.
- `action=teach` bisa mengubah `data.json`; jangan bagikan admin key.
- Log menyimpan `input` user. Kalau ada data sensitif, matikan dengan `ABOT_LOG=false`
  atau bersihkan `logs/` secara berkala.
- Rate limit berbasis file cocok untuk skala kecil/pembelajaran, bukan pengganti
  proteksi produksi (WAF, reverse proxy, dsb.).
- CORS default `*` agar mudah diuji. Batasi `ABOT_CORS_ORIGIN` di produksi.

## Kompatibilitas dengan versi lama

- `GET index.php?key=...&input=...` tetap bekerja.
- Field `timestamp`, `message`, `input`, dan `response` tetap ada.
- `load_data()`, `normalize()`, dan `get_response()` tetap tersedia.
- Perubahan perilaku: `normalize()` sekarang mempertahankan spasi tunggal (dulu semua
  spasi dihapus). Untuk perilaku lama, pakai `compact_text()`.
- Jawaban yang selalu dikembalikan sekarang punya fallback jika skor terlalu rendah.
