# Kanal pesan: kontrak relay WhatsApp & Telegram

Tanggal: 2026-12-01 · Branch: `arena/b6a71128-slims9-bulian`
Berlaku untuk: `plugins/chatbot` (`Channel`, `Webhook`, `ChannelStore`)

Dokumen ini menjelaskan **apa yang harus dilakukan dan tidak boleh dilakukan**
oleh lapisan yang menghubungkan WhatsApp/Telegram ke SLiMS. Chatbot tidak
mengirim pesan keluar sendiri; ia hanya menjawab satu request HTTP. Siapa pun
yang memanggil endpoint itu bertanggung jawab mengirim jawabannya kembali ke
pengguna.

> Keputusan yang diambil: **relay tidak dibangun di dalam plugin.** Alasannya
> ada di bagian [Kenapa bukan di plugin](#kenapa-bukan-di-plugin). Yang
> disediakan hanya kontrak yang bisa diuji, plus perintah konsol untuk
> mereproduksi satu pesan.

---

## 1. Gambaran alur

```
WhatsApp Cloud / Telegram
        │  webhook (POST, JSON)
        ▼
┌─────────────────────────────┐
│ relay (milik perpustakaan)  │  1. verifikasi milik platform (opsional)
│  - Node/PHP/Go, apa saja    │  2. teruskan ke SLiMS dengan token
└─────────────────────────────┘
        │  POST index.php?p=api/chatbot/v1/message
        │  X-Chatbot-Token: <channel.token>
        ▼
┌─────────────────────────────┐
│ SLiMS + plugins/chatbot     │  Engine → CLI-Anything → MySQL
│  Webhook::dispatch()        │  balasan: {ok, role, reply, pending, intent}
└─────────────────────────────┘
        │  JSON
        ▼
relay mengirim `reply` kembali ke pengguna lewat API platform
```

Relay adalah **satu fungsi kecil**: terima webhook, ubah ke bentuk yang
dimengerti `Channel::normalize()`, kirim balik `reply`. Tidak ada logika
pinjam/kembali/denda di sana — semuanya sudah ada di SLiMS, dan duplikasi di
relay akan membuat dua kebenaran.

---

## 2. Kontrak endpoint SLiMS

### 2.1 Request

```
POST index.php?p=api/chatbot/v1/message
Content-Type: application/json
X-Chatbot-Token: <channel.token>
```

Body yang diterima (pilih salah satu; `Channel::normalize()` mendeteksi bentuknya):

| Bentuk | Contoh |
| --- | --- |
| Normalized (disarankan untuk relay baru) | `{"channel":"whatsapp","from":"628123456789","text":"pinjaman saya","message_id":"wamid.X"}` |
| Telegram asli | `{"message":{"chat":{"id":987654321},"text":"…"}}` |
| WhatsApp Cloud asli | `{"entry":[{"changes":[{"value":{"messages":[{"from":"…","id":"wamid.X","text":{"body":"…"}}]}}]}]}` |
| Gateway lokal | `{"phone":"628123456789","message":"…"}` |

`message_id` (atau `id` di dalam payload WhatsApp) **wajib** diteruskan bila
platform memberikannya: itulah kunci deduplikasi (bagian 4).

### 2.2 Response

```json
{
  "ok": true,
  "role": "member",
  "reply": "Pinjaman aktif: …",
  "pending": false,
  "intent": "my.loans",
  "error": null
}
```

| Field | Arti untuk relay |
| --- | --- |
| `reply` | teks siap kirim, ≤1400 karakter, **plain text** (tanpa HTML/Markdown) |
| `pending` | `true` berarti balasan berisi rencana tulis; pengguna harus membalas `YA`/`BATAL` |
| `intent` | untuk telemetri relay, bukan untuk logika |
| `error` | `null` atau `{code, message}`; kode yang sama dengan tabel di README |

Status HTTP: `200` sukses, `401` token salah, `404` kanal mati, `413` body
>256 KB, `422` pesan kosong/galat layanan, `429` terlalu sering.

**Relay tidak boleh mengubah `reply`.** Memotong, meng-escape ulang, atau
menerjemahkannya akan membuat teks yang diuji berbeda dengan yang dibaca
pengguna. Kalau platform butuh format lain, ubah di `Channel::render()`.

---

## 3. Verifikasi milik platform

Dua lapis, keduanya opsional kecuali yang pertama:

1. **Token bersama** (`channel.token`) — wajib, sudah aktif.
2. **Tanda tangan isi** (`channel.signature_secret`) — untuk Meta.

### 3.1 Meta (WhatsApp Cloud)

Di Meta App Dashboard, isi *App Secret*. Lalu di `config/chatbot.php`:

```php
'channel' => [
    'enabled'   => true,
    'token'     => '<rahasia-panjang-acak>',
    'signature_secret' => '<app-secret-meta>',
    'verify_token'     => '<rahasia-handshake>',
],
```

Dengan `signature_secret` terisi, setiap request **harus** membawa
`X-Hub-Signature-256: sha256=<hex>` yang merupakan
`HMAC-SHA256(body-mentah, app_secret)`. Yang ditandatangani adalah byte asli
body, bukan JSON yang sudah di-decode lalu di-encode ulang — urutan kunci dan
spasi berubah, dan tanda tangannya tidak akan cocok.

Handshake langganan (`GET` dengan `hub.mode=subscribe`) ditangani
`Webhook::verify()`; tidak perlu diteruskan ke relay.

### 3.2 Telegram

Telegram mendukung `secret_token` pada `setWebhook`:

```bash
curl -X POST "https://api.telegram.org/bot<TOKEN>/setWebhook" \
  -d "url=https://perpustakaan.example.id/index.php?p=api/chatbot/v1/message" \
  -d "secret_token=<rahasia-acak>"
```

Telegram lalu mengirim header `X-Telegram-Bot-Api-Secret-Token`. Header ini
**tidak** diperiksa oleh `Channel::authorized()` (yang hanya mengenal
`X-Chatbot-Token`/`Bearer`). Karena itu, untuk Telegram relay harus:

- meneruskan `X-Chatbot-Token` (token SLiMS) ke SLiMS, dan
- memeriksa header Telegram di sisi relay sebelum meneruskan apa pun.

Alternatif tanpa relay: pakai gateway lokal yang memang mengirim
`X-Chatbot-Token`.

---

## 4. Idempotensi

Platform mengirim ulang webhook sampai menerima `200`. `Channel::handle()`
menyimpan `message_id` selama 10 menit di `channel.storage_dir`; kiriman kedua
dengan id yang sama dijawab:

```json
{"ok": true, "reply": "Pesan itu sudah dijawab sebelumnya.", "pending": false}
```

Aturannya:

- **Selalu teruskan `message_id`** dari platform. Tanpa id, kiriman ulang
  dianggap pesan baru.
- **Jangan menambahkan id buatan relay** yang berubah setiap kali (mis.
  timestamp): itu mematikan dedupe.
- Relay tetap harus membalas `200` ke platform meski SLiMS menjawab
  "sudah dijawab", supaya platform berhenti mencoba.

Batas yang perlu diketahui: dedupe menyimpan id, bukan isi. Dua pesan berbeda
dengan teks sama (pengguna benar-benar mengetik ulang) tetap dijawab dua kali —
itu perilaku yang diinginkan.

---

## 5. Umpan balik dan konteks

- **Umpan balik teks.** `channel.feedback_words` memetakan kata utuh ke
  `up`/`down`. Balasan `membantu` menandai jawaban terakhir pengirim itu, dan
  tidak menjalankan mesin. Relay tidak perlu melakukan apa pun; cukup teruskan
  teks apa adanya.
- **Konteks.** "yang kedua" dan "lihat lainnya" bekerja karena
  `ChannelStore` menyimpan `{ids, offset, total, q, sort}` per pengirim selama
  15 menit. Tidak ada PII, tidak ada id anggota. Relay tidak boleh menyimpan
  salinan percakapan sendiri untuk keperluan ini — hasilnya akan berbeda
  dengan yang diuji.

---

## 6. Yang **tidak** disediakan plugin

| Kebutuhan | Status | Alasan |
| --- | --- | --- |
| Mengirim balasan ke WhatsApp/Telegram | tidak | butuh kredensial platform dan antrean retry; lebih baik di relay yang bisa di-restart tanpa menyentuh SLiMS |
| Media (gambar, PDF, tombol interaktif) | tidak | `reply` berupa teks; tombol WhatsApp butuh template yang disetujui Meta, bukan sekadar teks |
| Broadcast/pengumuman massal | tidak | di luar cakupan chatbot; risiko pemblokiran nomor |
| Menyimpan percakapan penuh | tidak | log hanya menyimpan pertanyaan yang sudah dimasking, dan hanya bila `log.enabled` |

### Kenapa bukan di plugin

1. **Kredensial.** App Secret dan bot token adalah rahasia platform. Menaruhnya
   di `config/chatbot.php` berarti ikut ke backup SLiMS dan ke layar pengaturan
   staf.
2. **Siklus hidup.** Relay perlu restart, antrean, dan retry tanpa membuat
   PHP-FPM SLiMS menunggu. Mengirim pesan keluar secara sinkron dari
   `Webhook::dispatch()` akan menggandakan waktu respons.
3. **Uji.** Kontrak HTTP + token + HMAC sudah bisa diuji offline (lihat
   `SelfTest::continuation()`); klien HTTP platform tidak.

---

## 7. Menjalankan relay (contoh minimal)

Contoh ini sengaja kecil dan **tidak** produksi: tidak ada retry, antrean,
atau penyimpanan id.

```js
// relay.js — Node 18+
const SLIMS = 'https://perpustakaan.example.id/index.php?p=api/chatbot/v1/message';
const TOKEN = process.env.SLIMS_CHATBOT_TOKEN;

async function toSlims(message) {
  const res = await fetch(SLIMS, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Chatbot-Token': TOKEN },
    body: JSON.stringify({
      channel: 'telegram',
      from: String(message.chat.id),
      text: message.text || '',
      message_id: String(message.message_id),
    }),
  });

  return res.json();
}

// Dipanggil handler webhook Telegram setelah secret token diperiksa.
async function handleTelegram(message, send) {
  const answer = await toSlims(message);
  await send(message.chat.id, answer.reply || '');
}
```

Yang wajib ditambahkan sebelum dipakai sungguhan:

1. **Verifikasi** secret token Telegram / HMAC Meta sebelum meneruskan.
2. **Timeout** 15 detik ke SLiMS dan retry dengan backoff.
3. **Antrean** supaya webhook bisa membalas `200` dalam <5 detik.
4. **Log** kode error dari `answer.error.code`, bukan isi `reply`.

---

## 8. Uji sebelum menghubungkan nomor sungguhan

```bash
# 1. Mesin menjawab seperti yang akan dilihat pengguna kanal
php index.php chatbot:ask "pinjaman saya" --role=member --as=M001 --channel=whatsapp --locale=id

# 2. Endpoint menjawab dengan token yang benar (staging!)
curl -sS -X POST "https://staging.example.id/index.php?p=api/chatbot/v1/message" \
  -H "X-Chatbot-Token: $TOKEN" -H 'Content-Type: application/json' \
  -d '{"channel":"whatsapp","from":"628123456789","text":"jam buka","message_id":"test-1"}'

# 3. Kiriman ulang dengan id yang sama harus menjawab "sudah dijawab"
#    (jalankan perintah yang sama sekali lagi)

# 4. Tanda tangan salah harus 401
curl -sS -o /dev/null -w '%{http_code}\n' -X POST "https://staging.example.id/index.php?p=api/chatbot/v1/message" \
  -H "X-Chatbot-Token: $TOKEN" -H "X-Hub-Signature-256: sha256=deadbeef" \
  -H 'Content-Type: application/json' -d '{"channel":"whatsapp","from":"6281","text":"halo"}'
```

Poin 3 dan 4 menguji dua hal yang paling sering salah pasang: dedupe dan
tanda tangan.
