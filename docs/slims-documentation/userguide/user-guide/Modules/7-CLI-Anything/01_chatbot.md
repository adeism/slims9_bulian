---
title: Chatbot Perpustakaan
description: Antarmuka percakapan untuk tamu, anggota, dan staf — di OPAC maupun di area admin — dengan pembatasan peran dan konfirmasi sebelum setiap transaksi.
---

Halaman ini membahas **Chatbot**, yaitu wajah percakapan dari fitur
[CLI-Anything](00_intro.md). Mesinnya sama: perintah yang dijalankan asisten
adalah perintah yang juga bisa Anda jalankan sendiri di terminal. Yang berbeda
hanya cara bertanyanya.

### Siapa yang bisa memakai

Peran ditentukan oleh **sesi SLiMS**, bukan oleh pesan. Tamu tidak bisa menjadi
anggota dengan mengetik sesuatu, dan anggota tidak bisa melihat data anggota lain
dengan menyebut nomornya.

| Kemampuan | Tamu (OPAC) | Anggota (sudah masuk) | Staf (admin) |
|---|---|---|---|
| Cari judul, lihat detail, cek ketersediaan eksemplar | ✅ | ✅ | ✅ |
| Cek status satu eksemplar lewat kode item | ✅ | ✅ | ✅ |
| Pinjaman dan denda sendiri | ❌ — diarahkan masuk | ✅ hanya akun sendiri | — |
| Pinjaman anggota lain | ❌ | ❌ | ✅ |
| Angka harian, diagnostik sistem | ❌ | ❌ | ✅ |
| Pinjam / kembali / perpanjang | ❌ | perpanjang milik sendiri, bila diizinkan | ✅ setelah konfirmasi |
| Menghapus data | ❌ | ❌ | ❌ (perintahnya tidak ada) |

Bila tamu menanyakan *"pinjaman saya"*, jawabannya bukan pesan galat, melainkan
tautan untuk masuk ke area anggota.

### Contoh percakapan

**Tamu**

> **Anda:** cari buku sejarah  
> **Asisten:** Ditemukan 5 dari 37 judul untuk "sejarah": …

> **Anda:** apakah buku #12 tersedia?  
> **Asisten:** Judul #12 — Sejarah Indonesia Modern · 2/3 eksemplar tersedia

**Anggota**

> **Anda:** pinjaman saya  
> **Asisten:** 2 pinjaman aktif: … (salah satunya bertanda *terlambat 4 hari*)

> **Anda:** denda saya  
> **Asisten:** Denda belum dibayar Rp6.000 · pinjaman aktif 2 · terlambat 1

**Staf**

> **Anda:** pinjaman terlambat  
> **Asisten:** 12 pinjaman terlambat: …

> **Anda:** ringkasan hari ini  
> **Asisten:** Pinjam hari ini 8 · Kembali hari ini 5 · Terlambat 12 · …

### Pencarian yang memaafkan salah ketik

Tidak semua orang mengetik judul dengan benar: *"sejarh"*, *"laskr pelangi"*,
*"metodelogi"*. Chatbot tidak langsung menjawab "tidak ada"; ia mencari dalam
tiga tahap, dan tahap berikutnya hanya dijalankan bila tahap sebelumnya kosong.

| Tahap | Yang dilakukan | Contoh |
|---|---|---|
| 1. persis | semua kata dicocokkan ke judul, ISBN/ISSN, nomor panggil, pengarang, subjek, dan penerbit | `sejarah indonesia` |
| 2. kata dipendekkan | dua huruf terakhir dibuang, sehingga salah ketik di ujung kata tetap menemukan judulnya | `sejarh` → `seja` |
| 3. "mungkin maksud Anda" | judul terdekat dihitung dari kemiripan teks | `laskr pelangi` → *Laskar Pelangi* (86%) |

Urutan hasil juga diperhitungkan, bukan sekadar "yang terbaru di atas":

