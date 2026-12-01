# SI-SUPERVISI (FULL BUATAN COPILOT)

Aplikasi web untuk mengelola proses supervisi pendidikan di sekolah, mulai dari data guru dan pengajuan jadwal hingga pencatatan observasi dan laporan.

## Fitur utama

- **Admin:** membuat dan mengelola akun pengguna serta mengatur data sekolah. Akun tanpa tautan, data profil, atau aktivitas tercatat dapat dihapus permanen.
- **Riwayat aktivitas:** admin dapat menelusuri login berhasil dan perubahan penting pada akun, guru, jadwal, dokumen, observasi, indikator, serta data sekolah.
- **Notifikasi:** guru dan penanggung jawab supervisi mendapat notifikasi tersimpan untuk pengajuan/keputusan jadwal serta pengunggahan dan hasil telaah RPP; tersedia penanda belum dibaca dan riwayat notifikasi.
- **Backup data:** admin dapat mengunduh arsip database dan `storage/` untuk disimpan secara aman dan dipulihkan manual.
- **Impor guru:** supervisor dapat mengimpor hingga 500 profil dari CSV setelah pratinjau dan validasi; kolom username opsional dapat menautkan akun Guru aktif yang sudah dibuat admin.
- **Penautan akun massal:** supervisor dapat menautkan profil yang sudah terdaftar ke akun Guru aktif menggunakan pemetaan NIP dan username yang diperiksa sebelum disimpan.
- **Supervisor:** mengelola direktori guru, membuat atau meninjau jadwal, mengisi tiga tahap observasi, dan melihat laporan.
- **Kepala Sekolah:** menetapkan satu penanggung jawab untuk setiap Guru, melihat ringkasan sekolah, dan dapat menjadi Supervisor bagi Guru yang secara eksplisit ditugaskan kepadanya.
- **Guru:** melengkapi profil, mengajukan jadwal, mengunggah dokumen supervisi, serta melihat laporan miliknya.
- **Laporan:** melihat dan mencetak hasil supervisi dalam format PDF.
- **Pencarian daftar:** mencari akun dan guru dengan pencarian tertunda (*debounced search*) dan pagination.

## Teknologi

- PHP dengan PDO
- MySQL atau MariaDB
- Bootstrap
- Dompdf untuk pembuatan PDF

## Menjalankan secara lokal dengan XAMPP

1. Letakkan folder proyek di `htdocs`, misalnya `C:\xampp\htdocs\si-supervisi`.
2. Jalankan Apache dan MySQL dari XAMPP, lalu buat database kosong bernama `si_supervisi` (atau gunakan nama lain).
3. Salin `includes/local_config.example.php` menjadi `includes/local_config.php`, lalu isi kredensial database yang sesuai.
4. Di phpMyAdmin, pilih database tersebut dan impor `database/si_supervisi.sql`. SQL ini membuat tabel dan indikator awal, tetapi tidak membuat akun admin.
5. Buka `http://localhost/si-supervisi/public/setup-admin.php` untuk membuat akun admin pertama. Pada localhost token setup boleh dikosongkan.
6. Masuk sebagai admin, lalu lengkapi dan simpan nama sekolah serta nama kepala sekolah di **Data Sekolah**.

Jika direktori proyek atau nama database berbeda, sesuaikan URL dan konfigurasi pada `local_config.php`. `index.php` mengarahkan pengunjung ke halaman login.

## Hosting dan migrasi

Untuk instalasi hosting, konfigurasi token setup, migrasi database lama, dan perlindungan file privat, ikuti [HOSTING.md](./HOSTING.md). Untuk database baru, impor `database/si_supervisi.sql` saja; jangan impor ulang file itu ke database aktif sebagai cara memperbarui struktur. Database lama perlu menjalankan migrasi terkait sebelum menggunakan versi fitur yang memerlukannya, termasuk migrasi audit log, notifikasi, dan `database/migrations/20261129_add_principal_assignments.sql`.

Admin dapat membuat arsip `.tar.gz` melalui menu **Backup Data**. Arsip berisi `database.sql` dan semua isi `storage/`, tetapi tidak berisi `includes/local_config.php`. Simpan unduhan di lokasi privat yang terpisah dari web server. Pemulihan dilakukan manual ke database kosong; aplikasi tidak menyediakan restore otomatis.

