# abot

Server chatbot sederhana untuk pembelajaran. Client mengirim pertanyaan lewat parameter GET `input` beserta API key pada parameter `key`, lalu server membalas dengan JSON berisi jawaban yang paling mirip dari basis pengetahuan `data.json`.

## Struktur file

| File | Peran |
|---|---|
| `index.php` | Endpoint HTTP (API server). Validasi method, parameter, API key, lalu kirim jawaban JSON |
| `funcs.php` | Logika inti: baca data, normalisasi teks, cari jawaban terdekat |
| `data.json` | Basis pengetahuan berupa daftar `input` → beberapa `response` |
| `test.php` | Klien uji berbasis terminal (CLI), bukan bagian dari server |

## Cara pakai

Endpoint: `GET index.php`

| Parameter | Wajib | Keterangan |
|---|---|---|
| `key` | Ya | API key. Saat ini: `qna-st407` |
| `input` | Ya | Pertanyaan dari user |

Contoh:

```
GET /index.php?key=qna-st407&input=halo
```

```json
{
  "timestamp": "2026-12-02 10:00:00",
  "message": "OK",
  "input": "halo",
  "response": "Hai!"
}
```

Dengan `curl`:

```bash
curl "http://localhost/abot/index.php?key=qna-st407&input=halo"
```

### Respons error

| Kondisi | HTTP | `message` |
|---|---|---|
| Method bukan GET | 405 | `Method not allowed. Use GET.` |
| `key` atau `input` tidak dikirim | 400 | `Missing required parameters: 'key' and 'input'.` |
| `key` salah | 401 | `API Key is not valid.` |
| `data.json` gagal dimuat | 500 | `Failed to load knowledge base.` |

## Alur request di `index.php`

1. **Header CORS** (`index.php:3-5`)
   Mengizinkan semua origin, method `GET`/`OPTIONS`, dan header `Content-Type`. Ini supaya bisa dipanggil dari app/browser lain.

2. **Preflight OPTIONS** (`index.php:7-10`)
   Kalau method `OPTIONS`, langsung balas `204` dan berhenti.

3. **Siapkan output default** (`index.php:14-21`)
   - API key server di-hardcode: `$_API_KEY = "qna-st407"`.
   - `$output` berisi `timestamp`, `message`, `input`, `response`.

4. **Validasi berlapis** (`index.php:23-47`)
   - Bukan `GET` → **405** `"Method not allowed. Use GET."`
   - `key` atau `input` tidak ada → **400** `"Missing required parameters: 'key' and 'input'."`
   - `key` salah → **401** `"API Key is not valid."`
   - `key` benar → muat `data.json`:
     - gagal/tidak valid → **500** `"Failed to load knowledge base."`
     - berhasil → `message = "OK"`, `input` dikembalikan, dan `response` diisi hasil `get_response()`.

5. **Kirim JSON** (`index.php:49-50`)
   `Content-Type: application/json` lalu `json_encode` (UTF-8, karakter unicode tidak di-escape).

## Alur di `funcs.php`

- **`load_data($file_name)`** (`funcs.php:3-11`)
  Cek file ada → baca isi → `json_decode(..., true)` jadi array asosiatif. Kalau file tidak ada → `false`; kalau JSON rusak → `null` (ditangani sebagai error di `index.php`).

- **`normalize($input)`** (`funcs.php:20-25`)
  `trim` → huruf kecil (`strtolower`) → hapus **semua spasi** (`\s+` → kosong) → buang `. , ? !`.
  Contoh: `" Halo, apa kabar? "` → `"haloapakabar"`.

- **`get_response($input, $qna)`** (`funcs.php:27-45`)
  1. Normalisasi input user.
  2. Loop semua entri di `data.json`, normalisasi juga tiap `input` pola.
  3. Hitung kemiripan dengan `similar_text()`; persentasenya ditampung di `$simscore`.
  4. Simpan indeks dengan skor tertinggi (`$idxmax`).
  5. Ambil `response` milik entri itu (berupa array), lalu pilih **satu secara acak** dengan `random_int()`.

- **`scoredump()`** (`funcs.php:13-18`)
  Helper debug: cetak skor kemiripan semua entri. **Tidak dipakai** oleh `index.php`.

## Format `data.json`

Array objek, tiap objek:

```json
{
  "input": "halo",
  "response": ["Halo! Ada yang bisa aku bantu?", "Hai!", "Halo, senang bertemu denganmu."]
}
```

Satu pertanyaan pola punya beberapa variasi jawaban agar bot tidak monoton.

## `test.php`

- Mengambil `data.json` dari URL remote (`https://svc.yipsip.my.id/abot/data.json`).
- Loop `readline("Me: ")`; input kosong dilewati; `/exit` keluar.
- Mencetak hasil `get_response()` — jadi ini hanya untuk mencoba logika tanpa lewat HTTP.

Jalankan dengan:

```bash
php test.php
```

## Catatan perilaku penting

- **Tidak ada ambang skor minimum.** Input apa pun tetap dijawab dengan entri paling mirip. Karena pencocokan berbasis karakter (`similar_text`), input acak tetap dapat jawaban dari entri pertama jika semua skor 0.
- **Skor dihitung per karakter, bukan per kata**, dan peka urutan. `"kabar halo"` bisa kalah mirip dibanding `"halo"`.
- **Huruf besar/kecil, spasi, dan tanda baca diabaikan** oleh `normalize`, tetapi huruf beraksen/simbol lain tidak dinormalisasi.
- **Kasus tepi yang belum dijaga**: jika `data.json` berisi array kosong atau `response` kosong, `get_response()` bisa memunculkan warning/error PHP (akses `$qna[0]` dan `random_int(0, -1)`).
- **API key dikirim via URL GET**, jadi mudah terlihat di log/history — wajar untuk pembelajaran, tapi tidak disarankan untuk produksi.
- `timestamp` memakai zona waktu default PHP server.