* judul yang persis sama lebih tinggi daripada judul yang hanya memuat kata itu;
* ISBN yang diketik (atau hasil pindai barcode) langsung menuju judulnya;
* nomor panggil, pengarang, subjek, lalu penerbit menyusul di bawahnya;
* bila nilainya sama, **jumlah peminjaman** menentukan — judul yang sering
  dipinjam naik.

Karena itu *"buku populer"* atau *"terlaris"* menampilkan judul yang paling
sering dipinjam, dan tiap baris menyebutkan `41x dipinjam` supaya urutannya
terlihat, bukan sekadar dijanjikan. *"Buku terbaru"* mengurutkan dari yang
terakhir diperbarui. Judul yang disembunyikan dari OPAC (`opac_hide`) tidak
muncul untuk tamu dan anggota, tetapi tetap bisa ditemukan staf.

Contoh percakapan:

```
Anda: cari sejarh
Chatbot: Ditemukan 1 dari 1 judul untuk "sejarh":
  [i] Tidak ada yang persis cocok dengan "sejarh", jadi ini judul yang paling dekat.
  • Sejarah Indonesia Modern [2/3 Tersedia]  Budi Santoso · 2019 · 959.8 BUD s

Anda: buku populer
Chatbot: Judul yang paling sering dipinjam:
  • Sejarah Indonesia Modern [2/3 Tersedia]  … · 41x dipinjam
  • Sejarah Nusantara [0/1 Tersedia]  … · 7x dipinjam

Anda: cari laskar pelangii
Chatbot: Tidak ada yang persis cocok dengan "laskar pelangii". Mungkin maksud Anda salah satu ini?
  • Laskar Pelangi [86%]  Andrea Hirata · 2005
  [i] Kirim lagi judulnya, pakai kata yang lebih sedikit, atau sebut nama pengarangnya.
```


#### Bisa disesuaikan

Semua angka di atas bukan pajangan; Ubah lewat blok `search` di
`config/chatbot.php`. Cukup tulis kunci yang ingin diubah — sisanya memakai
nilai bawaan, dan blok `weights` digabung, bukan ditimpa seluruhnya.

```php
'search' => [
    'sort' => 'relevance',
    'typo' => true,             // tahap "kata dipendekkan"
    'suggestions' => 5,         // jumlah judul pada "mungkin maksud Anda"
    'min_similarity' => 0.55,   // di bawah ini dianggap tidak mirip
    'stopwords' => ['skripsi'], // kata yang diabaikan, tambahan
    'weights' => [
        'author' => 45,         // pengarang jadi lebih penting
    ],
],
```

Blok yang sama dibaca console dari `config/cli_anything.php`, sehingga aturan
pencarian chatbot dan terminal tidak berbeda diam-diam.

Bila katalog Anda sangat besar, Anda boleh menambahkan index FULLTEXT pada
`biblio.title`; chatbot akan memakainya secara otomatis (dan tetap memakai
pencarian biasa bila index tidak ada). Perintah di bawah **tidak** dijalankan
oleh plugin — ini keputusan Anda sebagai pengelola basis data:

```sql
ALTER TABLE biblio ADD FULLTEXT INDEX ft_biblio_title (title);
```

### Pertanyaan umum (FAQ)

Tidak semua pertanyaan soal koleksi. "Jam buka?", "nomor telepon?", "alamat?",
"berapa dendanya?" dijawab dari **satu halaman isi** yang perpustakaan miliki
sendiri, bukan dari tabel katalog.

```
plugins/chatbot/Support/faq.sample.php     contoh bawaan (15 pertanyaan)
            ↓ salin
config/chatbot.faq.php                     isi sungguhan, di luar git
```

```bash
cp plugins/chatbot/Support/faq.sample.php config/chatbot.faq.php
php index.php chatbot:faq        # tampilkan isi + periksa kesalahannya
```

Sebelum disalin, chat menjawab dari contoh bawaan, jadi pemasangan baru sudah
langsung berguna. **Nilai pada contoh hanyalah contoh**: jam layanan, alamat,
nomor telepon, denda, dan biaya keanggotaan wajib diganti dengan kebijakan
perpustakaan Anda sebelum dipakai publik.

