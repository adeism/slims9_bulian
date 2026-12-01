# Kelengkapan CLI-Anything + Chatbot — saran berikutnya

Tanggal: 2026-12-01 · Branch: `arena/b6a71128-slims9-bulian` · Basis: `e381e019`
Status: **dikerjakan** (2026-12-01). Semua 16 butir ditutup dengan keputusan
konservatif saat pemilik repo tidak menjawab pertanyaan terbuka: reservasi
**baca saja**, token bridge tetap satu, relay Meta/Telegram **didokumentasikan**
bukan dibangun, dan `loan_history` dipakai sebagai sumber riwayat baca-saja.
Ringkasan bukti per butir ada di bagian [Status pengerjaan](#status-pengerjaan)
di bawah.

---

## Ringkasan

Fondasinya sudah kuat: 232 asersi offline, gerbang tulis berlapis, riwayat yang bisa
ditinjau, dan model yang mati secara bawaan. Yang belum lengkap bukan "kurang fitur
besar", melainkan **tiga jenis celah**:

1. **Permukaan baca lebih sempit daripada data yang tersedia.** Service sudah punya
   parameter yang tidak pernah diteruskan CLI/bridge (`offset` untuk pinjaman,
   `includeHidden` untuk katalog), dan beberapa tabel inti tidak punya pembaca sama
   sekali (`reserve`, `fines` per baris, `loan_history`).
2. **Transport belum setara dengan permukaan chat.** Bridge HTTP tidak punya batas
   ukuran badan, batas laju, maupun penyaring pesan galat; webhook kanal tidak
   idempoten dan tidak memverifikasi tanda tangan Meta.
3. **Tidak ada jaring pengaman otomatis.** Tidak ada CI, tidak ada uji live-DB yang
   berarti, dan klaim "PHP 7.4+" tidak pernah dijalankan di 7.4.

Tabel prioritas di bawah mengurutkan berdasarkan **dampak ÷ usaha**, bukan berdasarkan
ukuran fitur.

| # | Usulan | Jenis | Usaha | Dampak |
|---|---|---|---|---|
| 1 | CI: matriks PHP 7.4/8.3/8.5 + suite + pytest | pengaman | S | tinggi — mengunci semua yang sudah ada |
| 2 | Bridge: batas badan, batas laju, pesan galat tanpa bocor | keamanan | S–M | tinggi |
| 3 | `reserve` (baca + tulis) di CLI & chatbot | fitur | M | tinggi — satu-satunya siklus sirkulasi yang hilang |
| 4 | `fines.list` per baris + `member.list` | fitur | M | tinggi |
| 5 | `loan.list --offset` + `biblio:list --hidden` | fitur | S | sedang (memperbaiki paginasi) |
| 6 | `report --from/--to` (rentang tanggal) | fitur | S–M | sedang |
| 7 | Konteks percakapan + "lainnya" di chatbot | UX | M–L | tinggi untuk pengguna |
| 8 | Webhook idempoten + tanda tangan Meta | keamanan | S–M | sedang–tinggi |
| 9 | Dokumen kontrak relay untuk WhatsApp/Telegram | dokumentasi | S | tinggi (mencegah salah pasang) |
| 10 | `chatbot:log --stage/--surface/--role/--csv` | konsistensi | S | sedang |
| 11 | `chatbot:ask --locale/--channel` + envelope seragam | konsistensi | S | sedang |
| 12 | `clianything:doctor` memeriksa chatbot | diagnosa | S | sedang |
| 13 | Endpoint `/schema` (OpenAPI-lite) | DX | M | sedang |
| 14 | `usage` token LLM disimpan & ditampilkan | observability | S | rendah–sedang |
| 15 | `chatbot.js`: abort 15 s + satu retry baca | ketahanan | S | rendah–sedang |
| 16 | `maxlength` mengikuti `max_message_length` | bug kecil | S | rendah |

Yang **sudah kuat** dan sebaiknya tidak diutak-atik: matriks peran `Policy`
(guest/member/staff), gerbang tulis dua lapis (`allow_write` + `allow_bulk`) dengan
cadangan otomatis, penyamaran PII, guard pertanyaan/jawaban, riwayat tanpa PII, dan
penolakan alamat metadata pada klien model.

---

## A. CLI-Anything: permukaan baca lebih sempit dari datanya

### A1. Pinjaman tidak bisa dipaginasi

`CliAnything::loanList()` menerima `limit` tetapi **tidak** menerima `offset`, padahal
mengembalikan `total`:

```php
// plugins/Commands/Support/CliAnything.php:1124
public function loanList(string $status = 'active', string $memberId = '', int $limit = 20): array
```

Konsumennya juga tidak meneruskannya: `clianything:loan:list` hanya punya `--limit`, dan
`CliAnythingHttp` hanya memanggil `loanList(status, member, limit)`.

Konsekuensinya: tabel terbesar di perpustakaan (`loan`) hanya bisa dibaca halaman
pertama. Pemanggil tahu `total = 4.000` tetapi tidak punya cara mengambil baris ke-101.
Sementara `biblio.list` sudah punya `offset` + `LIMIT ... OFFSET` sejak awal — jadi ini
inkonsistensi, bukan keputusan desain.

**Perbaikan:** tambahkan `int $offset = 0` ke `loanList()`, teruskan ke SQL
(`LIMIT ? OFFSET ?`), ekspos `--offset` di command dan `offset` di bridge; kembalikan
`offset` di payload seperti `biblio.list` sudah melakukannya.

### A2. Staf tidak bisa melihat judul yang disembunyikan dari OPAC

`biblioList()` punya parameter `bool $includeHidden = false`, tetapi **tidak ada
pemanggil** yang mengisinya `true` — command dan bridge sama-sama hanya mengirim empat
argumen:

```php
// plugins/Commands/CliAnythingBiblioList.php:26
$this->service()->biblioList($q, $limit, $offset, $sort)
// plugins/Commands/Support/CliAnythingHttp.php:80-85 — idem
```

Memberi `true` hanya untuk staf adalah pola yang sudah dipakai chatbot
(`$this->role === Policy::STAFF` saat memanggil `biblioList`), jadi tinggal satu flag
`--hidden` (dan `include_hidden=1` di bridge) dengan penjaga: hanya saat aktor staf,
dan hasilnya menandai `opac_hide`.

### A3. Reservasi: satu-satunya siklus yang hilang

Tabel `reserve` ada di skema (`install/senayan.sql`: `member_id`, `biblio_id`,
`item_code`, `reserve_date`), GUI punya `admin/modules/circulation/reserve_list.php`,
dan logika bisnisnya sudah tertulis di `circulation_action.php:416` (cek dulu apakah
item benar-benar sedang dipinjam, baru `INSERT`). Tetapi di CLI:

```bash
$ grep -c "INSERT INTO reserve\|DELETE FROM reserve" plugins/Commands/Support/CliAnything.php
0
```

Satu-satunya sentuhan adalah `isReservedForOther()` (`:1742`) — dipakai untuk menolak
perpanjangan. Jadi bot bisa **mengembalikan** buku tetapi tidak bisa menjawab "buku ini
sedang direservasi siapa" atau "tolong reservasikan untuk M001", padahal
`loan.checkout`/`checkin`/`extend` sudah ada semua.

**Perbaikan (bertahap):**
1. `reserve.list` (baca) — `--status=active|expired`, `--member=`, `--biblio=`; murah,
   tidak menyentuh logika sirkulasi.
2. `reserve.place` / `reserve.cancel` (tulis) — memakai aturan GUI yang sama: hitung
   `reserve_limit` dari jenis anggota, tolak bila item sebenarnya tersedia, tulis
   `system_log`, dan hormati `allow_write`.
3. Intent `RESERVE_LIST` (staff) dan `MY_RESERVE` (member) dengan dua asersi per peran,
   plus baris `stage`/`intent` di riwayat.

Yang perlu diputuskan lebih dulu: apakah member boleh **membuat** reservasi lewat chat
sendiri (`allow_member_write` sudah ada untuk perpanjangan) — saran saya: baca dulu,
tulis hanya untuk staf pada fase pertama.

### A4. Denda hanya berupa angka, bukan daftar

`member.get` mengembalikan `outstanding_fines` (satu angka hasil `SUM(debet - credit)`).
Tidak ada cara melihat **rinciannya**:

```bash
$ grep -c "FROM fines WHERE member_id" plugins/Commands/Support/CliAnything.php
1        # hanya SUM, di memberGet()
```

Padahal `fines` punya `fines_date`, `description`, `debet`, `credit` — cukup untuk
menjawab "denda saya untuk apa saja" dan "denda bulan ini". `report.summary` juga hanya
punya satu total.

**Perbaikan:** `fines.list --member= --from= --to=`, ringkas per `description`, plus
`fines.total`. Tidak perlu menulis pembayaran (itu kewenangan petugas di GUI) — cukup
membaca, dan chatbot bisa menjawab dengan rincian alih-alih satu angka.

### A5. Tidak ada `member.list` / pencarian anggota

Satu-satunya akses anggota adalah `member.get` dengan id **persis**. Tidak ada cara
menjawab "siapa yang kartunya kedaluwarsa bulan ini" atau "anggota bernama Rina":

```bash
$ grep -c "member_name LIKE" plugins/Commands/Support/CliAnything.php
0
```

`report.summary` hanya menghitung `pending` dan `expired` secara total.

**Perbaikan:** `member.list --status=active|expired|pending --q= --limit= --offset=`,
dengan PII tetap disamarkan (nama boleh, e-mail/telepon hanya bila `allow_pii_reveal`).
Ini juga yang membuat `channel.members` bisa diisi tanpa membuka phpMyAdmin.

### A6. Laporan hanya "hari ini"

Seluruh `reportSummary()` memakai `CURDATE()` atau total sepanjang masa:

```php
// plugins/Commands/Support/CliAnything.php:1198-1199
'loans_today'   => ... DATE(loan_date)   = CURDATE(),
'returns_today' => ... DATE(return_date) = CURDATE(),
```

Tidak ada `--from/--to`, sehingga "laporan minggu lalu" atau "berapa peminjaman bulan
November" tidak bisa dijawab — baik dari CLI maupun dari chat (`report.summary` adalah
intent staf).

