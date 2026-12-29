# Media

**Media** di bilah samping adalah pustaka semua file yang dipakai situs: gambar, dokumen, video, dan audio. File yang diunggah sekali bisa dipakai di banyak tempat, dan field yang meminta gambar atau file memilihnya dari sini.

## Mencari file

- **Folder** tampil di atas daftar file. Klik folder untuk membukanya; jejak di atasnya kembali ke **Media (tingkat teratas)** atau folder induk.
- **Cari media** mencari di semua folder (*Cari di mana saja…*), berdasarkan judul dan nama file.
- Filter jenis menampilkan hanya **Gambar**, **Video**, **Audio**, atau **Dokumen**, atau **Semua jenis**.
- **Tempat sampah** menampilkan file di tempat sampah; **Kembali ke daftar** kembali ke pustaka.

## Mengunggah

Seret file dari komputer ke mana saja di halaman ini, atau klik **Unggah** dan pilih filenya. File masuk ke folder yang sedang Anda buka. Setiap file diunggah sendiri-sendiri, dengan kemajuannya; file yang tidak diizinkan (terlalu besar, atau jenis yang tidak diterima situs) disertai alasannya. **Bersihkan unggahan yang selesai** merapikan daftar.

> [!NOTE]
> Demi keamanan, panel menolak skrip, program, dan halaman web, serta gambar SVG yang bisa menjalankan kode, apa pun namanya. Percobaan seperti itu dicatat di log aktivitas.

Jika halaman menampilkan *File tidak bisa ditampilkan: tautan storage tidak ada*, unggahan tetap berjalan tetapi tautannya belum berfungsi sampai developer membereskan servernya. Beri tahu mereka.

## Detail file

Klik file untuk membuka detailnya:

- Pratinjau, **Jenis**, **Ukuran**, **Dimensi** (ukuran gambar), dan kapan **Diunggah**.
- **Judul** dan **Keterangan**.
- **Teks alternatif**: apa yang ditampilkan gambar, untuk orang yang tidak bisa melihatnya dan untuk mesin pencari. Isilah untuk setiap gambar yang bermakna.
- Di situs web dengan beberapa bahasa, teks alternatif dan keterangan punya satu tab per bahasa: tab bahasa utama (yang pertama) berisi milik file itu sendiri, dan setiap tab lain berisi yang dibaca pengunjung dalam bahasa itu; jika dibiarkan kosong, mereka mendapat milik bahasa utama.
- **Salin tautan** menyalin alamat file; **Buka** membukanya di tab baru.
- **Ganti file** mengunggah versi baru sebagai gantinya: semua yang memakai file itu langsung menampilkan versi baru, dan alamatnya tetap sama.
- **Dipakai oleh** menampilkan di mana file dipakai (entri, global…), beserta tautannya.

Klik **Simpan** setelah mengubah judul, keterangan, atau teks alternatif.

## Merapikan

- **Folder baru** membuat folder di dalam folder yang sedang dibuka. Menu sebuah folder berisi **Ganti nama** dan hapus; menghapus folder memindahkan isinya naik satu tingkat, jadi tidak ada file yang hilang.
- Pilih beberapa file (kotak centang di setiap file) untuk **Pindahkan ke folder** atau **Pindahkan ke tempat sampah** sekaligus.

## Tempat sampah dan menghapus

**Pindahkan ke tempat sampah** mengeluarkan file dari pustaka tanpa menghapusnya, dan membuatnya offline: tautannya tidak berfungsi lagi, di situs web juga, sampai file dipulihkan. Jika file sedang dipakai, panel bertanya dulu dan menyebutkan di mana: halaman yang memakainya akan menampilkan gambar rusak.

Di **Tempat sampah**, **Pulihkan** mengembalikan file seperti semula, dengan tautan yang sama, dan **Hapus permanen** menghapusnya; ini tidak bisa dibatalkan. Jika file masih dipakai, panel memperingatkan bahwa halaman yang memakainya akan menampilkan tautan rusak; jika tidak ada yang memakainya, panel hanya menyebutkan hal itu. Menghapus beberapa file sekaligus melewati file yang masih dipakai; buka masing-masing untuk melihat di mana dipakainya.

## Siapa boleh apa

Peran Anda yang menentukan: melihat pustaka, mengunggah, mengubah detail dan folder, serta tempat sampah adalah izin yang terpisah. Jika ada tombol yang tidak muncul, peran Anda tidak mencakupnya.

> [!TECHNICAL]
> Jenis file yang diizinkan, ukuran unggahan terbesar, dan ukuran gambar yang dibuat untuk setiap foto diatur di `config/sunrice-admin.php`. Lihat [Media](docs:panel/media).