Satu entri berbentuk:

```php
[
    'id' => 'hours',
    'question' => 'Jam buka perpustakaan',
    'question_en' => 'Opening hours',
    'keywords' => ['jam buka', 'buka', 'tutup', 'opening hours', 'weekend'],
    'answer' => 'Senin–Jumat 08.00–16.00, Sabtu 09.00–12.00.',
    'answer_en' => 'Monday to Friday 08.00–16.00, Saturday 09.00–12.00.',
],
```

Contoh bawaan sudah memuat pertanyaan yang paling sering datang: jam buka,
alamat dan lokasi, telepon/WhatsApp, surel, cara menjadi anggota, biaya dan
masa berlaku keanggotaan, batas pinjam, perpanjangan, denda, reservasi, ruang
baca dan wifi, layanan referensi, kunjungan sekolah, donasi buku, serta kartu
anggota hilang.

Cara memilih jawaban sengaja hati-hati:

* frasa kata kunci yang diketik persis ("jam buka", "nomor telepon") menang;
* bila ada salah ketik, kata diterima jika mirip minimal 78% (`telepn` →
  `telepon`) **dan** kata yang dikenali mencakup minimal 30% dari yang diketik,
  sehingga "pinjamkan B00001 ke anggota 123" tidak dijawab dengan halaman
  keanggotaan hanya karena ada kata "anggota";
* pertanyaan hanya dicoba ketika pesan **bukan** perintah yang jelas —
  "pinjaman saya" tetap pertanyaan pinjaman, "cari buku sejarah" tetap
  pencarian;
* jawaban berbahasa Inggris dipakai bila situs berbahasa Inggris dan entri
  memuat `answer_en`.

Ambang dan jumlah pertanyaan lain dapat diubah lewat blok `faq` di
`config/chatbot.php`:

```php
'faq' => [
    'enabled' => true,
    'threshold' => 0.62,   // lebih kecil = lebih banyak menjawab
    'topics' => 3,         // pertanyaan lain yang ditawarkan
],
```

### Riwayat percakapan

Setiap pesan tercatat di `files/chatbot/` (satu berkas per bulan). Tidak ada
tabel baru, tidak ada nama anggota, nomor telepon, atau alamat IP: hanya hash
aktor, potongan pertanyaan (300 karakter), intent, jawaban FAQ, dan lama
proses. Retensi bawaan 90 hari.

Staf membuka **System → Chatbot history**:

* saring per rentang hari, permukaan (OPAC, admin, WhatsApp, Telegram), peran,
  tahap jawaban (FAQ, katalog, jawaban model, dan alasan model tidak dipakai),
  "belum terjawab", dan "ditandai tidak membantu";
* klik satu percakapan untuk melihat rinciannya, termasuk tahap yang
  menghasilkan jawaban itu;
* ekspor CSV (tanpa data pribadi), kolom `stage` ikut;
* angka mingguan: persen terjawab, jumlah yang belum terjawab, 👍/👎, latensi
  p50/p95, aturan guard yang menolak, berapa jawaban yang benar-benar datang
  dari model, dan daftar pertanyaan yang paling sering ditanya tetapi tidak
  pernah terjawab.

Dari terminal: `php index.php chatbot:log --days=7 --unanswered`.

### Memperbaiki jawaban yang salah

Di **System → Chatbot review** ada antrean: pertanyaan yang belum terjawab
(30 hari) dan jawaban yang ditandai tidak membantu. Tindakan yang tersedia:

| Tindakan | Akibat |
|---|---|
| Tambah kata kunci | frasa baru untuk entri yang sudah ada |
| Entri baru | entri lengkap, berstatus **draf** sampai diaktifkan |
| Sembunyikan | entri tidak lagi dijawab, isinya tetap ada |
| Blokir / di luar cakupan | membuat aturan guard (lihat bagian berikut) |
| Uji pertanyaan | melihat jawaban yang akan diterima pengunjung |