**Perbaikan:** `reportSummary(?string $from = null, ?string $to = null)`; saat kosong
tetap hari ini (kompatibel), saat diisi kembalikan blok `range` yang sama. Lalu intent
staf `REPORT_RANGE` yang membaca frasa "bulan lalu", "minggu ini", "sejak 1 November"
(parser tanggal kecil, bukan NLP).

### A7. `loan_history` diperiksa tetapi tidak pernah dibaca

`doctor()` memeriksa keberadaan tabel `loan_history` dan menyebutnya "required", tetapi
tidak ada satu pun pembaca. `loan.list --status=returned` membaca tabel `loan` yang
**aktif**, bukan arsip — begitu baris dipindahkan/dibersihkan, riwayatnya hilang dari
pandangan agen.

**Perbaikan:** `member.history --id=` dan `loan.history --from= --to=` (baca saja).
Ini juga menutup kebutuhan member: "riwayat pinjaman saya" yang sekarang hanya berisi
pinjaman aktif (`MY_LOANS`).

### A8. Kalender tutup tidak terbaca

Perhitungan jatuh tempo sudah menghormati hari libur
(`simbio_date::getNextDateNotHoliday`, `CliAnything.php:1780`), tetapi tabel `holiday`
tidak punya pembaca. Jawaban "kapan perpustakaan tutup" hanya berasal dari FAQ statis
yang bisa basi.