Administrator dapat membuat akun Kepala Sekolah dari **Kelola Pengguna**. Kepala Sekolah mengelola penugasan dan dapat memilih akun sendiri sebagai penanggung jawab. Akun tersebut tetap berperan sebagai Kepala Sekolah, tetapi mendapat fitur supervisi hanya untuk Guru yang ditugaskan kepadanya; peran Kepala Sekolah tidak memberi akses ke seluruh data supervisi. Setiap Guru hanya memiliki satu penanggung jawab aktif dalam satu periode. Data lama dan profil baru yang dibuat atau diimpor Supervisor harus ditugaskan terlebih dahulu; sebelum ditugaskan, profil dan jadwalnya tidak muncul pada halaman Supervisor.

Supervisor dapat mengimpor profil guru melalui **Data Guru → Impor CSV Guru** menggunakan template yang disediakan. Fitur impor dan pengelolaan indikator global tetap khusus role Supervisor. File maksimal 2 MB dan 500 baris; seluruh data harus valid sebelum satu transaksi menyimpan semuanya. Kolom `username` opsional dapat digunakan jika admin sudah membuat akun Guru aktif: profil baru dan tautan akun disimpan sekaligus. Tanpa username yang diisi, impor hanya membuat profil guru dan tidak membuat akun login. Setelah impor, Kepala Sekolah menetapkan Supervisor sebelum profil dapat digunakan untuk proses supervisi.

Jika profil sudah terlanjur diimpor sebelum akun dibuat, setelah admin membuat akun Guru dan Kepala Sekolah menetapkan Supervisor, Supervisor yang ditugaskan dapat menautkannya melalui **Tautkan Akun Guru** dengan CSV berisi pasangan NIP dan username. Setiap pasangan harus cocok, belum tertaut, dan akun harus aktif; fitur menampilkan pratinjau sebelum satu transaksi menyimpan seluruh pemetaan. Akun atau kata sandi tidak dibuat oleh proses ini.

Notifikasi jadwal dan RPP disimpan di aplikasi dan dapat dibaca melalui menu **Notifikasi**. Pengajuan jadwal baru memberi tahu supervisor aktif; keputusan jadwal memberi tahu guru; unggahan RPP memberi tahu supervisor penanggung jawab; hasil telaah memberi tahu guru. Notifikasi berlaku untuk aktivitas sejak fitur dipasang dan tidak dikirim melalui email atau WhatsApp.

Untuk memulihkan, ekstrak arsip, impor `database.sql` ke database MySQL/MariaDB yang kosong, lalu salin folder `storage/` ke direktori aplikasi dengan izin akses yang sesuai. Konfigurasikan kembali `includes/local_config.php` untuk database tujuan. Jangan mengimpor dump ke database aktif yang sudah berisi tabel atau data. Langkah lebih rinci ada di [HOSTING.md](./HOSTING.md).

Setelah akun admin pertama berhasil dibuat, kosongkan `setup_token` di `includes/local_config.php`. Jangan memasukkan `local_config.php` atau isi `storage/` ke repositori.

Penghapusan akun permanen hanya tersedia untuk akun yang belum diubah setelah dibuat dan belum memiliki data profil atau referensi pada data guru, sekolah, jadwal, dokumen, observasi, maupun audit log. Akun yang memiliki riwayat sebaiknya dinonaktifkan. Riwayat Aktivitas mulai mencatat login dan perubahan setelah tabel audit dipasang; aktivitas sebelum pemasangan tidak dapat dipulihkan.

## Struktur direktori

| Direktori / file | Kegunaan |
| --- | --- |
| `public/` | Halaman web, aset CSS/JavaScript, dan endpoint media |
| `actions/` | Pemrosesan aksi/form aplikasi |
| `includes/` | Autentikasi, koneksi database, dan helper |
| `database/` | SQL instalasi baru dan migrasi |
| `storage/` | Berkas privat yang diunggah pengguna |
| `HOSTING.md` | Petunjuk setup dan deployment hosting |