Semua perubahan masuk ke `files/chatbot/faq.local.php`, **bukan** ke
`config/chatbot.faq.php`; berkas isi asli tidak pernah diubah dari browser.
Setiap penyimpanan divalidasi, ditulis atomik, menyimpan satu versi
sebelumnya (bisa dikembalikan satu klik), dan dicatat di audit dengan nama
staf.

### Memblokir pertanyaan dan jawaban terlarang

**System → Chatbot rules** memuat dua daftar:

* aturan **question** dijalankan sebelum mesin intent: pesan yang diblokir
  tidak pernah mencapai katalog atau layanan;
* aturan **answer** menyaring isi FAQ saat dimuat dan setiap jawaban sebelum
  ditampilkan, termasuk judul yang datang dari katalog.

Setiap aturan punya jenis (frasa, kata, atau regex maksimal 120 karakter),
kategori, aksi (tolak, arahkan ke meja layanan, sembunyikan), dan **alasan
wajib**. Pencocokan menormalkan dulu huruf besar/kecil, tanda baca, karakter
tak terlihat, dan angka yang dipakai sebagai huruf, sehingga "b3bas  denda!!"
tetap tertangkap. Halaman menampilkan berapa pertanyaan FAQ normal yang juga
ikut diblokir oleh aturan itu — kalau angkanya besar, aturannya terlalu luas.

Bawaannya kosong dan mati (`guard.enabled`), jadi pemasangan atau pembaruan
tidak mengubah perilaku sampai administrator menyalakannya.

### Mengukur mutu

* `php index.php chatbot:eval` menjalankan korpus 124 kalimat (Indonesia dan
  Inggris, tiga peran) dan mencetak akurasi, toleransi salah ketik, paritas
  bahasa, dan kontrak tampilan. Gagal (exit code 1) bila di bawah target.
* `php index.php chatbot:eval --sweep` menampilkan precision/recall untuk
  ambang FAQ 0.40–0.80, untuk membuktikan ambang bawaan bukan tebakan.
* `CHATBOT_E2E=1 php index.php chatbot:e2e` menjalankan dialog baca-saja
  terhadap basis data sungguhan (untuk staging).

### Transaksi selalu dua langkah

Asisten tidak pernah langsung menulis. Permintaan transaksi dijawab dengan
**rencana**, lalu menunggu konfirmasi:

> **Anda:** pinjamkan B00001 ke anggota 123  
> **Asisten:** Rencana saja, belum ada yang ditulis  
> Anggota 123 · Rina Kartika  
> • Sejarah Indonesia Modern — B00001 · jatuh tempo 04/12/2026 · siap  
> Konfirmasi berlaku 180 detik dan hanya bisa dipakai sekali.  
> **[Konfirmasi] [Batal]**

Aturan yang perlu diingat:

1. **Rencana bukan transaksi.** Selama tombol Konfirmasi belum ditekan, tidak ada
   baris yang ditulis dan tidak ada denda yang terbentuk.
2. **Konfirmasi sekali pakai dan cepat kedaluwarsa.** Bila tombol dibiarkan terlalu
   lama, asisten akan menyusun ulang rencananya.
3. **Administrator tetap bisa mematikan penulisan.** Bila dimatikan, rencana tetap
   ditampilkan beserta alasannya — jadi Anda bisa melihat apa yang *akan* terjadi.
4. **Semua yang ditulis tercatat.** Setiap transaksi masuk ke log sistem dengan
   identitas staf (atau anggota, untuk perpanjangan mandiri), sehingga bisa
   ditelusuri di kemudian hari.

### Yang sengaja tidak dilakukan

* **Menghapus** data bibliografi, eksemplar, atau anggota.
* **Mengubah** aturan pinjam, denda, atau data katalog.
* **Menampilkan** email, telepon, atau alamat anggota — selalu tersamar, bahkan
  untuk staf.
* **Menjawab** pertanyaan di luar koleksi dan sirkulasi (mis. kebijakan anggaran).

### Mengaktifkan