**Perbaikan:** `calendar.list --from= --to=` → tanggal tutup + nama hari; satu intent
FAQ tambahan yang memakai data nyata bila tersedia, dan jatuh tempo di jawaban chat
otomatis benar tanpa perlu ditulis manual di FAQ.

---

## B. Transport: bridge dan webhook belum setara dengan permukaan chat

### B1. Bridge HTTP tanpa batas badan dan tanpa batas laju

`CliAnythingHttp::params()` membaca `php://input` tanpa batas:

```php
// plugins/Commands/Support/CliAnythingHttp.php:197
$raw = file_get_contents('php://input');
```

Bandingkan dengan sisi chatbot yang sudah punya `Http::MAX_BODY = 262144` dan
`'too_large'`. Bridge juga tidak punya penghitung per menit (0 kemunculan `RateLimit`).
Token bocor = satu-satunya pertahanan.

**Perbaikan:** pakai ulang pola chatbot — batas badan (≥ `MAX_BODY`, kembalikan
`413 PAYLOAD_TOO_LARGE`), bucket per token/IP dengan `flock` (atau `ChannelStore` yang
sudah teruji), header `Retry-After`. Sekalian: `405` untuk `OPTIONS` yang tidak
didukung, agar klien tidak bingung.

### B2. Galat 500 membocorkan pesan internal

