# Simulasi transfer di browser

Demo ini menjalankan dashboard Blade, API Laravel, dan PostgreSQL lokal dengan akun sintetis Alice Demo dan Bob Demo. Ikuti [Local Quickstart](../README.md#local-quickstart) untuk menyiapkan database demo dan membangun aset Vite.

1. Buka dashboard lokal, pilih **Sign in**, lalu masuk sebagai `alice@sentinelpay.io` dengan kata sandi yang disiapkan saat seeding.
2. Buka **Transfers** dan pilih **Send to Bob Demo**. Masukkan USD 10.00, lalu pilih **Review Transfer** dan **Confirm & Submit**.
3. Pilih **Retry Same Request** untuk mengirim ulang payload dengan kunci idempotensi yang sama.
4. Pilih **Try Changed Amount** untuk mengirim USD 1.00 dengan kunci yang sama dan melihat respons konflik.

## Hasil simulasi 16 Desember 2026

| Permintaan | Nominal | Respons API | Saldo Alice sesudah respons |
| --- | ---: | --- | ---: |
| Transfer pertama | USD 10.00 | HTTP 201, transaksi selesai | USD 9,990.00 |
| Retry dengan payload dan kunci yang sama | USD 10.00 | HTTP 201, ID transaksi yang sama | USD 9,990.00 |
| Nominal berbeda, kunci tetap sama | USD 1.00 | HTTP 409, `IDEMPOTENCY_CONFLICT` | USD 9,990.00 |

Query PostgreSQL menemukan satu transaksi `completed` dengan ID `01a27f2f-15ae-73c4-b4fe-478a83cb6cc4`, dua entri ledger, dan satu peristiwa outbox yang menunggu publikasi. Entri debit USD 10.00 menurunkan saldo Alice dari USD 10,000.00 ke USD 9,990.00. Entri kredit USD 10.00 menaikkan saldo Bob dari USD 5,000.00 ke USD 5,010.00.

Build Vite berhasil. Sebanyak 32 tes fitur lulus di database pengujian terpisah, meliputi autentikasi, pemilihan akun demo, transfer, dan pemulihan dependensi transfer.

[Dashboard sebelum transfer](images/browser-demo-overview.jpg) · [Review transfer USD 10.00 ke Bob Demo](images/browser-demo-review.jpg)

![Struk menampilkan HTTP 201 untuk transfer dan retry, HTTP 409 untuk nominal berbeda, serta saldo Alice setelah setiap respons](images/browser-demo-receipt.jpg)

## Alur backend

1. **Autentikasi dan otorisasi.** `POST /api/v1/auth/login` menerbitkan token Sanctum. Dashboard mengirimkannya sebagai bearer token. Middleware mengautentikasi token dan `TransactionController` memeriksa kepemilikan rekening pengirim. Klien antarlayanan memiliki jalur autentikasi HMAC tersendiri. [Rute API](../routes/api.php) · [Middleware autentikasi](../app/Http/Middleware/VerifyHmacSignature.php) · [Controller](../app/Http/Controllers/Api/TransactionController.php)
2. **Validasi dan idempotensi.** `POST /api/v1/transfers` menerima rekening pengirim, rekening penerima, nominal, mata uang, dan kunci idempotensi. `TransferService` menghitung fingerprint SHA-256 dari kedua rekening, nominal yang dinormalisasi, dan mata uang. PostgreSQL memberlakukan kunci unik. Cache mempercepat pencarian. Permintaan identik memperoleh ID transaksi semula, sedangkan payload berbeda dengan kunci yang sama memperoleh HTTP 409. [Validasi](../app/Http/Requests/TransferRequest.php) · [Layanan transfer](../app/Services/TransferService.php)
3. **Pencatatan atomik.** Untuk transfer baru, PostgreSQL mengunci kedua rekening dengan `SELECT … FOR UPDATE` dalam urutan UUID yang konsisten. Layanan memeriksa status rekening, kecocokan mata uang, dan kecukupan saldo. Perubahan kedua saldo, entri debit dan kredit, status transaksi `completed`, dan satu peristiwa notifikasi masuk ke commit database yang sama. Trigger PostgreSQL menolak perubahan dan penghapusan entri ledger. [Layanan transfer](../app/Services/TransferService.php) · [Migrasi ledger](../database/migrations/2024_01_01_000004_create_ledgers_table.php)
4. **Bukti di dashboard dan pengiriman notifikasi.** Dashboard membaca saldo pengirim melalui `GET /api/v1/accounts/{account}/balance` sebelum transfer pertama dan sesudah tiap respons. Publisher outbox mengambil peristiwa untuk dikirim ke antrean secara terpisah dan menjadwalkan percobaan ulang jika publikasi gagal. [Kode dashboard](../resources/js/sentinelpay.js) · [Publisher outbox](../app/Services/TransactionNotificationOutbox.php)