1. Salin `config/chatbot.sample.php` menjadi `config/chatbot.php`.
2. Aktifkan plugin dari terminal:

   ```bash
   php index.php plugin:list --type=all
   php index.php plugin:activate <id>
   ```

3. Menu **Chatbot** muncul di OPAC (`index.php?p=chatbot`), dan **Sistem → Chatbot**
   muncul di area admin.
4. Uji dulu tanpa membuka penulisan:

   ```bash
   php index.php chatbot:selftest
   php index.php chatbot:ask "pinjaman terlambat"
   ```

5. Bila ingin mencoba transaksi, buka `allow_write` di `config/cli_anything.php`
   **dan** `allow_admin_write` di `config/chatbot.php`, lalu coba satu transaksi
   pada data uji.

### Dipasang di SLiMS yang belum diubah

Chatbot tidak menuntut perubahan kode inti. Ia hanya menambah berkas di
`plugins/chatbot/` dan `config/`, lalu memakai API plugin bawaan SLiMS 9:
menu OPAC/System dan kait `custom_api_route` yang sudah dijalankan
`api/v1/routes.php`.

Artinya Anda bisa memasangnya di instalasi SLiMS 9 Bulian yang masih asli:

```bash
cp -r plugins/chatbot /var/www/slims/plugins/
cp config/chatbot.sample.php /var/www/slims/config/chatbot.php
cd /var/www/slims && php index.php plugin:list --type=all
```

Bila hanya folder chatbot yang disalin, plugin tetap punya lapisan data:
salinan layanan CLI-Anything disertakan di `Support/vendor/` dan hanya dipakai
kalau `plugins/Commands/Support/CliAnything.php` tidak ada. Penulisan transaksi
tetap tertutup sampai Anda menambahkan `config/cli_anything.php`:

```php
<?php
return ['allow_write' => true];
```

Persyaratannya sama dengan SLiMS sendiri: PHP 7.4 atau lebih baru, MySQL/
MariaDB dengan skema SLiMS 9, dan tabel `biblio`, `item`, `member`, `loan`,
`fines` yang selalu ada. Penulisan memakai kelas sirkulasi milik SLiMS, jadi
aturan pinjam, struk, dan catatan `system_log` sama seperti dari area admin.

### Manfaat dan risikonya

Sebelum memasang, ada baiknya tahu apa yang bertambah dan apa yang perlu
dijaga.

**Yang bertambah**

| Yang ditambahkan | Sifat |
|---|---|
| folder `plugins/chatbot/` | baru, tidak menimpa berkas apa pun |
| `config/chatbot.php` | baru, dari contoh yang disediakan |
| menu **Chatbot** di OPAC dan **Sistem → Chatbot** | bisa dimatikan lewat konfigurasi |
| rute `api/chatbot/v1/message` | **hanya** aktif bila webhook dinyalakan dan token diisi |
| baris di `system_log` | satu baris untuk setiap transaksi yang benar-benar ditulis |

Tidak ada tabel baru, tidak ada kolom baru, dan tidak ada berkas `admin/`,
`lib/`, atau `index.php` yang diubah. Plugin juga tidak pernah menjalankan
`ALTER TABLE`.

**Manfaat**

* Pertanyaan rutin ("apakah buku ini tersedia?", "kapan jatuh tempo saya?",
  "berapa denda saya?") terjawab tanpa antre di meja sirkulasi.
* Pencarian memaafkan salah ketik dan diurutkan relevansi, sehingga katalog
  lebih mudah ditelusuri; "buku populer" menjadi daftar bacaan yang siap
  dipakai.
* Peran ditentukan sesi, bukan isi pesan: anggota tidak mungkin melihat data
  anggota lain, dan tamu diarahkan untuk masuk.
* Transaksi tetap dua langkah dan tercatat di log audit, dengan pengenal staf
  atau anggota yang sebenarnya.

**Risiko dan pengamannya**