```php
// plugins/Commands/Support/CliAnythingHttp.php:55-64
'error' => ['code' => 'UNEXPECTED_ERROR', 'message' => $error->getMessage()]
```

Ini bukan kekhawatiran teoretis. `rows()` membungkus pesan mentah dari `Query::getError()`
ke dalam `QUERY_FAILED`:

```php
// plugins/Commands/Support/CliAnything.php:1872-1878
if ($query->getError() !== '' && $query->getError() !== null) {
    throw new CliAnythingException('QUERY_FAILED', $query->getError());
}
// lib/Query.php:172-173 — isinya PDOException::getMessage()
} catch (\PDOException $e) {
    $this->error = $e->getMessage();
```

...dan `CliAnythingException::toArray()` meneruskan `message` itu apa adanya ke badan
HTTP. Pesan PDO biasa memuat nama tabel, kolom, dan potongan klausa. Chatbot sudah
menyelesaikan kelas masalah ini: pengunjung dapat kalimat umum, kode tetap ada, teks
asli hanya untuk staf (`Engine::failure()`).

**Perbaikan:** kembalikan `code` + kalimat umum; simpan pesan asli ke `system_log`
(dan biarkan `context` membawa id yang diminta, bukan SQL); tampilkan `message` mentah
hanya bila `debug` di config menyala. Karena tidak ada satu pun pemanggil yang
menyaring pesan ini, perbaikannya harus di lapisan `toArray()`/`dispatch()`, bukan di
tiap pemanggil.

### B3. Tulis tidak idempoten

Gateway yang mengulang kiriman (atau agen yang menekan tombol dua kali) bisa memanggil
`loan.checkout` dua kali. Chatbot sudah menyelesaikannya untuk jalurnya sendiri (aksi
diambil **sebelum** dijalankan, sekali pakai — `Channel.php:93`), bridge belum:
tidak ada `Idempotency-Key`, tidak ada penyimpanan hasil.

**Perbaikan:** header `Idempotency-Key` opsional → `sha1(key)` disimpan bersama
envelope hasil selama 10 menit; permintaan kedua mengembalikan hasil pertama
(`"replayed": true`). Murah, dan menghilangkan kelas bug "kenapa buku ini terpinjam dua
kali" yang paling sulit direproduksi.

### B4. `doctor` tidak memeriksa chatbot, `chatbot:selftest` tidak memeriksa instalasi

Dua alat diagnosa yang saling buta:

