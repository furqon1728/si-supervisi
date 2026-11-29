# Instalasi dan hosting

## Instalasi baru

1. Buat database MySQL dari panel hosting.
2. Salin `includes/local_config.example.php` menjadi `includes/local_config.php`. Isi host, nama database, username, dan password dari panel hosting.
3. Untuk akses melalui hosting atau jaringan, buat token setup acak minimal 32 karakter, lalu isi `setup_token` di `includes/local_config.php`. Contoh membuat token dengan PHP CLI:

   ```sh
   php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
   ```

   Jangan gunakan contoh atau token yang sama di lebih dari satu instalasi. File `local_config.php` tidak boleh dimasukkan ke Git atau dibagikan. Token tidak diperlukan jika setup dibuka dari `localhost` pada komputer yang sama.

4. Pilih database tersebut di phpMyAdmin, lalu impor `database/si_supervisi.sql`. File ini membuat tabel, pengaturan awal, dan 35 indikator; file SQL tidak menyertakan akun maupun kata sandi admin.
5. Buka `public/setup-admin.php` melalui browser. Di `localhost`, buat admin tanpa token; dari hosting atau jaringan, masukkan token setup. Kata sandi harus minimal 12 karakter.
6. Setelah akun admin berhasil dibuat, kosongkan `setup_token` di `includes/local_config.php`. Setup otomatis terkunci setelah akun pertama ada.
7. Saat admin pertama kali masuk, aplikasi akan mengarahkan ke **Data Sekolah**. Simpan nama sekolah dan nama kepala sekolah untuk membuka fitur admin lainnya. Admin tetap dapat keluar atau mengubah kata sandi sebelum pengaturan ini lengkap.

**Peringatan:** Setup tanpa token hanya diizinkan untuk koneksi loopback (`localhost`, `127.0.0.1`, atau `::1`). Saat memakai mode ini, jangan membuka server development ke jaringan atau internet sebelum akun admin dibuat. Jika orang lain dapat mengakses halaman setup sebelum Anda, mereka dapat membuat akun admin pertama.

## Migrasi database

Untuk instalasi baru, impor hanya `database/si_supervisi.sql`. Jangan menjalankan file di `database/migrations/` sesudahnya karena skema utama sudah mencakup perubahan terbaru.

Folder migrasi tetap disimpan untuk menaikkan database instalasi lama. Migrasi tidak dijalankan otomatis oleh aplikasi dan hanya boleh diterapkan pada database yang belum memiliki perubahan tersebut. Untuk instalasi lama, jalankan `database/migrations/20261128_add_schedule_duration.sql` satu kali sebelum menggunakan kalender jadwal, lalu jalankan `database/migrations/20261128_clear_seeded_principal_name.sql` satu kali sebelum admin mengisi Data Sekolah. Migrasi kedua mengosongkan nama bawaan yang lama agar admin memasukkan nama kepala sekolah yang benar; jalur dan persetujuan tanda tangan yang sudah tersimpan tidak dihapus. Sebelum memakai versi aplikasi yang memiliki Riwayat Aktivitas, jalankan `database/migrations/20261129_add_audit_logs.sql` satu kali untuk membuat tabel log. Sebelum memakai notifikasi dalam aplikasi, jalankan `database/migrations/20261129_add_notifications.sql` satu kali untuk membuat tabel notifikasi. Untuk role Kepala Sekolah dan pembatasan akses Supervisor–Guru, jalankan `database/migrations/20261129_add_principal_assignments.sql` satu kali.

Setelah migrasi penugasan diterapkan, akun Administrator dapat membuat akun dengan role **Kepala Sekolah**. Kepala Sekolah menetapkan tepat satu penanggung jawab untuk setiap profil Guru melalui **Penugasan Supervisor**. Kepala Sekolah boleh menetapkan dirinya sendiri; akun tetap ber-role Kepala Sekolah dan hanya mendapat akses supervisi untuk Guru yang ditugaskan, bukan seluruh data supervisi sekolah. Profil lama maupun profil baru yang dibuat atau diimpor Supervisor tidak otomatis ditugaskan; sampai Kepala Sekolah menetapkan penanggung jawab, profil dan jadwalnya tidak muncul pada halaman Supervisor. Untuk pergantian penanggung jawab, periode penugasan lama harus berakhir sebelum periode baru dimulai. Impor CSV dan pengelolaan indikator global tetap khusus role Supervisor.

Untuk database hosting yang sudah berjalan, backup database terlebih dahulu. Terapkan migrasi yang diperlukan sebelum mengunggah/menjalankan kode aplikasi terkait; untuk versi ini, pastikan migrasi audit log, notifikasi, dan penugasan Kepala Sekolah sudah diterapkan. Instalasi baru cukup mengimpor `database/si_supervisi.sql`; seluruh tabel sudah termasuk.

## File privat

- Jangan bagikan `includes/local_config.php`; file ini berisi kredensial database.
- Jangan menyalin isi `storage/` ke repositori. Pertahankan `storage/.htaccess`; salin media atau dokumen privat hanya jika memang perlu dipindahkan secara aman.
- `includes/` dan `database/` dilindungi dari akses web langsung oleh `.htaccess`.

## Backup dan pemulihan manual

Admin dapat membuka **Backup Data** untuk mengunduh arsip `.tar.gz` yang berisi `database.sql`, manifest, dan seluruh berkas di `storage/`. File konfigurasi `includes/local_config.php` tidak disertakan. Server memerlukan ekstensi PHP Phar dan zlib serta ruang temporary yang cukup untuk membuat arsip. Arsip sementara dibuat di direktori temporary server lalu dihapus setelah dikirim; fitur ini tidak menyimpan salinan backup di web server.

Backup berisi data pribadi dan hash kata sandi. Simpan arsip di media privat yang aksesnya dibatasi, idealnya di lokasi terpisah dari server. Jangan meletakkannya di `public_html`, repositori, atau folder yang dapat diakses melalui web. Buat backup berkala dan sesekali uji pemulihannya pada lingkungan terpisah.

Untuk pemulihan:

1. Siapkan database MySQL/MariaDB kosong dengan charset `utf8mb4`. Jangan impor dump ke database aktif atau database yang sudah berisi tabel aplikasi.
2. Ekstrak arsip `.tar.gz`. Impor `database.sql` ke database kosong melalui phpMyAdmin atau klien MySQL.
3. Salin folder `storage/` dari arsip ke direktori aplikasi yang sesuai. Pertahankan `storage/.htaccess` dan pastikan web server memiliki izin baca/tulis yang diperlukan.
4. Konfigurasikan ulang `includes/local_config.php` agar menunjuk ke database tujuan. File tersebut tidak terdapat di dalam backup demi menjaga kredensial.
5. Gunakan versi kode yang sesuai dengan skema dalam backup. Jika backup berasal dari versi lama, tinjau dan jalankan migrasi yang memang belum tercakup setelah pemulihan.
6. Masuk ke aplikasi dan periksa data serta berkas media/dokumen sebelum mengalihkan pengguna ke lingkungan hasil pemulihan.

Fitur ini hanya membuat backup dan mencatat pembuatannya di Riwayat Aktivitas. Pemulihan dilakukan manual; tidak tersedia tombol web yang dapat menimpa database atau berkas.