| Risiko | Pengamanan bawaan |
|---|---|
| Transaksi keliru pada data nyata | penulisan mati secara bawaan (`allow_admin_write`/`allow_write`), selalu didahului pratinjau, konfirmasi sekali pakai dan kedaluwarsa 180 detik, setiap commit diaudit |
| Data pribadi terbaca di layar atau aplikasi pesan | e-mail, telepon, dan alamat selalu disamarkan; tidak ada jalan membuka data aslinya dari chat |
| Webhook disalahgunakan | mati secara bawaan, wajib token, pengirim tak dikenal diperlakukan sebagai tamu, dibatasi per pengirim |
| Folder rencana transaksi diakses lewat URL | nama berkas berupa hash, diberi penjaga `<?php exit; ?>`, folder `0700` dengan `.htaccess` penolak |
| Pencarian lambat pada katalog sangat besar | satu halaman maksimal 100 baris (chat 5), saran dibatasi 300 judul; index FULLTEXT dipakai otomatis bila Anda menambahkannya |
| Belum diuji pada basis data nyata di repositori ini | pasang dengan penulisan mati, jalankan `chatbot:selftest`, lalu uji di salinan panggung sebelum membuka penulisan |

**Mencabut pemasangan**

```bash
php index.php plugin:deactivate <id>
rm -rf plugins/chatbot
rm config/chatbot.php
```

Tidak ada yang perlu dibalik di basis data. Yang tertinggal hanyalah riwayat
audit di `system_log` dan — bila webhook dipakai — folder `SB files/chatbot/`;
keduanya aman dihapus setelah dibaca.

### Lewat WhatsApp atau Telegram

Pertanyaan tidak harus datang dari halaman web. Mesin yang sama bisa menjawab
lewat webhook, sehingga pustakawan tetap bisa bertanya dari ponsel.

1. Isi blok `channel` di `config/chatbot.php`:

   ```php
   'channel' => [
       'enabled' => true,
       'token' => '<rangkaian acak yang panjang>',
       'verify_token' => '<kata sandi verifikasi Meta>',
       'members' => ['whatsapp:628123456789' => 'M001'],
       'staff'   => ['telegram:987654321' => 1],
   ],
   ```

2. Arahkan gateway (WhatsApp Cloud API, BotFather, atau gateway lokal) ke
   `https://<alamat-perpustakaan>/index.php?p=api/chatbot/v1/message` dengan
   header `X-Chatbot-Token: <token>`. Untuk WhatsApp, isi URL verifikasi dan
   `verify_token` dengan nilai yang sama.
3. Kirim satu pesan percobaan dari nomor yang **tidak** ada di daftar. Balasan
   yang benar adalah ajakan masuk area anggota, bukan data orang lain.

Yang perlu dipahami:

* **Daftar di `members` dan `staff` adalah satu-satunya penentu identitas.**
  Nomor atau chat id yang tidak terdaftar diperlakukan sebagai tamu. Sistem
  tidak pernah menebak akun dari isi pesan atau mencocokkan nomor telepon ke
  tabel anggota.
* **Konfirmasi dilakukan dengan membalas.** Karena tidak ada sesi peramban,
  rencana transaksi disimpan di server per pengirim dan balasan akhirnya
  berbunyi *"Balas YA untuk menulis, atau BATAL untuk membatalkan."* Rencana
  kedaluwarsa dalam 180 detik dan hanya bisa dipakai sekali.
* **Balasan berupa teks biasa**, dipotong pada 1.400 karakter agar muat di
  WhatsApp atau SMS. Data pribadi tetap disamarkan seperti di web.
* **Berkas sementara** disimpan di `SB files/chatbot/` (dapat diubah lewat
  `storage_dir`), dengan `.htaccess` yang menolak akses web dan nama berkas
  berupa hash, bukan nomor telepon.
* **Matikan bila tidak dipakai.** `enabled => false` menutup rute webhook
  sepenuhnya; rute bahkan tidak terdaftar.

### Bila ada yang tidak berjalan