* `clianything:doctor` (`:256`) memeriksa DB, `loan_history`, direktori cadangan,
  konsol — **tidak** memeriksa `files/chatbot` bisa ditulis, `config/chatbot.php` ada,
  breaker LLM, atau token kanal terisi.
* `chatbot:selftest` offline; ia membuktikan kode, bukan pemasangan.

**Perbaikan:** tambahkan empat pemeriksaan chatbot ke `doctor` (semuanya sudah punya
method: `LogStore::ensureDir`, `LlmBreaker::state`, `Llm::status`, `Channel::config`),
dan sebaliknya `chatbot:selftest --live` yang memanggil `doctor` + satu pertanyaan nyata.

### B5. Klaim "hubungkan WhatsApp" belum lengkap tanpa dokumen relay

Ini bukan bug kode, tetapi kesalahpahaman yang mahal. Bridge **mengembalikan** teks
jawaban di badan HTTP:

```php
// plugins/chatbot/Support/Webhook.php:48-55
Http::respond(['ok' => ..., 'reply' => (string)$result['reply'], ...], $status);
```

Meta Cloud API dan Telegram **tidak membaca badan respons webhook** — keduanya
mengharuskan server memanggil `POST /messages` (Meta) atau `sendMessage` (Telegram).
README menyebut "one URL serves every gateway" tanpa pernah menyatakan bahwa gateway
harus meneruskan `reply` ke pengguna.

**Perbaikan (pilih satu, jangan dua-duanya):**
* **Dokumentasi** — bagian "Untuk WhatsApp Cloud/Telegram langsung, pasang relay 10
  baris yang meneruskan `reply` ke API platform; contoh curl untuk keduanya."
* **Fitur** — `channel.deliver = 'relay' | 'meta' | 'telegram'` dengan pengirim teks
  minimal (tanpa media, tanpa PII, token dari config/env), memakai klien HTTP `Llm`
  yang sudah punya penjagaan host/ukuran/redirect.

Saran saya: dokumentasi dulu (S), fitur hanya bila memang ada pemasangan Meta langsung.

### B6. Webhook tidak idempoten dan tidak memverifikasi tanda tangan

Telegram mengulang `update_id` yang sama bila balasan lambat; WhatsApp juga bisa
mengirim ulang. Setiap ulangan menjalankan mesin lagi — bisa menghabiskan satu panggilan
model (`llm`) atau, lebih buruk, menjalankan konfirmasi dua kali (mitigasi sekarang:
aksi diambil sebelum dijalankan, jadi aman untuk tulis, tetapi tetap dobel jawaban dan
dobel baris log).

Tidak ada verifikasi `X-Hub-Signature-256` (HMAC `app_secret`) yang merupakan syarat
Meta Cloud; token bersama cukup untuk gateway mandiri, tidak untuk Meta.

**Perbaikan:** kumpulan `seen` per pengirim (`ChannelStore::allow($key,'msgs',1,300)`
dengan id pesan sebagai bucket, atau simpan N id terakhir) → ulangan dijawab 200 tanpa
memproses. Lalu `channel.app_secret` opsional: bila diisi, wajib tanda tangan sah.

### B7. `chatbot:ask` dan `chatbot:log` tertinggal dari halaman

Halaman riwayat sudah punya filter tahap/permukaan/peran dan ekspor CSV; CLI-nya belum:

```php
// plugins/Commands/ChatbotLog.php:30
'chatbot:log {--days=7} {--unanswered} {--feedback=} {--q=} {--limit=50} {--prune} {--json}'
```

`History::filters()` dan `History::csv()` sudah ada dan sudah diuji — tinggal menyambung
empat opsi. CLI adalah jalur cron/agen; justru di situ filter paling dibutuhkan.

