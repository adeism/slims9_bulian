# Saran perbaikan — Chatbot LLM (commit `e381e01`)

Tanggal: 2026-12-01 · Branch: `arena/b6a71128-slims9-bulian` · Basis: `e381e019`

> **Status: seluruh temuan di bawah sudah diperbaiki di branch ini**
> (lihat [Catatan penerapan](#catatan-penerapan) di bagian akhir).
> Suite naik dari 206 menjadi **232 asersi**, semuanya lulus.

Review atas fitur "model sebagai fallback" yang baru masuk: `Support/Llm.php`,
`Support/LlmBreaker.php`, `pages/llm.php`, `Commands/ChatbotLlm.php`, dan
integrasinya di `Engine::modelAnswer()`, ditambah dokumen
`docs/plans/chatbot-llm-plan.md` dan `docs/slims-documentation/.../04_llm.md`.

## Ringkasan

Fondasinya sudah bagus dan sesuai janji di commit message: mati secara bawaan,
tidak pernah menyentuh jalur deterministik, guard tetap menyaring, kegagalan
tidak pernah memutus jawaban. Suite 206 asersi juga lulus penuh.

Tapi ada **tiga bug yang membuat fitur ini tidak bisa dipakai atau berbahaya
saat dinyalakan**, dan semuanya lolos dari suite karena tidak ada satu asersi
pun yang menyentuh halaman staf, gerbang di `Engine`, atau jalur webhook.
Selain itu ada beberapa cacat kecil (deprecation PHP 8.5, hitungan asersi yang
salah di dokumen, dua tempat yang tidak konsisten).

Hasil verifikasi yang saya jalankan (PHP 8.5.13 via php-wasm):

```
plugins/chatbot/tests/run.php .......... 206 passed, 0 failed
php -l semua file plugins/chatbot, plugins/Commands, config ....... bersih
```

---

## Bug yang harus diperbaiki (blocker)

### 1. Halaman **System → Chatbot LLM** selalu menampilkan "Unauthorized."

`pages/llm.php` memanggil penjaga:

```php
if (!Admin::can($chatbotActor, $chatbotConfig, 'admin_llm')) { ... return; }
```

Tetapi `Support/Admin.php` tidak mengenal flag itu:

```php
const FLAGS = ['admin_history', 'admin_overlay', 'admin_rules'];
```

`Admin::can()` mengembalikan `false` untuk flag di luar `FLAGS`, jadi halaman
LLM **tidak pernah** bisa dibuka — bahkan oleh staf yang sudah login — padahal
menu-nya tetap didaftarkan (`chatbot.plugin.php` mengecek `admin_llm` sendiri,
bukan lewat `Admin::can`).

Terbukti:

```
admin_history    staff=yes  guest=NO
admin_overlay    staff=yes  guest=NO
admin_rules      staff=yes  guest=NO
admin_llm        staff=NO   guest=NO      <-- selalu NO
```

Akibatnya seluruh alur yang didokumentasikan (simpan koneksi, uji koneksi,
panel breaker, "tanya model langsung") tidak bisa dipakai dari UI. Praktis
satu-satunya cara mengaktifkan model adalah mengedit `config/chatbot.php`.

**Perbaikan:**

```php
const FLAGS = ['admin_history', 'admin_overlay', 'admin_rules', 'admin_llm'];
```

lalu tambahkan asersi di `SelfTest` untuk keempat flag (termasuk `admin_llm`
dan penolakan flag karangan), supaya kesalahan sejenis tidak bisa lolos lagi.
Pelajaran umumnya: `pages/llm.php` adalah satu-satunya halaman staf yang tidak
punya padanan asersi sama sekali.

### 2. `Engine::modelAnswer()` membaca `enabled` dari config, bukan dari file yang ditulis halaman

Gerbang di engine:

```php
$settings = $this->config['llm'];
$enabled = !empty($settings['enabled']) && ...;
...
$llm = new Llm($this->config);      // <- baru di sini file files/chatbot/llm.php digabung
if (!$llm->configured() || !$llm->reachable()) { return null; }
```

`Llm::__construct()` menggabungkan `config/chatbot.php` dengan
`files/chatbot/llm.php`, jadi `$llm->enabled()` sudah benar. Tapi engine
memutuskan lebih dulu dari `$this->config['llm']` mentah, yang **tidak**
memuat file itu.

Artinya: administrator menyalakan model lewat halaman (atau mengedit
`files/chatbot/llm.php`), `chatbot:llm` melaporkan `enabled=yes`, tetapi chat
tetap diam karena engine melihat `enabled=false` dari config. Ini juga membuat
tombol di halaman LLM secara logis tidak konsisten dengan perilaku chat.

Terbukti (file `llm.php` berisi `enabled=true`, blok config `enabled=false`):

```
Llm->configured(): true          # klien siap
engine gate sees enabled: false  # engine tetap tidak memanggil
requests made: 0                 # tidak ada satu pun panggilan
```

**Perbaikan:** hapus gerbang ganda; biarkan `Llm` yang menjadi satu-satunya
sumber kebenaran.

```php
$llm = new Llm($this->config);

if (!$llm->enabled() || empty($llm->settings()['use_for_answers'])) {
    return null;
}

if (!$llm->configured() || !$llm->reachable()) {
    return null;
}
```

Asersi baru: pasang `files/chatbot/llm.php` berisi `enabled=true` dengan config
`enabled=false`, lalu pastikan model **dipanggil** (dan sebaliknya).

### 3. Jalur webhook (WhatsApp/Telegram) bisa memanggil model tanpa breaker dan tanpa batas per menit

`Channel::handle()` membuat `new Engine($actor, $config, $service, true)` dengan
`stateless = true`, lalu memanggil `$engine->handle(...)`. Untuk pesan yang
tidak dikenali, engine masuk ke `modelAnswer()`. Di sana:

- `RateLimit::hit(RateLimit::LLM, ...)` memakai `$_SESSION`, yang **tidak ada**
  di request webhook (tanpa cookie). `RateLimit::store()` lalu membuat
  `$_SESSION` sementara di memori request itu saja, sehingga `max_calls_per_minute`
  tidak pernah membatasi apa pun lintas request.
- `LlmBreaker` menulis ke `log.dir` — path yang sama — jadi breaker *memang*
  bekerja di sini, tetapi hanya setelah tiga kegagalan; sebelum itu setiap
  pesan tak dikenal dari WhatsApp akan menunggu sampai `timeout` (bawaan 15
  detik).
- Tidak ada kuota **global** sama sekali: 100 sesi browser (atau 100 pengirim
  WhatsApp) masing-masing mendapat jatah 6 panggilan/menit. Biaya API hosted
  jadi tidak terkendali sesuai judul risiko di `README` ("max_calls_per_minute
  ... caps the cost").

**Saran perbaikan:**

1. Untuk permukaan `stateless`, pakai `ChannelStore::allow()` (sudah ada
   bucket per-pengirim) sebagai pembatas panggilan model, bukan `$_SESSION`.
2. Tambahkan batas **global** (mis. `llm.max_calls_per_hour`, file counter
   kecil di `files/chatbot/`, dengan flock) di samping batas per sesi, supaya
   cuaca "satu pengunjung iseng" tidak menaikkan tagihan tanpa plafon.
3. Sertakan `max_calls_per_minute` (dan `enabled`) di ringkasan halaman LLM,
   karena saat ini keduanya tidak tampil padahal berpengaruh.

Asersi baru: panggil `Channel::handle()` dua kali dengan `max_calls_per_minute
= 1` dan pastikan panggilan kedua tidak menyentuh transport.

---

## Masalah penting (sebaiknya sebelum rilis)

### 4. Pemeriksaan host SSRF bergantung pada bentuk URL, bukan alamat hasil resolusi

`Llm::hostAllowed()` membandingkan string host, bukan alamat IP hasil
resolusi. Hasil probe:

```
[::ffff:169.254.169.254]   local-only=BLOCK allow_remote=ALLOW   <-- metadata cloud lolos
[::ffff:10.0.0.1]          local-only=BLOCK allow_remote=ALLOW
metadata.google.internal.  local-only=BLOCK allow_remote=ALLOW   <-- titik di akhir
169.254.169.254            local-only=BLOCK allow_remote=block
```

Skema `[::ffff:169.254.169.254]` adalah IPv4-mapped IPv6 yang sama persis
dengan endpoint metadata AWS/GCP; dengan `allow_remote = true` ia **diizinkan**.
Hal yang sama berlaku untuk bentuk IPv6 lain dari alamat privat, trailing dot
pada nama host, dan — yang lebih umum — hostname yang *resolve* ke alamat
privat (tidak ada pemeriksaan DNS sama sekali; `curl` mengikuti resolusi
sendiri setelah validasi lolos).

Jadi klaim di dokumen ("Alamat metadata cloud (`169.254.169.254`) selalu
ditolak") hanya benar untuk penulisan literal.

**Perbaikan:**

- Normalisasi IPv6 lebih dulu: `inet_pton()` → bila prefix `::ffff:` ubah ke
  bentuk IPv4 lalu evaluasi ulang; buang trailing dot; tolak `::` dan
  `0.0.0.0` setelah normalisasi.
- Resolusi DNS sendiri (`dns_get_record`/`gethostbynamel`) dan tolak bila
  **salah satu** alamat hasilnya privat/link-local/metadata, atau bila
  resolusi gagal (fail-closed). Batasi juga redirect (sudah dimatikan — bagus).
- Untuk server model lokal yang dipakai lewat nama (mis.
  `host.docker.internal`), sediakan daftar putih host eksplisit, jangan
  mengandalkan aturan "tanpa titik = lokal".

Asersi baru: `[::ffff:169.254.169.254]`, `169.254.169.254.` dan
`metadata.google.internal.` harus `false` bahkan dengan `allow_remote = true`.

### 5. Deprecation PHP 8.5 (relevan karena syarat minimum repo PHP ≥ 8.1)

Suite di PHP 8.5 memunculkan pesan yang tidak terlihat di PHP 8.1–8.4:

| Lokasi | Pesan | Dampak |
|---|---|---|
| `Support/Llm.php:798` | `$http_response_header` deprecated | setiap uji koneksi yang jatuh ke stream wrapper |
| `Support/History.php:123,131` | `fputcsv()` tanpa `$escape` | export CSV halaman history |
| `Support/SelfTest.php:583` | `ReflectionMethod::setAccessible()` deprecated | noise di output `chatbot:selftest` |
| `Support/SelfTest.php` (sekitar 654 → `$method->invoke`) | invoke tanpa `setAccessible` di PHP < 8.1? tidak relevan; tapi `setAccessible` bisa dihapus | — |

Perbaikan kecil, tapi murah dan menghilangkan noise di log produksi
(`display_errors` di server sekolah biasanya menyala).

- `http_response_header` → `http_get_last_response_headers()` bila ada,
  fallback ke variabel lama.
- `fputcsv($h, $row, ',', '"', '')` (parameter kelima eksplisit).
- hapus `setAccessible()`, panggil `invoke()` langsung (valid di PHP ≥ 8.1).

### 6. `chatbot:llm` bisa fatal karena `Lang` tidak diimpor

`plugins/Commands/ChatbotLlm.php` baris 50 memakai `Lang::locale($config)`
tetapi blok `use` hanya memuat `Chatbot\Config`, `Chatbot\Llm`, dan
`Commands\Support\CliAnythingCommand`. Karena file ini berada di namespace
`Commands`, `Lang` diselesaikan sebagai `Commands\Lang` — kelas yang tidak ada
→ **fatal error** saat `chatbot:llm --ask="..."` dijalankan. Perintah yang
paling mungkin dipakai untuk mendiagnosis koneksi justru yang pertama jatuh.

Perbaikan: tambahkan `use Chatbot\Lang;` (atau pakai
`\Chatbot\Lang::locale`). Perhatikan juga `ChatbotEval.php` sudah mengimpor
`Chatbot\Lang` dengan benar — jadi ini murni kelalaian lokal. Akan sangat
membantu bila ada pemeriksaan statis sederhana ("setiap `Foo::` yang tidak
di-`use` dan tidak ada di namespace ini = gagal") di CI; script kecil PHP
cukup, tidak perlu PHPStan.

### 7. `use_for_answers`, `circuit_failures`, `circuit_cooldown` tidak bisa diatur dari UI

`pages/llm.php` menangani `enabled`, `provider`, `base_url`, `model`,
`api_key`, `timeout`, `max_tokens`, `temperature`, `max_calls_per_minute`,
`verify_tls`, `allow_remote` — tetapi tidak tiga kunci di atas. Padahal
`README` dan `docs/…/04_llm.md` menjanjikannya sebagai bagian dari konfigurasi
halaman.

Lebih halus lagi: `Llm::save()` mengekspor daftar kunci tetap dan **tidak**
menyertakan ketiganya. Jadi begitu administrator menekan Simpan sekali,
`files/chatbot/llm.php` dibuat tanpa `use_for_answers`/`circuit_*`, dan nilai
dari `config/chatbot.php` tetap menang saat merge — sementara pengguna halaman
tidak tahu apa yang terjadi.

Perbaikan: (a) tambahkan tiga input (checkbox + dua number) dan (b) sertakan
ketiganya di `$export` supaya file overlay lengkap dan bisa menjadi satu
sumber kebenaran. Asersi: simpan nilai non-default lalu `new Llm(...)`
mengembalikannya.

### 8. Isolasi direktori `files/chatbot/` tidak konsisten

`ChannelStore::ensureDir()` menulis `.htaccess` (deny-all) dan `index.html`,
tetapi `LogStore::append()`, `Overlay`, `Guard`, `Llm::save()`, dan
`LlmBreaker::write()` hanya `mkdir(0700)`. Jadi bergantung pada urutan siapa
yang menulis lebih dulu: instalasi yang belum pernah memakai webhook tidak
punya `files/chatbot/.htaccess` sama sekali. Nama berkasnya memang `*.php`
dengan guard `<?php exit; ?>` sehingga isi tidak bocor, tetapi
- di server dengan `mod_php` dimatikan (`files/.htaccess` memang mematikan
  `php_flag engine off` untuk DSO), file `.php` bisa **diunduh mentah** —
  termasuk `llm.php` yang memuat `api_key`! Ini risiko serius pada shared
  hosting cPanel.
- `files/.htaccess` hanya mematikan engine untuk `<IfModule mod_php.c>`;
  untuk PHP-FPM handler `php_flag` tidak berlaku.

Perbaikan: satu helper `LogStore::ensureDir()` (atau `Files::guard()`) yang
dipanggil kelima kelas tersebut, menulis `.htaccess` deny-all + `index.html`
+ memastikan permission 0700. Tambahan aman: enkripsi/obfuscate kunci di
`llm.php` tidak wajib, tetapi dokumentasikan bahwa `files/` **wajib** berada di
luar webroot atau handler PHP harus aktif.

### 9. Riwayat tidak bisa membedakan jawaban model dari kegagalan model

`LogStore` menyimpan `stage` (`llm`, `llm-error`, `llm-circuit`,
`llm-throttled`), tetapi:
- `History::table()`/halaman detail tidak menampilkan `stage` sama sekali;
- `LogStore::summary()` tidak menghitung panggilan model maupun kegagalannya;
- filter history tidak punya `stage`.

Akibatnya pertanyaan "berapa persen jawaban bulan ini datang dari model?" atau
"apakah breaker sering terbuka?" tidak bisa dijawab dari UI — padahal seluruh
nilai fase 3 di rencana adalah *angka, bukan klaim*. Halaman LLM hanya
menampilkan breaker saat ini.

Perbaikan: tambahkan kolom/baris `stage` di detail, filter `stage` (dropdown
kecil: semua / llm / llm-error), dan dua angka di ringkasan (`llm`, `llm_error`).

---

## Kualitas & konsistensi (kecil tapi menyesatkan)

10. **Hitungan asersi di dokumentasi tidak sinkron.** `plugins/chatbot/README.md:787`
    masih menulis "180 offline checks" (sekarang 206), sementara baris 897
    menulis 206. `docs/plans/chatbot-quality-plan.md` menyebut "185 asersi" dan
    PR #1 sementara status kode sudah 206. Dokumen rencana yang menyebut angka
    harus diperbarui saat suite naik, atau lebih baik menyebut rujukan
    ("lihat `chatbot:selftest`") alih-alih angka yang cepat basi.

11. **Dokumen rencana bilang `llm.php` "diawali `<?php exit; ?>`".** Tidak
    benar: `Llm::save()` menulis `<?php` + komentar + `return [...]`. Aman dari
    HTTP biasa, tapi bertentangan dengan `LogStore::GUARD`. Konsisten saja:
    tetap `return` (karena perlu di-`include`), hapus klaim "diawali exit" dari
    `docs/plans/chatbot-llm-plan.md` §4.

12. **Prompt memotong pertanyaan di 500 karakter** (`Llm::prompt`) sementara
    `max_message_length` bawaan juga 500 dan pesan webhook tidak dibatasi
    `Engine` pada 500 (webhook menerima teks apa pun). Untuk pesan 2.000
    karakter, 1.500 karakter pertama hilang tanpa peringatan di log. Minimal
    catat `truncated=true` di meta saat `Str::length($question) > 500`.

13. **Balasan model tidak dikirim dengan penanda.** Saat model menjawab,
    pengunjung tidak tahu itu bukan penilaian pustakawan — padahal untuk
    pertanyaan kebijakan (denda, jam buka) hal ini bisa menyesatkan. Guard
    hanya menyaring kata terlarang. Saran: tambahkan satu baris kecil di
    `meta`/`blocks` (mis. "jawaban otomatis, periksa ke meja layanan") khusus
    saat `stage = llm`, bisa dimatikan lewat config. Ini menghormati prinsip
    "jujur" di `chatbot-quality-plan.md` §2.

14. **Tidak ada smoke test untuk halaman staf.** Bug #1 dan #6 sama-sama lolos
    karena tidak ada asersi yang menyentuh `pages/llm.php` atau
    `Commands/ChatbotLlm.php`. Tes murah: sertakan halaman dalam `php -l` CI
    (sudah bersih) **dan** satu unit test yang hanya memanggil
    `Admin::can($staff, ..., 'admin_llm')` serta merefleksikan signature
    `ChatbotLlm::handle` tanpa menjalankan SLiMS.

---

## Urutan pengerjaan yang saya sarankan

| # | Pekerjaan | Estimasi | Kenapa lebih dulu |
|---|---|---|---|
| 1 | `Admin::FLAGS` + asersi `admin_llm` | 5 menit | tanpa ini fitur tidak bisa dinyalakan dari UI |
| 2 | Gerbang `Engine::modelAnswer` pakai `Llm` | 15 menit + 2 asersi | menyatukan sumber kebenaran, menghilangkan bug "aktif tapi diam" |
| 3 | `use Chatbot\Lang;` di `ChatbotLlm` | 1 menit | perintah diagnostik tidak boleh fatal |
| 4 | Deprecation 8.5 (3 tempat) | 10 menit | murah, menghilangkan noise produksi |
| 5 | `Llm::save()` menyertakan 3 kunci + UI | 30 menit | overlay jadi sumber kebenaran yang utuh |
| 6 | Batas model global + webhook memakai `ChannelStore` | 1–2 jam | biaya & latensi webhook |
| 7 | Normalisasi IPv6/trailing dot + resolusi DNS di `hostAllowed` | 1–2 jam | SSRF ke metadata cloud |
| 8 | Helper direktori bersama (`.htaccess` + 0700) | 30 menit | kunci API di shared hosting |
| 9 | `stage` di history/summary | 1 jam | fase 3 baru bisa diukur |
| 10 | Sinkronisasi dokumen (angka, guard, penanda jawaban model) | 30 menit | kepercayaan operator |

Suite akan naik dari 206 ke ~215 asersi. Semuanya offline; tidak ada yang
memerlukan database.

---

## Yang sudah bagus (jangan diubah)

- **Mati secara bawaan dan benar-benar inert** — terbukti: dengan
  `llm.enabled=false` nol request keluar, dan `chatbot:llm` keluar kode 2.
- **Pemisahan peran klien vs kebijakan** — `Llm` hanya bicara HTTP, keputusan
  *kapan* dipakai ada di `Engine`. Ini yang membuat #2 mudah diperbaiki.
- **`LlmBreaker`** — terbukti membuka setelah 3 kegagalan
  (`UNAUTHORISED`) dan menahan panggilan berikutnya; state-nya file kecil yang
  aman dihapus.
- **Sanitisasi angka/URL** — `sanitise()` memperbaiki `timeout=0`,
  `temperature=5`, `base_url=file:///etc/passwd` dan mencatatnya di
  `problems()`.
- **Penyamaran kunci** — `sk-…abcd` di status, `scrub()` pada body error
  penyedia, kunci kosong = pertahankan kunci lama, audit tanpa kunci.
- **Prompt dua pesan** — hanya instruksi + pertanyaan; tidak ada id anggota,
  judul katalog, atau barcode. Sudah diuji.
- **`stateless` untuk kanal** tanpa mengubah jalur browser.


---

## Catatan penerapan

Dikerjakan 2026-12-01 di branch yang sama. Ringkasan per temuan:

| # | Temuan | Perbaikan | Asersi baru |
|---|---|---|---|
| 1 | `Admin::FLAGS` tanpa `admin_llm` | flag didaftarkan; halaman LLM terbuka untuk staf | `admin: every staff surface opens for staff and closes for a guest` |
| 2 | `Engine` membaca `enabled` dari config mentah | `modelAnswer()` memakai `Llm` (config + `files/chatbot/llm.php`) | dua asersi: file yang menyalakan dan file yang mematikan |
| 3 | Webhook tanpa batas per menit/global | `Engine` menerima `ChannelStore`; kanal memakai bucket pengirim; `max_calls_per_hour` disimpan sebagai satu file di `files/chatbot/` | `channel: the model is called once per sender, even with no session`, `channel: the hourly budget covers every sender, not one`, `llm answer: the hourly budget is shared by every session` |
| 4 | SSRF lewat bentuk IPv6 / trailing dot / DNS | `hostAllowed()` menormalkan `::ffff:` dan trailing dot, menolak link-local; `addressesAllowed()` memeriksa hasil resolusi (gagal = tolak); `allow_hosts` sebagai pengecualian resmi | `llm: metadata addresses cannot be smuggled in as IPv6, dotted names or ports`, `llm: a name is allowed only when every resolved address is`, `llm: the allow-list trusts a private name and nothing else` |
| 5 | Deprecation PHP 8.5 | `http_get_last_response_headers()`, `fputcsv(..., ',', '"', '')`, `setAccessible()` dihapus | output suite bersih tanpa notice |
| 6 | `ChatbotLlm` tanpa `use Chatbot\Lang` | impor ditambahkan; tabel perintah menampilkan kunci baru | `stock: chatbot:llm imports the Lang class it calls` |
| 7 | Tiga kunci LLM tidak bisa diatur | input `use_for_answers`, `circuit_failures`, `circuit_cooldown`, plus `max_calls_per_hour`, `allow_hosts`, `label_replies`; `save()` menulis semuanya | `llm: saving keeps the keys the form does not post` |
| 8 | Direktori data tidak seragam | `LogStore::ensureDir()` dipakai log, overlay, guard, breaker, `Llm`, `ChannelStore`; `.htaccess` tidak pernah ditimpa | `storage: the first write creates a deny-all .htaccess and index.html`, `storage: an existing .htaccess is never overwritten` |
| 9 | `stage` tidak terlihat di riwayat | filter tahap, kolom CSV, detail, dan angka `N dari model, M dicoba` | `history: the stage filter groups model answers and model failures`, `history: the stage select offers the filters the log actually writes` |
| 10 | Angka asersi di dokumen | 206 → 232 di README, README plugin, rencana | — |
| 11 | Klaim "diawali `<?php exit; ?>`" | dokumen rencana dikoreksi; `llm.php` tetap `return [...]` karena di-`include` | — |
| 12 | Pertanyaan dipotong tanpa jejak | `Engine::PROMPT_MESSAGE_LIMIT` dipakai `Llm::prompt()`; `meta.llm.truncated` dicatat | `llm answer: a question cut for the prompt is flagged in the log` |
| 13 | Jawaban model tidak ditandai | `llm.label_replies` (bawaan nyala) menambah satu notice `llm_reply_notice` | `llm answer: a model reply can be marked as automatic, and only then` |
| 14 | Tidak ada uji untuk halaman staf | pemeriksaan sumber halaman: setiap halaman staf wajib memulai sesi; halaman benar-benar dirender dengan sesi staf | `stock: every staff page starts the session it checks` |

### Temuan yang muncul saat memperbaiki

Empat hal ini tidak terlihat dari membaca kode, tetapi muncul ketika perbaikan
di atas diuji (dan masing-masing sekarang punya asersi). Suite bertambah dari
206 menjadi 232 asersi, bukan 206 + 14, justru karena keempatnya:

| Temuan | Dampak | Perbaikan |
|---|---|---|
| `Llm::listed()` hanya membaca `allow_hosts` dari config, bukan `files/chatbot/llm.php` | daftar yang diisi staf di halaman tidak pernah berlaku | `reachable()` menurunkan daftar dari `settings()` yang sedang dipakai; `listed()` membaca file |
| `LogStore::record()` tidak memanggil `ensureDir()`; hanya `ChannelStore` yang menulis `.htaccess` | di instalasi tanpa webhook, `llm.php` berisi kunci API tidak terlindungi | `record()` memastikan direktori sebelum byte pertama; satu helper untuk semua penulis |
| Bucket `ChannelStore` tidak pernah dipangkas | berkas penyimpanan tiap pengirim tumbuh untuk selamanya | `prune()` membuang bucket yang jendelanya sudah lewat 2 jam |
| Label filter riwayat memakai kalimat dengan placeholder (`:up helpful`) dan `ui_empty_message` tidak ada di kamus | teks template tercetak mentah di layar | kunci label tersendiri; pemindaian kunci untuk semua halaman dan perintah |

Keputusan yang menyertainya:

* **Dua batas, bukan satu.** `max_calls_per_minute` tetap per sesi/pengirim
  (adil untuk satu pengunjung), `max_calls_per_hour` baru dan berlaku untuk
  seluruh pemasangan (adil untuk tagihan). Keduanya tampil di halaman.
* **`label_replies` bawaan nyala.** Mematikannya adalah pilihan sadar, bukan
  keadaan awal; jawaban otomatis tentang denda/jam buka berisiko disalahartikan.
* **`allow_hosts` tidak bisa membuka metadata.** `metadataName()` memeriksa nama
  metadata sebelum daftar mana pun dilihat, `allowList()` membuang entri
  metadata dan entri berbentuk URL, dan `hostAllowed()` tetap menolak literal
  `169.254.169.254` walau tercantum di daftar.
* **Resolusi DNS gagal = tolak** (fail closed). Konsekuensinya server model
  yang hanya bisa dijangkau lewat `/etc/hosts` harus dicantumkan di
  `allow_hosts`; ini dicatat di README dan panduan.
* **Batas per jam tetap jalan tanpa kanal webhook.** Bila blok `channel` mati,
  hitungan disimpan di `files/chatbot/llm-budget.json` dengan `flock`.