| Gejala | Kemungkinan penyebab | Tindakan |
|---|---|---|
| Menu Chatbot tidak muncul | plugin belum aktif | `php index.php plugin:list --type=all`, lalu aktifkan |
| Muncul "asisten sedang dimatikan" | `enabled` / `opac` / `admin` bernilai salah | periksa `config/chatbot.php` |
| Setiap kirim pesan meminta muat ulang | cookie sesi diblokir atau halaman dari cache | muat ulang, periksa pengaturan sesi |
| Tombol Konfirmasi menjawab "kedaluwarsa" | melebihi 180 detik | ulangi pertanyaannya |
| Rencana tampil tetapi tidak bisa ditulis | gerbang tulis masih tertutup | buka secara sengaja, lalu cek `doctor` |
| Jawaban `UNEXPECTED_ERROR` | basis data atau tabel `loan_history` bermasalah | jalankan `php index.php clianything:doctor` |
| Buku ada tetapi tidak ditemukan | judul disembunyikan dari OPAC (`opac_hide`) | cari dari akun staf, atau periksa status sembunyinya |
| Hasil populer tampak tidak wajar | riwayat `loan` baru sebagian dimigrasi | wajar pada data uji; urutan mengikuti jumlah pinjaman yang tercatat |
| Chat menjawab "tidak ada yang cocok" untuk jam buka | `config/chatbot.faq.php` belum ada atau `faq.enabled` mati | jalankan `php index.php chatbot:faq`, lalu salin contohnya |
| Halaman riwayat kosong | belum ada percakapan atau `log.enabled` mati | cek `php index.php chatbot:log`, nyalakan blok `log` |
| Semua pertanyaan ditolak dengan kalimat yang sama | satu aturan answer terlalu luas | buka **Chatbot rules**, lihat kolom "Memblokir", persempit polanya |
| Perbaikan tidak bisa disimpan | `files/chatbot` tidak bisa ditulis PHP | beri izin tulis, atau set `faq.overlay_file` |
| `chatbot:selftest` menyebut "repaired at load" | ada nilai salah ketik di `config/chatbot.php` | betulkan nilainya; chat tetap jalan dengan nilai aman |
| Integrasi WhatsApp menerima 413 | badan permintaan lebih dari 256 KB | kirim hanya pesan yang relevan, bukan riwayat percakapan |
| Uji koneksi model gagal | URL dasar, kunci, atau izin host | lihat [04_llm.md](04_llm.md) untuk arti tiap kode |
| Model tiba-tiba berhenti menjawab, riwayat mencatat `llm-budget` | kuota per jam habis (`max_calls_per_hour`) | naikkan bila memang disengaja; chat tetap jalan tanpa model |
| Model tidak pernah dipanggil meski saklar menyala | `use_for_answers` mati, breaker terbuka, atau `base_url` ditolak | periksa baris status di **Chatbot LLM**; alasan penolakan host tertulis di sana |
| Server model lokal bernama (`host.docker.internal`) ditolak | nama tidak bisa dipastikan sebagai alamat privat | tambahkan ke **Selalu izinkan host ini** |
| Jawaban model tidak punya tanda "otomatis" | `label_replies` dimatikan | nyalakan bila pengunjung perlu tahu itu bukan kebijakan resmi |
| Webhook menjawab `404 CHATBOT_DISABLED` | `channel.enabled` mati atau `token` kosong | isi keduanya, lalu simpan ulang |
| Webhook menjawab `401 UNAUTHORIZED` | header token salah atau gateway tidak mengirimnya | samakan dengan `channel.token` |
| Balasan selalu "masuk ke area anggota" | nomor/chat id belum terdaftar | tambahkan ke `channel.members` atau `channel.staff` |
| Balasan `RATE_LIMITED` | terlalu banyak pesan per menit dari satu pengirim | naikkan `rate_limit_per_minute` bila perlu |

### Untuk pengembang

Rincian arsitektur, kontrak JSON, dan daftar berkas ada di
[plugins/chatbot/README.md](https://github.com/adeism/slims9_bulian/blob/master/plugins/chatbot/README.md).
Panduan mengisi FAQ ada di [02_faq.md](02_faq.md).
dan di [Development Guide → Console → CLI-Anything](../../../development-guide/06-Console/05-CLI-Anything.md).