Hal yang sama untuk `chatbot:ask`: tidak ada `--locale` (harus mengubah config untuk
menguji jawaban Inggris), tidak ada `--channel` (tidak bisa mereproduksi bug gateway
yang melibatkan `YA`/`BATAL` atau jatah per pengirim), dan `--json` mengeluarkan
respons mesin mentah, bukan envelope `{ok, schema, command, data, meta}` yang dipakai
semua perintah lain — agen harus mengkhususkan satu perintah.

---

## C. Chatbot: percakapan belum terasa seperti percakapan

### C1. Tidak ada konteks antar pesan

`Engine::handle()` menilai satu pesan tanpa memori. Setelah "cari buku sejarah"
menampilkan lima judul, pesan berikutnya "yang kedua" atau "ada terbitan 2020?" jatuh ke
pencarian katalog biasa dan (kemungkinan besar) tidak menemukan apa pun.

Padahal tempat menyimpan konteks sudah ada di kedua jalur: `$_SESSION` untuk peramban
dan `ChannelStore` untuk kanal. Isinya cukup **id + offset**, tidak boleh teks
pertanyaan atau PII:

```
['last_intent' => 'biblio.list', 'last_q' => 'sejarah', 'page' => 0, 'ids' => [12,44,51]]
```

**Perbaikan:** `Engine::handle($message, $context = [])` yang mengembalikan konteks
baru di `meta`; penyebutan ordinal ("yang kedua", "nomor 3") dan "punya yang lain?" /
"halaman berikutnya" diterjemahkan menjadi `biblio.get` atau `biblio.list` dengan
`offset` — yang sudah ada, lihat A1.

### C2. Daftar tidak bisa dilanjutkan

`runIntent()` selalu memanggil katalog dengan `offset = 0` (`Engine.php:1413`), dan
jawaban tidak membawa penanda "masih ada 34 lagi". Jadi pengguna melihat 5 dari 39 hasil
tanpa jalan ke sisanya — di chat maupun di kanal.

**Perbaikan:** sertakan `more` (`offset` berikutnya) di `meta` dan render satu tombol
chip "Lihat lainnya" yang mengirim pesan yang sama dengan `offset` bertambah. Ini
melengkapi C1 dan membuat A1 terpakai.

### C3. Kanal tidak punya umpan balik

Tombol 👍/👎 hanya ada di peramban (`chatbot__feedback-btn`). Di WhatsApp, jawaban
"tidak membantu" tidak bisa menandai apa pun, sehingga angka feedback di riwayat hanya
mewakili pengunjung OPAC — dan antrean tinjauan kehilangan sumber terbaiknya.

**Perbaikan:** kata kunci singkat opsional (`channel.feedback_words`, mis. "1"/"2") yang
mengaitkan feedback ke `req` terakhir pengirim — `LogStore::feedback($req, …)` sudah ada
dan sudah diuji.

### C4. Biaya model tidak pernah terlihat

`Llm::chat()` sudah mengembalikan `usage` (`Llm.php:887`), tetapi
`Engine` memasukkannya ke `meta['llm']` tanpa `usage`, dan riwayat menyimpan hanya
`stage='llm'`. Jadi "berapa token bulan ini" tidak bisa dijawab, padahal `max_calls_per_hour`
baru saja ditambahkan — batas tanpa meteran.

**Perbaikan:** simpan `prompt_tokens`/`completion_tokens` di baris log (dua field,
dipotong), lalu tambahkan ke `summary`: total token dan rata-rata per jawaban. Satu
asersi. Ini juga memungkinkan `chatbot:llm --usage` menampilkan estimasi biaya.

### C5. UI: fetch tanpa batas waktu

`chatbot.js` memanggil `fetch()` tanpa `AbortController` (`:219`, `:307`). Bila backend
menggantung, input tetap `aria-busy="true"` selamanya dan pengunjung kehilangan tombol
kirim sampai memuat ulang.

