<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pesan Hotel & Akomodasi - BACT 2027</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
</head>

<body class="antialiased font-sans bg-[#F4F5F7] text-gray-800 min-h-screen flex flex-col">

    <!-- 1. NAVBAR (KONSISTEN DENGAN HALAMAN BOOKING TIKET) -->
    @include('partials.navbar')

    <!-- 2. KONTEN UTAMA - KATALOG KAMAR -->
    <main class="max-w-7xl mx-auto px-6 pt-32 pb-16 flex-grow w-full space-y-10">

        <!-- Header Seksi -->
        <div class="text-center max-w-3xl mx-auto space-y-3">
            <span class="text-xs font-extrabold text-[#E19404] uppercase tracking-widest">Akomodasi Resmi
                Simposium</span>
            <h1 class="text-3xl md:text-4xl font-black text-[#234661]">Pilihan Kamar Hotel De Djokja BACT 2027</h1>
            <p class="text-sm md:text-base text-gray-600 leading-relaxed">
                Nikmati kenyamanan menginap di venue utama simposium dengan harga khusus peserta. Pilih tipe kamar yang
                sesuai dengan preferensi Anda.
            </p>
        </div>

        <!-- Notifikasi Error jika ada -->
        @if(session('error'))
            <div
                class="max-w-3xl mx-auto bg-red-50 border border-red-200 text-red-700 px-4 py-3.5 rounded-xl text-sm font-medium shadow-sm text-center">
                {{ session('error') }}
            </div>
        @endif

        <!-- Notifikasi Success jika ada -->
        @if(session('success'))
            <div
                class="max-w-3xl mx-auto bg-green-50 border border-green-200 text-green-700 px-4 py-3.5 rounded-xl text-sm font-medium shadow-sm text-center">
                {{ session('success') }}
            </div>
        @endif

        <!-- Tautan kembali ke daftar reservasi (khusus peserta yang sudah login lengkap) -->
        @if(isset($status) && $status === 'ready')
            <div class="max-w-5xl mx-auto flex justify-start">
                <a href="{{ route('hotels.index') }}"
                    class="inline-flex items-center gap-1.5 text-sm font-bold text-[#234661] hover:text-[#E19404] transition">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M10 19l-7-7m0 0l7-7m-7 7h18"></path>
                    </svg>
                    Kembali ke Reservasi Saya
                </a>
            </div>
        @endif

        <!-- =========================================================
             A. KONDISI TAMU / GUEST (BELUM LOGIN)
             ========================================================= -->
        @if(isset($status) && $status === 'guest')
            <div class="max-w-3xl mx-auto bg-white rounded-2xl shadow-sm p-8 border border-gray-200 text-center">
                <h3 class="text-lg font-bold text-gray-800 mb-4">Pilih Kamar Hotel Anda</h3>
                <p class="text-gray-500 mb-6 text-sm">Anda harus login terlebih dahulu untuk melihat ketersediaan dan
                    memesan kamar hotel akomodasi.</p>
                <a href="{{ route('login') }}"
                    class="inline-block bg-[#E19404] hover:bg-orange-600 text-white font-bold py-3 px-8 rounded-xl transition shadow-md">
                    Login untuk Memesan Hotel
                </a>
            </div>

            <!-- =========================================================
                 B. KONDISI PROFIL BELUM LENGKAP
                 ========================================================= -->
        @elseif(isset($status) && $status === 'incomplete')
            <div class="max-w-3xl mx-auto bg-yellow-50 rounded-2xl shadow-sm p-8 border border-yellow-200 text-center">
                <h3 class="text-lg font-bold text-yellow-800 mb-2">Profil Belum Lengkap</h3>
                <p class="text-yellow-700 mb-6 text-sm">Mohon lengkapi NIK dan verifikasi email Anda terlebih dahulu pada
                    halaman profil sebelum memesan kamar hotel.</p>
                <a href="{{ route('profile.edit') }}"
                    class="inline-block bg-[#FFC32D] hover:bg-[#E19404] text-white font-bold py-3 px-8 rounded-xl transition shadow-md">
                    Lengapi Profil Sekarang
                </a>
            </div>

            <!-- =========================================================
                 C. SUDAH LOGIN: KATALOG KAMAR
                 ========================================================= -->
        @else
            <div class="grid grid-cols-1 md:grid-cols-2 gap-8 max-w-5xl mx-auto">
                @forelse($hotels as $hotel)
                    <div
                        class="bg-white rounded-3xl border border-gray-200 shadow-sm hover:shadow-xl transition duration-300 flex flex-col overflow-hidden group">

                        <!-- Foto Kamar (SLIDER) -->
                        @include('hotels.partials.gallery', [
                            'photos' => $hotel->photos,
                            'alt' => $hotel->room_type,
                            'heightClass' => 'h-64 sm:h-72',
                            'uid' => 'card-' . $hotel->id,
                        ])

                        <!-- Detail & Spesifikasi Kamar -->
                        <div class="p-7 flex flex-col flex-grow justify-between space-y-6">
                            <div class="space-y-4">
                                <div class="flex justify-between items-start gap-2">
                                    <h2 class="text-2xl font-black text-[#234661]">{{ $hotel->room_type }}</h2>
                                    <div class="text-right">
                                        <span class="text-xl font-black text-[#E19404]">Rp
                                            {{ number_format($hotel->price_per_night, 0, ',', '.') }}</span>
                                        <span class="block text-[11px] font-bold text-gray-400 uppercase">per malam</span>
                                    </div>
                                </div>

                                <!-- Deskripsi -->
                                <p class="text-sm text-gray-600 leading-relaxed">
                                    {{ $hotel->description ?: 'Kamar bernuansa nyaman dan elegan untuk mendukung kelancaran aktivitas Anda selama simposium berlangsung.' }}
                                </p>

                                <!-- Facilities Tag / Badge -->
                                @if($hotel->facilities)
                                    <div class="space-y-1.5 pt-2 border-t border-gray-100">
                                        <span class="text-[11px] font-bold uppercase text-gray-400 tracking-wider">Fasilitas
                                            Termasuk:</span>
                                        <div class="flex flex-wrap gap-1.5">
                                            @foreach(explode(',', $hotel->facilities) as $fac)
                                                <span
                                                    class="px-3 py-1 bg-[#FBE39D]/40 border border-[#E19404]/20 text-gray-800 text-xs font-bold rounded-lg">
                                                    {{ trim($fac) }}
                                                </span>
                                            @endforeach
                                        </div>
                                    </div>
                                @endif
                            </div>

                            <!-- Tombol Action -->
                            <div class="pt-4 border-t border-gray-100">
                                <a href="{{ route('hotels.book', $hotel->id) }}"
                                    class="block w-full text-center py-3.5 px-6 rounded-2xl bg-[#E19404] hover:bg-orange-600 text-white font-extrabold text-sm transition shadow-md hover:shadow-lg">
                                    Pesan Kamar Ini &rarr;
                                </a>
                            </div>
                        </div>

                    </div>
                @empty
                    <div
                        class="col-span-full bg-white rounded-3xl border border-gray-200 shadow-sm px-6 py-12 sm:px-12 sm:py-16 text-center">
                        <div class="max-w-xl mx-auto space-y-5">
                            <h2 class="text-lg sm:text-xl font-black text-[#234661]">Informasi Pemesanan Kamar Hotel</h2>
                            <p class="text-sm text-gray-500 leading-relaxed">
                                Pemesanan kamar hotel melalui website saat ini telah ditutup. Bagi peserta yang masih
                                ingin melakukan pemesanan kamar, silakan menghubungi Contact Person (CP) hotel berikut:
                            </p>
                            <div
                                class="inline-flex flex-col sm:flex-row items-center gap-2 sm:gap-3 bg-[#F4F5F7] border border-gray-200 rounded-2xl px-5 py-3.5">
                                <span class="text-sm font-bold text-gray-600">dr. Hastin</span>
                                <a href="tel:+6282147267027"
                                    class="inline-flex items-center gap-2 text-sm font-extrabold text-[#234661] hover:text-[#E19404] transition">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.129a11.042 11.042 0 005.516 5.516l1.129-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z">
                                        </path>
                                    </svg>
                                    +62 821-4726-7027
                                </a>
                            </div>
                            <p class="text-sm text-gray-500">Terima kasih atas perhatian dan kerja samanya.</p>
                        </div>
                    </div>
                @endforelse
            </div>
        @endif

    </main>

    <!-- 3. FOOTER (KONSISTEN DENGAN HALAMAN BOOKING) -->
    @include('partials.footer')

    <!-- 4. LIGHTBOX & PENGGERAK SLIDER FOTO -->
    @include('hotels.partials.lightbox')

</body>

</html>