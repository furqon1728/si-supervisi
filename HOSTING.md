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

Folder migrasi tetap disimpan untuk menaikkan database instalasi lama. Migrasi tidak dijalankan otomatis oleh aplikasi dan hanya boleh diterapkan pada database yang belum memiliki perubahan tersebut. Untuk instalasi lama, jalankan `database/migrations/20261128_add_schedule_duration.sql` satu kali sebelum menggunakan kalender jadwal, lalu jalankan `database/migrations/20261128_clear_seeded_principal_name.sql` satu kali sebelum admin mengisi Data Sekolah. Migrasi kedua mengosongkan nama bawaan yang lama agar admin memasukkan nama kepala sekolah yang benar; jalur dan persetujuan tanda tangan yang sudah tersimpan tidak dihapus.

## File privat

- Jangan bagikan `includes/local_config.php`; file ini berisi kredensial database.
- Jangan menyalin isi `storage/` ke repositori. Pertahankan `storage/.htaccess`; salin media atau dokumen privat hanya jika memang perlu dipindahkan secara aman.
- `includes/` dan `database/` dilindungi dari akses web langsung oleh `.htaccess`.