**Perbaikan:** abort 15 detik, lalu satu retry untuk **baca** saja (jangan pernah untuk
konfirmasi tulis — bahaya dobel). Sekalian `maxlength` masukan chat masih keras `500`
(`View.php:94`) padahal `max_message_length` bisa 40–2000: baca dari config.

---

## D. Pengaman yang belum ada

### D1. Tidak ada CI

`.github/` hanya berisi `ISSUE_TEMPLATE`. Seluruh suite dirancang offline, jadi
pekerjaan yang menutup semua celah lain justru yang paling murah:

```yaml
# .github/workflows/chatbot.yml (sketsa)
jobs:
  php:
    strategy: { matrix: { php: ['7.4', '8.3', '8.5'] } }
    steps:
      - run: php -l ... (semua berkas plugin)
      - run: CHATBOT_TESTS=1 php plugins/chatbot/tests/run.php
      - run: php -d error_reporting=E_ALL ... # gagal bila ada Deprecated
  python:
    steps:
      - run: pip install -e cli-anything[dev] && pytest cli-anything/tests
```

Manfaat langsung: klaim "PHP 7.4+" di `plugins/chatbot/README.md:50` dan `:173`
terverifikasi, dan deprecation PHP 8.5 (yang baru saja kita perbaiki manual) akan
tertangkap otomatis pada commit berikutnya.

### D2. Uji live-DB terlalu tipis

`chatbot:e2e` punya **12** dialog dan hanya memeriksa intent + teks tidak kosong
(`ChatbotE2e.php:66-75`). Tidak ada jalur tulis, tidak ada jalur kanal, tidak ada
perbandingan jawaban dengan/tanpa model. README sendiri mencantumkan "not yet exercised
against a live database" sebagai risiko.

**Perbaikan (bertahap):** tambah dialog (terutama negatif dan dua bahasa), asersi isi
(nama field wajib ada, PII tidak muncul), lalu satu job CI dengan MySQL + `sampledata.sql`
yang menjalankan `chatbot:e2e` — inilah yang akan menangkap "lulus offline, gagal di
MySQL" (mis. perbedaan `ONLY_FULL_GROUP_BY`).

### D3. Label `Lang::t()` di `Support/` belum dijaga

Pemindaian kunci yang saya tambahkan mencakup `pages/*` dan `Commands/Chatbot*`, bukan
`Support/Engine.php`, `Channel.php`, `History.php`. Salah ketik di sana masih akan
mencetak nama kunci ke pengguna. Perluas pemindaian ke seluruh berkas.

---

## Status pengerjaan

| # | Butir | Status | Bukti |
|---|---|---|---|
| 1 | CI matriks PHP + pytest | selesai | `docs/plans/chatbot-ci-workflow.yml` (salin ke `.github/workflows/chatbot.yml`); asersi `ci: a workflow runs the suite…` |
| 2 | Bridge: batas badan, laju, galat | selesai | `Support/BridgeGuard.php`, 4 asersi `bridge:` (413/429/prune/envelope) |
| 3 | `reserve` di CLI & chat | **baca saja** | `reserveList()`, `clianything:reserve:list`, `GET /reserve`, asersi `reads: reservations…` |
| 4 | `fines.list` + `member.list` | selesai | `finesList()`, `memberList()`, dua command + dua endpoint |
| 5 | `loan.list --offset`, `biblio:list --hidden` | selesai | `loanList(..., $offset)`, `--hidden` → `includeHidden` |
| 6 | `report --from/--to` | selesai | `reportSummary($from, $to)` + `range` |
| 7 | Konteks percakapan + "lainnya" | selesai | `Intent::FOLLOW_UP`, `Engine::seed()/context()`, `ChannelStore::putContext()`, sesi peramban |
| 8 | Webhook idempoten + tanda tangan | selesai | `Channel::signatureValid()`, `ChannelStore::markOnce()`, asersi `webhook:` |
| 9 | Dokumen kontrak relay | selesai | `docs/plans/chatbot-channel-relay.md` |
| 10 | `chatbot:log --stage/--surface/--role/--csv` | selesai | `ChatbotLog.php` |
| 11 | `chatbot:ask --locale/--channel` | selesai | `ChatbotAsk.php`, memakai `Channel::render()` |
| 12 | `clianything:doctor` memeriksa chatbot | selesai | `chatbotChecks()` → blok `chatbot` di payload |
| 13 | Endpoint `/schema` | selesai | `run()` di `CliAnythingHttp` + rute `GET /schema` |
| 14 | Token LLM disimpan & ditampilkan | selesai | `tokens_in`/`tokens_out` di `LogStore`, `summary()` menjumlahkan |
| 15 | `chatbot.js` abort 15 s + satu retry | selesai | `post()` + `sendPayload()`, retry hanya untuk baca |
| 16 | `maxlength` mengikuti config | selesai | `View::$maxLength`, `data-maxlength` |

