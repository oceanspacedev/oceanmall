# Ilustrasi OceanMall

[Galeri Figma](https://www.figma.com/design/hQ9HyTZvEaSnWMjQmjYcH0/Untitled?node-id=18-547) · [Komponen sumber](https://www.figma.com/design/hQ9HyTZvEaSnWMjQmjYcH0/Untitled?node-id=15-16) · [Contoh keranjang](https://www.figma.com/design/hQ9HyTZvEaSnWMjQmjYcH0/Untitled?node-id=18-743)

Sumber ilustrasi ada di folder `svg`. Rujuk berkas `.png` tanpa akhiran skala di aplikasi agar Metro memilih ukuran sesuai kepadatan layar.

## Pengenalan

Tiga ilustrasi di `components/onboarding.tsx` memakai kanvas 360 × 288 (5:4). Ekspor PNG pada ukuran 360 × 288, 720 × 576 (`@2x`) dan 1080 × 864 (`@3x`). Pertahankan ruang transparan di tepi kanvas agar posisi ilustrasi tetap sejajar ketika pengguna menggeser layar.

| Nama berkas | Judul layar |
| --- | --- |
| `intro-discover` | Temukan favoritmu |
| `intro-checkout` | Cek total belanja |
| `intro-delivery` | Pantau pesananmu |

## Layar kosong dan kendala koneksi

Delapan ilustrasi ini memakai kanvas 256 × 192 (4:3). Folder `png` memuat ukuran 160 × 120, 320 × 240 dan 480 × 360 untuk setiap ilustrasi.

| Nama berkas | Kapan digunakan | Lokasi |
| --- | --- | --- |
| `cart-empty` | Keranjang berhasil dimuat dan tidak berisi barang | `components/cart-body.tsx`, `app/checkout.tsx` |
| `search-empty` | Pencarian selesai tanpa hasil | `app/(tabs)/search.tsx` |
| `orders-empty` | Belum ada pesanan atau filter status tidak memiliki hasil | `app/orders.tsx` |
| `notifications-empty` | Daftar notifikasi kosong | `app/notifications.tsx` |
| `addresses-empty` | Belum ada alamat tersimpan | `app/addresses.tsx` |
| `catalog-empty` | Beranda, katalog, atau koleksi belum memiliki produk | `app/(tabs)/index.tsx`, `components/catalog-list.tsx`, `app/collection/[slug].tsx`, `components/product-grid.tsx` |
| `offline` | Data gagal dimuat saat perangkat luring | `components/empty-state.tsx` |
| `load-error` | Data gagal dimuat saat perangkat masih terhubung | `components/empty-state.tsx` |

## Contoh untuk EmptyState

Properti `illustration` menerima nama berkas tanpa ekstensi dari daftar `ILLUSTRATIONS` di `components/empty-state.tsx`.

```tsx
<EmptyState
	illustration="cart-empty"
	title="Wah, keranjangmu kosong"
	message="Yuk, isi dengan produk incaranmu dan nikmati promo hari ini."
	actionLabel="Mulai belanja"
	onAction={goShopping}
/>
```

`EmptyState` menampilkan ilustrasi transparan berukuran 160 × 120 dp. Gunakan `layout="tab"` pada tab dan `layout="content"` di dalam `ScrollView` atau `FlatList` yang sudah menangani gulir. Untuk bagian kecil di dalam halaman, `layout="compact"` memakai ukuran 112 × 84 dp. Pembaca layar membacakan judul dan pesan.

Saat data gagal dimuat, gunakan `tone="error"` tanpa `icon` atau `illustration`. `EmptyState` memilih `offline` atau `load-error` berdasarkan status koneksi dari `useNetwork()`. Pertahankan pesan dan tombol **Coba lagi** di layar.
