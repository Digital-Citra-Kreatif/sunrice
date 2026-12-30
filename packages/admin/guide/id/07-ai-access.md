# Akses AI

Asisten AI seperti Claude, ChatGPT, atau Cursor bisa bekerja di {panel} untuk Anda: menampilkan dan menyunting konten, mengisi field, mengunggah gambar, memeriksa SEO. Mereka terhubung dengan **token akses** yang Anda buat, dan bekerja **sebagai Anda**, dengan izin yang persis sama dengan Anda dan tidak lebih.

**Akses AI** ada di bawah Administrasi. Anda melihatnya jika peran Anda mencakup *Hubungkan agen AI*.

## Membuat token

1. Buka **Akses AI** dan klik **Token baru**.
2. Beri **Nama** sesuai asisten atau komputer yang memakainya (*Claude di laptop saya*), agar Anda tahu mana yang perlu dicabut nanti.
3. Centang **Hanya baca** jika asisten hanya boleh melihat, tidak mengubah apa pun.
4. Pilih kapan token **Kedaluwarsa**: dalam 30 hari, 90 hari (pilihan yang umum), satu tahun, atau **Tidak pernah**.
5. Klik **Buat token**.
6. **Salin** token saat itu juga: token hanya ditampilkan sekali. Siapa pun yang memegangnya bisa bekerja di panel sebagai Anda, jadi jaga seperti kata sandi.

Halaman lalu menunjukkan cara menghubungkan: perintah untuk **Claude Code**, dan pengaturan untuk **Claude Desktop, Cursor, VS Code … (konfigurasi JSON)**. Tempelkan token di tempat yang ditunjukkan.

## Apa yang bisa dilakukan asisten

- Hanya yang bisa Anda lakukan. Jika peran Anda tidak bisa menerbitkan, asisten Anda juga tidak.
- Dengan token hanya baca, hanya melihat, meskipun Anda administrator.
- Semua yang diubahnya dicatat di [log aktivitas](guide:panel/activity-log) atas nama Anda, ditandai **Agen AI** dengan nama tokennya.
- Asisten yang baik bertanya sebelum menghapus atau menerbitkan; tetap baca rencananya sebelum Anda menyetujui.

## Tidak ada yang dihapus permanen

Asisten tidak pernah menghapus apa pun secara permanen. Saat Anda memintanya menghapus sesuatu, asisten memindahkannya ke tempat sampah, tempat Anda bisa memulihkannya; menghapus permanen tetap keputusan Anda, di admin. Yang tidak punya tempat sampah (pengguna, peran, kiriman formulir) tidak bisa dihapusnya sama sekali, dan asisten tidak akan menjalankan perintah pemeliharaan yang membersihkan catatan, log, atau file lama.

## Perubahan kode dicadangkan

Sebelum asisten mengubah kode — template halaman, atau kode di pengaturan seperti skrip yang ditambahkan ke setiap halaman — asisten menyimpan salinan versi lama di `storage/app/ai-backups/` di server: satu folder per perubahan, dinamai menurut waktu, alat, dan kode pendek (`20261210-152233-cms_write_template-k3x9qa`). Asisten memberi tahu Anda nama foldernya. Untuk membatalkan perubahan, minta asisten memulihkan cadangan itu: versi lama dikembalikan, dan versi saat ini disalin dulu, jadi pembatalannya pun bisa dibatalkan. Cadangan tidak pernah dihapus otomatis.

## Memberikan file Anda ke asisten

File yang Anda lampirkan di aplikasi obrolan (Claude, ChatGPT …) tidak sampai ke {panel} dengan sendirinya. Minta asisten memasukkannya ke pustaka media, atau membacanya ("ini daftar harga kami, perbarui produknya"):

1. Asisten mengirimkan **tautan unggah**. Buka saat Anda masuk ke {panel} sebagai diri sendiri; tautan berlaku satu jam dan hanya untuk Anda.
2. Taruh file di halaman itu, atau klik **Pilih file**: berapa pun jumlahnya, jenis apa pun yang diterima pustaka media (foto, video, audio, PDF, Word, Excel, CSV …). Setiap file menampilkan progresnya.
3. Beri tahu asisten bahwa sudah selesai. Asisten menemukan file di folder baru **AI uploads** dengan tanggal dan jam, dan bisa membacanya: melihat foto, serta membaca teks, spreadsheet, dan dokumen Word (PDF jika server bisa membacanya).

Asisten yang berjalan di komputer Anda dengan terminal (Claude Code, Cursor) bisa mengunggah file sendiri; halaman Akses AI menampilkan perintahnya.

## Mencabut token

Daftar menampilkan setiap token, apakah hanya baca, kapan **Terakhir dipakai**, dan kapan **Kedaluwarsa**. Pilih **Cabut** di menu **⋯** sebuah token untuk menghentikannya seketika; asisten yang memakainya berhenti bekerja. Buat token baru jika masih diperlukan.

Token juga berhenti berfungsi jika:

- sudah kedaluwarsa;
- akun Anda dikunci, atau pengelola situs memakai **Keluarkan dari semua perangkat** atau **Cabut token AI** pada akun Anda;
- peran Anda tidak lagi mengizinkan panel atau akses AI.

> [!WARNING]
> Jika token mungkin telah disalin orang lain, segera cabut. Panel juga mengirim email kepada penerima peringatan keamanan saat token baru dibuat dan saat token dipakai dari alamat baru.

> [!TECHNICAL]
> Asisten terhubung ke endpoint MCP (`/mcp`). Token juga bisa dibuat di server dengan `php artisan sunrice:ai-token`. Lihat [AI access](docs:panel/ai).