Catatan pemasangan CI: branch ini dibuat lewat GitHub App yang tidak punya
izin `workflows`, sehingga `.github/workflows/chatbot.yml` tidak bisa
ditulis dari sesi ini (push ditolak, `PUT contents` juga 403). Definisi
workflow disimpan di `docs/plans/chatbot-ci-workflow.yml`; salin dengan:

```bash
mkdir -p .github/workflows
cp docs/plans/chatbot-ci-workflow.yml .github/workflows/chatbot.yml
```

Asersi `ci:` menerima salah satu dari dua lokasi itu, jadi suite tetap
menjaga isinya sampai berkas dipasang.

Butir A7 (`loan_history`) juga dipakai untuk `loan.history`; A8 lewat
`calendarList()`. Keputusan terbuka yang dulu ada di §A3 (apakah anggota boleh
membuat reservasi dari chat) dijawab **belum**: fase pertama hanya membaca, dan
`reserve.place` sengaja tidak dibuat.

---

## Urutan pengerjaan yang saya sarankan

**Sprint 1 (½ hari) — kunci yang sudah ada.** D1 CI, B1 batas badan+laju, B2 pesan
galat, D3 pemindaian kunci, C5 abort.

**Sprint 2 (1–2 hari) — tutup celah data yang paling sering ditanya.** A3 `reserve.list`
(baca saja dulu), A4 `fines.list`, A5 `member.list`, A1 `loan.list --offset`,
A2 `--hidden`.

**Sprint 3 (2–3 hari) — percakapan.** C1 konteks + C2 "lihat lainnya", lalu A6 rentang
laporan, B7 filter CLI, dan B6 dedupe webhook.

**Ditunda dengan sadar:** B5 pengiriman langsung Meta/Telegram (cukup dokumentasi
sampai ada pemasangan nyata), A7 `loan_history`, C4 token, B3 idempotency (berguna,
tetapi baru terasa setelah ada klien otomatis yang benar-benar mengulang).

---

## Keputusan yang perlu diambil sebelum mulai

1. **Reservasi lewat chat untuk member:** baca saja, atau boleh membuat? (saran: baca
   dulu; tulis hanya staf pada fase pertama, karena `reserve_limit` dan
   `enable_reserve` berasal dari jenis anggota dan belum pernah diuji mesin.)
2. **Bridge:** tetap satu token bersama, atau token per pemakai dengan lingkup
   (`read` / `write` / `member:read`)? Token bersama adalah batas keamanan terbesar yang
   tersisa di CLI-Anything.
3. **Kanal:** dokumentasi relay, atau implementasi pengirim langsung? Keduanya sah;
   jangan setengah-setengah karena orang akan mengira keduanya jalan.
4. **`loan_history`:** dijadikan sumber riwayat (`member.history`), atau tetap dibiarkan
   sebagai arsip internal SLiMS? Bila dijadikan sumber, perlu aturan retensi agar
   jawaban "riwayat saya" konsisten dengan GUI.
