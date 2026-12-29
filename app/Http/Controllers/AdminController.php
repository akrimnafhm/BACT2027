<?php

namespace App\Http\Controllers;

use App\Models\HotelReservation;
use App\Models\HotelRoom;
use App\Models\SiteSetting;
use App\Models\Ticket;
use App\Models\TicketBooking;
use App\Models\User;
use App\Models\WaGroupLink;
use App\Services\DokuCancelService;
use App\Services\TicketNotificationService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminController extends Controller
{
    /**
     * Menampilkan halaman Ringkasan Dashboard.
     */
    public function dashboard()
    {
        // 1. Total Uang Masuk & Peserta Lunas (Card Atas)
        $paidBookings = TicketBooking::where('status', 'paid')->get();

        $totalRevenue = $paidBookings->sum('amount');
        $totalPaidParticipants = $paidBookings->count();
        $totalPendingBookings = TicketBooking::where('status', 'pending')->count();

        // Mode situs (normal / maintenance) untuk switch di dashboard.
        $siteMode = SiteSetting::value('site_mode', 'normal');

        // 2. Siapkan kategori tiket persis sesuai UI Dashboard
        $categories = [
            'Basic' => ['paid' => 0, 'revenue' => 0],
            'Advanced' => ['paid' => 0, 'revenue' => 0],
            'Basic - Advanced' => ['paid' => 0, 'revenue' => 0],
            'Online' => ['paid' => 0, 'revenue' => 0],
            'Workshop' => ['paid' => 0, 'revenue' => 0],
            'Advanced - Workshop' => ['paid' => 0, 'revenue' => 0],
            'Basic - Advanced + Workshop' => ['paid' => 0, 'revenue' => 0],
        ];

        // 3. Ambil semua data master tiket dari database
        $allTickets = Ticket::all();

        /**
         * 4. COCOKKAN LANGSUNG DARI KOLOM `ticket_category`
         * Kategori dinormalisasi (Advance -> Advanced, Basic-Advance -> Basic-Advanced,
         * termasuk varian legacy) agar selalu tercocokkan ke ejaan benar.
         */
        foreach ($paidBookings as $booking) {
            $ticket = $allTickets->firstWhere('id', $booking->ticket_id);
            if (! $ticket) {
                continue;
            }

            $category = WaGroupLink::normalizeCategory(trim($ticket->ticket_category));
            $amount = $booking->amount ?: ($ticket->price ?? 0);

            if ($category === 'Basic') {
                $categories['Basic']['paid'] += 1;
                $categories['Basic']['revenue'] += $amount;
            } elseif ($category === 'Advanced') {
                $categories['Advanced']['paid'] += 1;
                $categories['Advanced']['revenue'] += $amount;
            } elseif ($category === 'Basic-Advanced') {
                $categories['Basic - Advanced']['paid'] += 1;
                $categories['Basic - Advanced']['revenue'] += $amount;
            } elseif ($category === 'Online') {
                $categories['Online']['paid'] += 1;
                $categories['Online']['revenue'] += $amount;
            } elseif ($category === 'Workshop') {
                $categories['Workshop']['paid'] += 1;
                $categories['Workshop']['revenue'] += $amount;
            } elseif ($category === 'Advanced-Workshop') {
                $categories['Advanced - Workshop']['paid'] += 1;
                $categories['Advanced - Workshop']['revenue'] += $amount;
            } elseif ($category === 'Basic-Advanced + Workshop') {
                $categories['Basic - Advanced + Workshop']['paid'] += 1;
                $categories['Basic - Advanced + Workshop']['revenue'] += $amount;
            }
        }

        return view('admin.dashboard', compact(
            'totalRevenue',
            'totalPaidParticipants',
            'totalPendingBookings',
            'categories',
            'siteMode'
        ));
    }

    /**
     * Toggle mode situs: normal <-> maintenance.
     * Saat maintenance aktif, hanya halaman admin yang bisa diakses;
     * halaman publik menampilkan informasi maintenance.
     */
    public function toggleMaintenance(Request $request): RedirectResponse
    {
        $current = SiteSetting::value('site_mode', 'normal');
        $next = $current === 'maintenance' ? 'normal' : 'maintenance';

        SiteSetting::updateOrCreate(
            ['key' => 'site_mode'],
            ['value' => $next]
        );

        $message = $next === 'maintenance'
            ? 'Mode maintenance AKTIF. Website publik kini diblokir, hanya halaman admin yang dapat diakses.'
            : 'Mode maintenance dimatikan. Website kembali berjalan normal.';

        return back()->with('success', $message);
    }

    // ==========================================
    // 1. KELOLA KUOTA & HARGA (TIKET & HOTEL)
    // ==========================================

    /**
     * Menampilkan halaman Kelola Kuota & Harga (Tiket Simposium + Kamar Hotel).
     */
    public function tickets(): View
    {
        $tickets = Ticket::orderBy('created_at', 'desc')->get();
        $hotels = HotelRoom::oldest()->get();

        return view('admin.tickets', compact('tickets', 'hotels'));
    }

    /**
     * Menampilkan form tambah tiket baru.
     */
    public function createTicket(): View
    {
        return view('admin.tickets.create');
    }

    /**
     * Menyimpan data tiket baru ke database.
     */
    public function storeTicket(Request $request): RedirectResponse
    {
        $request->validate([
            'ticket_name' => 'required|string|max:100',
            'ticket_category' => 'required|string|in:Basic,Advanced,Basic-Advanced,Online,Workshop,Advanced-Workshop,Basic-Advanced + Workshop',
            'price' => 'required|numeric|min:0',
            'quota' => 'required|integer|min:1',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ], [
            'end_date.after_or_equal' => 'Tanggal berakhir tidak boleh lebih awal dari tanggal mulai.',
        ]);

        Ticket::create([
            'ticket_name' => $request->ticket_name,
            'ticket_category' => $request->ticket_category,
            'price' => $request->price,
            'quota' => $request->quota,
            'start_date' => $request->start_date ?: null,
            'end_date' => $request->end_date ?: null,
            'is_active' => true,
        ]);

        return redirect()->route('admin.tickets.index')
            ->with('success', 'Tiket baru berhasil ditambahkan!');
    }

    /**
     * Menampilkan form edit tiket.
     */
    public function editTicket(int $id): View
    {
        $ticket = Ticket::findOrFail($id);

        return view('admin.tickets.edit', compact('ticket'));
    }

    /**
     * Menyimpan perubahan data tiket ke database.
     */
    public function updateTicket(Request $request, int $id): RedirectResponse
    {
        $request->validate([
            'ticket_name' => 'required|string|max:100',
            'ticket_category' => 'required|string|in:Basic,Advanced,Basic-Advanced,Online,Workshop,Advanced-Workshop,Basic-Advanced + Workshop',
            'price' => 'required|numeric|min:0',
            // Kuota di sini adalah SELISIH (bisa negatif, mis. -2). Kosong = tidak berubah.
            'quota' => 'nullable|integer',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ], [
            'end_date.after_or_equal' => 'Tanggal berakhir tidak boleh lebih awal dari tanggal mulai.',
        ]);

        $ticket = Ticket::findOrFail($id);

        // Validasi penyesuaian kuota: hasil akhir tidak boleh negatif
        $quotaDelta = (int) $request->input('quota', 0);
        if ($ticket->quota + $quotaDelta < 0) {
            throw ValidationException::withMessages([
                'quota' => "Penyesuaian kuota tidak valid: {$ticket->quota} slot (".($quotaDelta > 0 ? '+' : '').$quotaDelta.') menghasilkan angka negatif.',
            ]);
        }

        $ticket->update([
            'ticket_name' => $request->ticket_name,
            'ticket_category' => $request->ticket_category,
            'price' => $request->price,
            'start_date' => $request->start_date ?: null,
            'end_date' => $request->end_date ?: null,
        ]);

        // Terapkan penyesuaian kuota secara atomik (aman dari pemesanan bersamaan)
        if ($quotaDelta > 0) {
            $ticket->increment('quota', $quotaDelta);
        } elseif ($quotaDelta < 0) {
            $ticket->decrement('quota', abs($quotaDelta));
        }

        return redirect()->route('admin.tickets.index')
            ->with('success', 'Data tiket berhasil diperbarui!');
    }

    /**
     * Menghapus tiket dari database.
     */
    public function destroyTicket(int $id): RedirectResponse
    {
        $ticket = Ticket::findOrFail($id);
        $ticket->delete();

        return redirect()->route('admin.tickets.index')
            ->with('success', 'Tiket berhasil dihapus!');
    }

    /**
     * Mengubah status ON/OFF tiket secara asynchronous (AJAX).
     */
    public function toggleTicketStatus(int $id): JsonResponse
    {
        $ticket = Ticket::findOrFail($id);
        $ticket->is_active = ! $ticket->is_active;
        $ticket->save();

        // Saat tiket dinonaktifkan, batalkan semua booking pending pada tiket ini
        // meskipun timer pembayaran masih panjang. Kuota dikembalikan agar tidak
        // terkunci oleh pesanan yang tidak bisa lagi dilanjutkan.
        if (! $ticket->is_active) {
            $this->cancelPendingBookingsForTicket($ticket);
        }

        return response()->json([
            'success' => true,
            'is_active' => $ticket->is_active,
            'message' => 'Status tiket berhasil diperbarui!',
        ]);
    }

    /**
     * Batalkan semua booking berstatus pending pada sebuah tiket yang dinonaktifkan.
     * Kuota tiket dikembalikan (+1 per booking) dan catatan alasan disimpan.
     */
    private function cancelPendingBookingsForTicket(Ticket $ticket): void
    {
        $bookings = TicketBooking::where('ticket_id', $ticket->id)
            ->where('status', 'pending')
            ->get();

        foreach ($bookings as $booking) {
            $noteLine = now()->format('d M Y H:i').' — Dibatalkan otomatis oleh sistem (tiket dinonaktifkan oleh admin)';
            $booking->notes = trim(($booking->notes ? $booking->notes."\n" : '').$noteLine);
            $booking->notes_updated_at = now();
            $booking->cancelled_at = now();
            $booking->status = 'cancelled';
            $booking->save();

            $this->cancelDokuOrderBestEffort(
                $booking,
                'Booking tiket dibatalkan otomatis karena tiket dinonaktifkan admin',
                'Ticket admin bulk cancel: hasil DOKU Cancel Order (best-effort)'
            );
        }

        if ($bookings->isNotEmpty()) {
            $ticket->increment('quota', $bookings->count());
        }
    }

    /**
     * Best-effort membatalkan order DOKU untuk booking tiket yang sudah dibatalkan lokal.
     * Tidak pernah menggagalkan pembatalan lokal; hasilnya hanya dicatat di log.
     */
    private function cancelDokuOrderBestEffort(TicketBooking $booking, string $note, string $logMessage): void
    {
        if (! $booking->invoice_number) {
            return;
        }

        $result = app(DokuCancelService::class)->cancelInvoiceBestEffort(
            $booking->invoice_number,
            null,
            $note
        );

        Log::info($logMessage, [
            'booking_id' => $booking->id,
            'invoice_number' => $booking->invoice_number,
            'attempted' => $result['attempted'],
            'success' => $result['success'],
            'reason' => $result['reason'],
            'confirmed' => $result['confirmed'],
            'http_status' => $result['http_status'],
        ]);
    }

    // ==========================================
    // 1B. GURUP WHATSAPP PESERTA (LINK PER JENIS TIKET)
    // ==========================================

    /**
     * Halaman pengaturan link grup WA per kategori tiket.
     */
    public function groupLinks(): View
    {
        $categories = collect(WaGroupLink::allCategories());
        $links = WaGroupLink::pluck('wa_group_link', 'ticket_category');

        $groups = [];
        foreach ($categories as $category) {
            $normalized = WaGroupLink::normalizeCategory($category);

            $groups[$normalized] = [
                'category' => $normalized,
                'name' => $normalized,
                'link' => $links[$normalized] ?? null,
            ];
        }

        return view('admin.groups', ['groups' => collect($groups)->values()]);
    }

    /**
     * Simpan link grup WA untuk semua kategori sekaligus.
     */
    public function updateGroupLinks(Request $request): RedirectResponse
    {
        $request->validate([
            'links' => 'required|array',
            'links.*' => 'nullable|string|max:500',
        ]);

        $updated = 0;
        foreach ($request->input('links', []) as $category => $link) {
            $category = WaGroupLink::normalizeCategory($category);
            $link = trim($link) ?: null;

            WaGroupLink::updateOrCreate(
                ['ticket_category' => $category],
                ['wa_group_link' => $link]
            );
            $updated++;
        }

        return back()->with('success', "Link grup WhatsApp untuk {$updated} kategori tiket berhasil disimpan!");
    }

    // ==========================================
    // 2. CRUD KAMAR HOTEL (DI DALAM KUOTA & HARGA)
    // ==========================================

    /**
     * Simpan Tipe Kamar Baru (Multiple Photos)
     */
    public function storeHotel(Request $request): RedirectResponse
    {
        if ($reject = $this->rejectOversizedUploads($request, 'photos')) {
            return $reject;
        }

        $request->validate([
            'room_type' => 'required|string|max:255',
            'price_per_night' => 'required|numeric|min:0',
            'quota' => 'required|integer|min:0',
            'description' => 'nullable|string',
            'photos' => 'required|array|max:5', // Maksimal 5 foto
            'photos.*' => 'image|mimes:jpeg,png,jpg,webp|max:2048',
        ], [
            'photos.max' => 'Maksimal 5 foto kamar yang dapat diunggah.',
            'photos.*.max' => 'Ukuran foto kamar melebihi batas maksimal 2 MB.',
        ]);

        $photoPaths = [];
        if ($request->hasFile('photos')) {
            foreach ($request->file('photos') as $photo) {
                $photoPaths[] = $photo->store('hotels', 'public');
            }
        }

        HotelRoom::create([
            'room_type' => $request->input('room_type'),
            'price_per_night' => $request->input('price_per_night'),
            'quota' => $request->input('quota'),
            'description' => $request->input('description'),
            'photos' => $photoPaths,
            'is_active' => true,
        ]);

        return redirect()->route('admin.tickets.index')
            ->with('success', 'Tipe kamar baru berhasil ditambahkan!');
    }

    /**
     * Update Data Kamar Hotel (Multiple Photos)
     */
    public function updateHotel(Request $request, int $id): RedirectResponse
    {
        if ($reject = $this->rejectOversizedUploads($request, 'photos')) {
            return $reject;
        }

        $request->validate([
            'room_type' => 'required|string|max:255',
            'price_per_night' => 'required|numeric|min:0',
            // Kuota di sini adalah SELISIH (bisa negatif, mis. -2). Kosong = tidak berubah.
            'quota' => 'nullable|integer',
            'description' => 'nullable|string',
            'photos' => 'nullable|array|max:5',
            'photos.*' => 'image|mimes:jpeg,png,jpg,webp|max:2048',
            'removed_photos' => 'nullable|array',
            'removed_photos.*' => 'string',
        ], [
            'photos.max' => 'Maksimal 5 foto kamar yang dapat diunggah.',
            'photos.*.max' => 'Ukuran foto kamar melebihi batas maksimal 2 MB.',
        ]);

        $hotel = HotelRoom::findOrFail($id);

        // 0. Validasi penyesuaian kuota: hasil akhir tidak boleh negatif
        $quotaDelta = (int) $request->input('quota', 0);
        if ($hotel->quota + $quotaDelta < 0) {
            throw ValidationException::withMessages([
                'quota' => "Penyesuaian kuota tidak valid: {$hotel->quota} kamar (".($quotaDelta > 0 ? '+' : '').$quotaDelta.') menghasilkan angka negatif.',
            ]);
        }

        // 1. Proses penghapusan foto lama yang dipilih admin (per foto)
        $currentPhotos = is_array($hotel->photos) ? $hotel->photos : [];
        $removedPhotos = array_map('strval', (array) $request->input('removed_photos', []));

        foreach ($removedPhotos as $removedPhoto) {
            // Hanya path milik kamar ini yang boleh dihapus
            if (in_array($removedPhoto, $currentPhotos, true) && Storage::disk('public')->exists($removedPhoto)) {
                Storage::disk('public')->delete($removedPhoto);
            }
        }
        $remainingPhotos = array_values(array_diff($currentPhotos, $removedPhotos));

        // 2. Simpan foto baru yang diunggah (ditambahkan, bukan menggantikan semua)
        $newPhotoPaths = [];
        if ($request->hasFile('photos')) {
            foreach ($request->file('photos') as $photo) {
                $newPhotoPaths[] = $photo->store('hotels', 'public');
            }
        }

        // 3. Total gabungan foto lama (yang tersisa) + baru tetap maksimal 5
        if ((count($remainingPhotos) + count($newPhotoPaths)) > 5) {
            foreach ($newPhotoPaths as $path) {
                if (Storage::disk('public')->exists($path)) {
                    Storage::disk('public')->delete($path);
                }
            }

            throw ValidationException::withMessages([
                'photos' => 'Total foto kamar maksimal 5 (gabungan foto lama yang tersisa dan foto baru).',
            ]);
        }

        $data = [
            'room_type' => $request->input('room_type'),
            'price_per_night' => $request->input('price_per_night'),
            'description' => $request->input('description'),
        ];

        // Simpan hanya bila ada perubahan pada koleksi foto
        if (! empty($newPhotoPaths) || count($remainingPhotos) !== count($currentPhotos)) {
            $data['photos'] = array_values(array_merge($remainingPhotos, $newPhotoPaths));
        }

        $hotel->update($data);

        // Terapkan penyesuaian kuota secara atomik (aman dari pemesanan bersamaan)
        if ($quotaDelta > 0) {
            $hotel->increment('quota', $quotaDelta);
        } elseif ($quotaDelta < 0) {
            $hotel->decrement('quota', abs($quotaDelta));
        }

        return redirect()->route('admin.tickets.index')
            ->with('success', 'Data kamar hotel berhasil diperbarui!');
    }

    /**
     * Hapus Tipe Kamar Hotel (Beserta Semua Fotonya)
     */
    public function destroyHotel(int $id): RedirectResponse
    {
        $hotel = HotelRoom::findOrFail($id);

        if (is_array($hotel->photos)) {
            foreach ($hotel->photos as $photo) {
                if (Storage::disk('public')->exists($photo)) {
                    Storage::disk('public')->delete($photo);
                }
            }
        }

        $hotel->delete();

        return redirect()->route('admin.tickets.index')
            ->with('success', 'Tipe kamar dan fotonya berhasil dihapus!');
    }

    /**
     * Mengubah status ON/OFF kamar hotel secara asynchronous (AJAX).
     */
    public function toggleHotelStatus(int $id): JsonResponse
    {
        $hotel = HotelRoom::findOrFail($id);
        $hotel->is_active = ! $hotel->is_active;
        $hotel->save();

        // Saat kamar dinonaktifkan, batalkan semua reservasi pending pada kamar ini
        // meskipun timer pembayaran masih panjang. Kuota dikembalikan sesuai jumlah
        // kamar yang dipesan agar tidak terkunci oleh reservasi yang tak bisa dilanjutkan.
        if (! $hotel->is_active) {
            $this->cancelPendingReservationsForRoom($hotel);
        }

        return response()->json([
            'success' => true,
            'is_active' => $hotel->is_active,
            'message' => 'Status kamar hotel berhasil diperbarui!',
        ]);
    }

    /**
     * Batalkan semua reservasi berstatus pending pada sebuah kamar yang dinonaktifkan.
     * Kuota kamar dikembalikan sesuai jumlah kamar yang dipesan (quantity).
     */
    private function cancelPendingReservationsForRoom(HotelRoom $hotel): void
    {
        $reservations = HotelReservation::where('hotel_room_id', $hotel->id)
            ->where('status', 'pending')
            ->get();

        $quotaToReturn = 0;
        foreach ($reservations as $reservation) {
            $quotaToReturn += max(1, (int) $reservation->quantity);
            $reservation->cancelled_at = now();
            $reservation->status = 'cancelled';
            $reservation->save();
        }

        if ($quotaToReturn > 0) {
            $hotel->increment('quota', $quotaToReturn);
        }
    }

    // ==========================================
    // 3. KELOLA TIKET PESERTA SIMPOSIUM
    // ==========================================

    /**
     * HALAMAN TIKET PESERTA (2 TAB: Data Peserta [lunas] & Data All [semua status])
     */
    public function participants(Request $request)
    {
        $tab = $request->input('tab', 'peserta'); // 'peserta' = hanya lunas/fix, 'all' = semua status

        $search = $request->input('search');
        $categories = $request->input('categories', []) ?: [];
        $wave = $request->input('wave');
        $status = $request->input('status');
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');

        $query = TicketBooking::with(['ticket', 'user'])->latest();

        if (! empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('full_name', 'like', "%{$search}%")
                    ->orWhere('name_with_title', 'like', "%{$search}%")
                    ->orWhere('gmail_account', 'like', "%{$search}%")
                    ->orWhere('whatsapp_number', 'like', "%{$search}%")
                    ->orWhere('nik', 'like', "%{$search}%")
                    ->orWhere('institution_name', 'like', "%{$search}%");
            });
        }

        // Filter kategori MULTIPLE (boleh pilih lebih dari satu)
        if (! empty($categories)) {
            $query->whereHas('ticket', function ($q) use ($categories) {
                $q->whereIn('ticket_category', $categories);
            });
        }

        if (! empty($wave)) {
            $query->whereHas('ticket', function ($q) use ($wave) {
                $q->where('ticket_name', 'like', "%{$wave}%");
            });
        }

        // Filter rentang tanggal pembayaran (paid_at)
        if (! empty($dateFrom)) {
            $query->whereDate('paid_at', '>=', $dateFrom);
        }
        if (! empty($dateTo)) {
            $query->whereDate('paid_at', '<=', $dateTo);
        }

        if ($tab === 'peserta') {
            // Tab Data Peserta: hanya peserta yang sudah lunas / fix
            $query->where('status', 'paid');
        } elseif (! empty($status)) {
            // Tab Data All: status bisa lunas / tertunda / dibatalkan
            $query->where('status', $status);
        }

        $participants = $query->paginate(50)->withQueryString();

        // Hitung badge tiap tab
        $paidCount = TicketBooking::where('status', 'paid')->count();
        $allCount = TicketBooking::count();

        $waves = Ticket::select('ticket_name')->distinct()->pluck('ticket_name');
        $allTickets = Ticket::all();

        // Daftar grup WA yang terdaftar (untuk dropdown screening di tab Data Peserta)
        $waGroups = collect(WaGroupLink::allCategories());

        return view('admin.participants', compact(
            'participants', 'waves', 'allTickets', 'waGroups',
            'search', 'categories', 'wave', 'status', 'tab',
            'dateFrom', 'dateTo',
            'paidCount', 'allCount'
        ));
    }

    /**
     * EXPORT EXCEL (.CSV) KOMA STANDAR & BERSIH DARI SIMBOL ANEH
     * Mengikuti tab aktif & semua filter yang sedang dipakai.
     */
    public function exportParticipants(Request $request)
    {
        $tab = $request->input('tab', 'peserta');
        $search = $request->input('search');
        $categories = $request->input('categories', []) ?: [];
        $wave = $request->input('wave');
        $status = $request->input('status');
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');

        $query = TicketBooking::with(['ticket', 'user'])->oldest();

        if (! empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('full_name', 'like', "%{$search}%")
                    ->orWhere('name_with_title', 'like', "%{$search}%")
                    ->orWhere('gmail_account', 'like', "%{$search}%")
                    ->orWhere('whatsapp_number', 'like', "%{$search}%")
                    ->orWhere('nik', 'like', "%{$search}%")
                    ->orWhere('institution_name', 'like', "%{$search}%");
            });
        }

        if (! empty($categories)) {
            $query->whereHas('ticket', function ($q) use ($categories) {
                $q->whereIn('ticket_category', $categories);
            });
        }

        if (! empty($wave)) {
            $query->whereHas('ticket', function ($q) use ($wave) {
                $q->where('ticket_name', 'like', "%{$wave}%");
            });
        }

        if (! empty($dateFrom)) {
            $query->whereDate('paid_at', '>=', $dateFrom);
        }
        if (! empty($dateTo)) {
            $query->whereDate('paid_at', '<=', $dateTo);
        }

        if ($tab === 'peserta') {
            $query->where('status', 'paid');
        } elseif (! empty($status)) {
            $query->where('status', $status);
        }

        $bookings = $query->get();
        $fileName = ($tab === 'all' ? 'Data-All-Peserta-BACT2027' : 'Data-Peserta-BACT2027').'-'.date('Y-m-d-His').'.csv';

        $headers = [
            'Content-type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=$fileName",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        $callback = function () use ($bookings) {
            $file = fopen('php://output', 'w');

            fwrite($file, "\xEF\xBB\xBF");

            fputcsv($file, [
                'ID Pesanan',
                'Gelombang Tiket',
                'Kategori Tiket',
                'Sumber',
                'Nama Lengkap (KTP)',
                'Nama Sertifikat & Gelar',
                'Email (Gmail)',
                'No WhatsApp',
                'NIK',
                'Nominal Bayar',
                'Status Pembayaran',
                'Nama Instansi / RS',
                'Kota Instansi',
                'Provinsi Instansi',
                'Profesi Medis',
                'Email Plataran Sehat',
                'Catatan',
                'Tanggal Dibeli',
                'Tanggal Dibayar',
                'Status Grup WA',
            ], ',');

            foreach ($bookings as $row) {
                $statusLabel = match ($row->status) {
                    'paid' => 'LUNAS',
                    'pending' => 'PENDING',
                    'cancelled' => 'DIBATALKAN',
                    'deleted' => 'DIHAPUS',
                    default => strtoupper($row->status ?? ''),
                };

                fputcsv($file, [
                    $row->id,
                    $row->ticket->ticket_name ?? 'Tiket BACT',
                    $row->ticket->ticket_category ?? 'Umum',
                    $row->source === 'manual' ? 'Manual' : 'Website',
                    $row->full_name,
                    $row->name_with_title ?: $row->full_name,
                    $row->gmail_account,
                    "'".$row->whatsapp_number,
                    "'".$row->nik,
                    $row->amount,
                    $statusLabel,
                    $row->institution_name,
                    $row->institution_city,
                    $row->institution_province,
                    $row->profession,
                    $row->plataran_sehat_email,
                    str_replace(["\r", "\n"], ' ', $row->notes ?? ''),
                    $row->created_at ? $row->created_at->format('Y-m-d H:i:s') : '-',
                    $row->paid_at ? $row->paid_at->format('Y-m-d H:i:s') : '',
                    $row->user && $row->user->hasJoinedWaGroup(WaGroupLink::normalizeCategory((string) $row->ticket_category))
                        ? 'Sudah Join'
                        : 'Belum Join',
                ], ',');
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * UPDATE STATUS & DATA PESERTA (AKSI EDIT DI TAB DATA ALL)
     */
    public function updateParticipantStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:paid,pending,cancelled',
            'full_name' => 'required|string|max:255',
            'name_with_title' => 'required|string|max:255',
            'gmail_account' => 'required|email|max:255',
            'plataran_sehat_email' => 'required|email|max:255',
            'whatsapp_number' => 'required|string|max:25',
            'nik' => 'required|string|max:20',
            'profession' => 'required|string|max:100',
            'institution_name' => 'required|string|max:255',
            'institution_province' => 'required|string|max:255',
            'institution_city' => 'required|string|max:255',
            'notes' => 'nullable|string|max:5000',
        ]);

        $booking = TicketBooking::findOrFail($id);
        $oldStatus = $booking->status;

        $booking->status = $request->status;
        $booking->full_name = $request->full_name;
        $booking->name_with_title = $request->name_with_title;
        $booking->gmail_account = $request->gmail_account;
        $booking->plataran_sehat_email = $request->plataran_sehat_email;
        $booking->whatsapp_number = $request->whatsapp_number;
        $booking->nik = $request->nik;
        $booking->profession = $request->profession;
        $booking->institution_name = $request->institution_name;
        $booking->institution_province = $request->institution_province;
        $booking->institution_city = $request->institution_city;
        $booking->institution_district = $request->institution_district ?? null;

        // Catatan & waktu perubahan
        $booking->notes = trim($request->input('notes') ?? '') ?: null;
        $booking->notes_updated_at = now();

        // Tangani kuota saat status berpindah ke/ dari 'cancelled'
        $ticket = Ticket::find($booking->ticket_id);
        if ($booking->status === 'cancelled' && $oldStatus !== 'cancelled' && $ticket) {
            // Kembalikan kuota hanya 1x saat pertama kali dibatalkan
            $ticket->increment('quota');
            $booking->cancelled_at = now();
        } elseif ($booking->status !== 'cancelled' && $oldStatus === 'cancelled' && $ticket) {
            // Batalkan pengembalian kuota bila diaktifkan kembali
            if ($ticket->quota > 0) {
                $ticket->decrement('quota');
            }
            $booking->cancelled_at = null;
        }

        $booking->save();

        if ($oldStatus !== 'cancelled' && $booking->status === 'cancelled') {
            $this->cancelDokuOrderBestEffort(
                $booking,
                'Booking tiket dibatalkan oleh panitia',
                'Ticket admin cancel: hasil DOKU Cancel Order (best-effort)'
            );
        }

        // Invariant: peserta manual hanya boleh LUNAS setelah memiliki tanda konfirmasi.
        // (Jalur resmi: tombol Konfirmasi; jalur edit ini sekadar menjaga konsistensi.)
        if ($booking->source === 'manual' && $booking->status === 'paid' && ! $booking->confirmed_at) {
            $booking->update(['confirmed_at' => now()]);
        }

        // Catat waktu pembayaran bila status diubah menjadi LUNAS (data lama dikosongkan).
        if ($booking->status === 'paid' && ! $booking->paid_at) {
            $booking->update(['paid_at' => now()]);
        }

        // Kirim notifikasi WA & Email jika status diubah menjadi LUNAS
        if ($booking->status === 'paid') {
            app(TicketNotificationService::class)->sendTicketPaid($booking);
        }

        return back()->with('success', 'Data dan status peserta berhasil diperbarui!');
    }

    /**
     * HAPUS (SOFT DELETE) DATA PESERTA — berlaku dari tab Data All maupun Data Peserta.
     * Record tidak dihapus permanen: status berubah menjadi 'deleted' sehingga tetap
     * tampil di Data All (badge Dihapus) namun tidak lagi tampil di Data Peserta.
     * Alasan penghapusan wajib diisi dan dicatat ke kolom catatan.
     */
    public function destroyBooking(Request $request, int $id): RedirectResponse
    {
        $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        $booking = TicketBooking::findOrFail($id);

        if ($booking->status === 'deleted') {
            return back()->with('error', 'Data peserta "'.($booking->name_with_title ?: $booking->full_name).'" sudah berstatus dihapus.');
        }

        $oldStatus = $booking->status;

        // Peserta yang sedang mengunci kuota (pending / paid) dibatalkan → kuota dikembalikan.
        // Booking yang sudah 'cancelled' sudah mengembalikan kuotanya lebih dulu → tidak diubah lagi.
        if (in_array($oldStatus, ['pending', 'paid'], true) && $booking->ticket_id) {
            Ticket::where('id', $booking->ticket_id)->increment('quota');
        }

        $noteLine = now()->format('d M Y H:i').' — Dihapus oleh admin: '.trim($request->reason);
        $booking->notes = trim(($booking->notes ? $booking->notes."\n" : '').$noteLine);
        $booking->notes_updated_at = now();
        $booking->status = 'deleted';
        $booking->deleted_at = now();
        $booking->save();

        return back()->with('success', 'Data peserta "'.($booking->name_with_title ?: $booking->full_name).'" berhasil dihapus dan ditandai status Dihapus.');
    }

    /**
     * KEMBALIKAN PESERTA YANG DIHAPUS.
     * Mengubah status 'deleted' kembali menjadi 'pending' (TERTUNDA) sehingga
     * admin dapat melakukan konfirmasi ulang. Kuota tiket di-reserve ulang
     * secara atomik; jika kuota sudah habis, restore ditolak.
     */
    public function restoreParticipant(int $id): RedirectResponse
    {
        $booking = TicketBooking::findOrFail($id);

        if ($booking->status !== 'deleted') {
            return back()->with('error', 'Data peserta "'.($booking->name_with_title ?: $booking->full_name).'" tidak berstatus Dihapus, tidak dapat dikembalikan.');
        }

        $participantName = $booking->name_with_title ?: $booking->full_name;

        try {
            DB::transaction(function () use ($booking) {
                $reserved = Ticket::where('id', $booking->ticket_id)
                    ->where('quota', '>', 0)
                    ->decrement('quota');

                if ($reserved === 0) {
                    throw new \RuntimeException('kuota_habis');
                }

                $booking->status = 'pending';
                $booking->deleted_at = null;
                $booking->confirmed_at = null;
                $booking->paid_at = null;
                $booking->cancelled_at = null;
                // Mulai ulang jendela pembayaran 24 jam agar tidak langsung dibatalkan otomatis
                // oleh cron bookings:cancel-expired karena created_at yang lama.
                $booking->created_at = now();

                $noteLine = now()->format('d M Y H:i').' — Dikembalikan oleh admin (dari status Dihapus).';
                $booking->notes = trim(($booking->notes ? $booking->notes."\n" : '').$noteLine);
                $booking->notes_updated_at = now();
                $booking->save();
            });
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'kuota_habis') {
                return back()->with('error', 'Tidak dapat mengembalikan peserta "'.$participantName.'": kuota tiket sudah habis.');
            }
            throw $e;
        }

        return back()->with('success', 'Peserta "'.$participantName.'" berhasil dikembalikan ke status TERTUNDA (pending). Silakan lakukan konfirmasi ulang.');
    }

    /**
     * KONFIRMASI PESERTA MANUAL.
     * Hanya berlaku untuk data yang ditambahkan manual (source = 'manual') dan
     * belum dikonfirmasi. Setelah dikonfirmasi, status menjadi LUNAS sehingga
     * tercatat di tab Data Peserta — setara dengan mekanisme 'lunas' peserta website.
     */
    public function confirmParticipant(int $id): RedirectResponse
    {
        $booking = TicketBooking::findOrFail($id);

        if ($booking->source !== 'manual') {
            return back()->with('error', 'Konfirmasi hanya berlaku untuk peserta yang ditambahkan secara manual.');
        }

        if ($booking->confirmed_at) {
            return back()->with('error', 'Peserta "'.($booking->name_with_title ?: $booking->full_name).'" sudah dikonfirmasi sebelumnya.');
        }

        $oldStatus = $booking->status;
        $booking->status = 'paid';
        $booking->confirmed_at = now();
        $booking->paid_at = now();

        // Bila sebelumnya dibatalkan, tarik kembali pengembalian kuota tiket
        if ($oldStatus === 'cancelled' && $booking->ticket_id) {
            $ticket = Ticket::find($booking->ticket_id);
            if ($ticket && $ticket->quota > 0) {
                $ticket->decrement('quota');
            }
            $booking->cancelled_at = null;
        }

        $noteLine = now()->format('d M Y H:i').' — Konfirmasi manual oleh admin';
        $booking->notes = trim(($booking->notes ? $booking->notes."\n" : '').$noteLine);
        $booking->notes_updated_at = now();
        $booking->save();

        // Kirim notifikasi WA & Email (QR tiket + link grup) seperti peserta lunas
        app(TicketNotificationService::class)->sendTicketPaid($booking);

        return back()->with('success', 'Peserta "'.($booking->name_with_title ?: $booking->full_name).'" berhasil dikonfirmasi dan tercatat sebagai LUNAS.');
    }

    /**
     * KONFIRMASI MANUAL JOIN GRUP WHATSAPP (per tiket).
     * Dipakai bila peserta sudah gabung grup tanpa menekan tombol di website:
     * admin dapat menandai join grup sesuai KATEGORI TIKET tersebut, atau membatalkannya.
     * Karena status join kini per-grup, tiket lain milik user yang sama tidak terpengaruh.
     */
    public function toggleWaJoined(int $id): RedirectResponse
    {
        $booking = TicketBooking::findOrFail($id);
        $participantName = $booking->name_with_title ?: $booking->full_name;
        $user = $booking->user;

        if (! $user) {
            return back()->with('error', 'Peserta "'.$participantName.'" tidak terhubung ke akun website, status WA tidak dapat diubah.');
        }

        $group = WaGroupLink::normalizeCategory((string) $booking->ticket_category);

        if ($user->hasJoinedWaGroup($group)) {
            $user->removeJoinedWaGroup($group);

            return back()->with('success', 'Status WA "'.$participantName.'" untuk grup "'.$group.'" dikosongkan kembali.');
        }

        $user->markJoinedWaGroup($group);

        return back()->with('success', 'Peserta "'.$participantName.'" ditandai SUDAH JOIN grup WhatsApp "'.$group.'".');
    }

    /**
     * SCREENING KEANGGOTAAN GRUP WHATSAPP VIA FILE CSV.
     * Admin mengunggah file CSV berisi kolom "phone" (format 62...) lalu memilih
     * grup yang akan discan. Sistem menyamakan nomor (dinormalisasi ke format
     * website 08...) dengan peserta LUNAS yang kategorinya sama dengan grup tersebut.
     * Peserta yang cocok diberi tanda WA; tanda dari scan grup yang sama pada
     * peserta yang kini tidak cocok akan dicabut; nomor asing diabaikan.
     */
    public function screenWaGroup(Request $request): RedirectResponse
    {
        $request->validate([
            'group' => 'required|string',
            'csv_file' => 'required|file|mimes:csv,txt|max:5120',
        ], [
            'group.required' => 'Grup WhatsApp wajib dipilih.',
            'csv_file.required' => 'File CSV wajib diunggah.',
            'csv_file.mimes' => 'File harus berformat .csv',
            'csv_file.max' => 'Ukuran file maksimal 5 MB.',
        ]);

        $group = WaGroupLink::normalizeCategory(trim($request->input('group')));

        if (! WaGroupLink::where('ticket_category', $group)->exists()) {
            return back()->with('error', "Grup \"{$group}\" tidak terdaftar pada link grup WhatsApp.");
        }

        // 1. Baca file CSV dan ambil seluruh nomor pada kolom "phone"
        $handle = fopen($request->file('csv_file')->getRealPath(), 'r');
        if ($handle === false) {
            return back()->with('error', 'File CSV tidak dapat dibaca.');
        }

        $header = fgetcsv($handle);
        if ($header === false || count(array_filter($header)) === 0) {
            fclose($handle);

            return back()->with('error', 'File CSV kosong atau tidak memiliki baris header.');
        }

        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);

        $phoneIndex = null;
        foreach ($header as $index => $columnName) {
            if (strtolower(trim((string) $columnName)) === 'phone') {
                $phoneIndex = $index;
                break;
            }
        }

        if ($phoneIndex === null) {
            fclose($handle);

            return back()->with('error', 'Kolom "phone" tidak ditemukan pada baris pertama file CSV.');
        }

        $filePhones = [];
        while (($row = fgetcsv($handle)) !== false) {
            $normalized = static::normalizePhone($row[$phoneIndex] ?? null);
            if ($normalized !== null) {
                $filePhones[$normalized] = true;
            }
        }
        fclose($handle);

        if (empty($filePhones)) {
            return back()->with('error', 'Tidak ada nomor HP yang valid pada kolom "phone".');
        }

        // 2. Kumpulkan peserta lunas yang keanggotaannya mencakup grup terpilih
        $matchingCategories = collect(WaGroupLink::allCategories())
            ->filter(fn (string $cat) => WaGroupLink::normalizeCategory($cat) === $group)
            ->values()
            ->all();

        if (empty($matchingCategories)) {
            $matchingCategories = [$group];
        }

        $bookings = TicketBooking::with('user')
            ->where('status', 'paid')
            ->whereIn('ticket_category', $matchingCategories)
            ->get();

        // 3. Tandai yang cocok & cabut tanda lama milik grup sama yang tak cocok lagi.
        //    Status join kini per-grup (multi-grup), bukan satu slot per user.
        //    Jadi tiket Basic dan Basic-Advanced milik user yang sama ditandai terpisah.
        $newMarked = 0;
        $alreadyMarked = 0;
        $clearedMarks = 0;

        foreach ($bookings as $booking) {
            $user = $booking->user;
            if (! $user) {
                continue;
            }

            $matched = isset($filePhones[static::normalizePhone($booking->whatsapp_number)]);

            if ($matched) {
                if (! $user->hasJoinedWaGroup($group)) {
                    $newMarked++;
                } else {
                    $alreadyMarked++;
                }
                $user->markJoinedWaGroup($group);
            } elseif ($user->hasJoinedWaGroup($group)) {
                $clearedMarks++;
                $user->removeJoinedWaGroup($group);
            }
        }

        // 4. Nomor di file yang tidak dikenali di website cukup dilaporkan
        $unknownNumbers = count($filePhones) - collect($bookings)
            ->map(fn (TicketBooking $b) => static::normalizePhone($b->whatsapp_number))
            ->filter(fn ($n) => $n !== null && isset($filePhones[$n]))
            ->unique()
            ->count();

        return back()->with(
            'success',
            "Scan grup \"{$group}\" selesai: {$newMarked} peserta baru ditandai, "
            ."{$alreadyMarked} sudah bertanda sebelumnya, {$clearedMarks} tanda dicabut, "
            ."{$unknownNumbers} nomor di file tidak dikenali di website."
        );
    }

    /**
     * Menyamakan format nomor HP dengan tampilan website (awalan 08...).
     * Menerima 62..., +62..., 8..., 08..., spasi/tanda hubung apa pun.
     */
    private static function normalizePhone(?string $raw): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $raw);

        if ($digits === '' || strlen($digits) < 8) {
            return null;
        }

        if (str_starts_with($digits, '62')) {
            $digits = '0'.substr($digits, 2);
        } elseif (! str_starts_with($digits, '0')) {
            $digits = '0'.$digits;
        }

        return $digits;
    }

    /**
     * Unduh invoice PDF tiket peserta tertentu (akses admin, semua peserta).
     * Bisa menampilkan inline (?inline=1) atau langsung mengunduh.
     */
    public function participantInvoice(int $id)
    {
        $booking = TicketBooking::findOrFail($id);

        abort_unless($booking->status === 'paid', 403);

        $pdf = Pdf::loadView('invoices.ticket-pdf', ['booking' => $booking]);

        $filename = 'invoice-'.($booking->invoice_number ?: ('ticket-'.$booking->id)).'.pdf';

        if (request()->query('inline')) {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    /**
     * Halaman preview invoice peserta (akses admin), mirip preview milik peserta.
     */
    public function participantInvoicePreview(int $id): View
    {
        $booking = TicketBooking::findOrFail($id);

        abort_unless($booking->status === 'paid', 403);

        return view('invoices.preview', [
            'title' => 'Receipt '.($booking->invoice_number ?: ('Tiket-'.$booking->id)),
            'pdfUrl' => route('admin.participants.invoice', $booking->id).'?inline=1',
            'downloadUrl' => route('admin.participants.invoice', $booking->id),
            'backUrl' => route('admin.participants'),
        ]);
    }

    /**
     * TAMBAH PESERTA MANUAL (PESERTA TITIPAN / ADMIN ENTRY)
     * Peserta manual selalu berstatus 'pending' sampai dikonfirmasi panitia
     * melalui tombol Konfirmasi (baru tercatat LUNAS & masuk Data Peserta).
     */
    public function storeParticipantManual(Request $request)
    {
        $request->validate([
            'ticket_id' => 'required|exists:tickets,id',
            'full_name' => 'required|string|max:255',
            'name_with_title' => 'required|string|max:255',
            'gmail_account' => 'required|email|max:255',
            'plataran_sehat_email' => 'required|email|max:255',
            'whatsapp_number' => 'required|string|max:25',
            'nik' => 'required|string|max:20',
            'institution_name' => 'required|string|max:255',
            'institution_province' => 'required|string|max:255',
            'institution_city' => 'required|string|max:255',
            'profession' => 'required|string|max:100',
            'notes' => 'nullable|string|max:5000',
        ]);

        $ticket = Ticket::findOrFail($request->ticket_id);

        // ATURAN: Satu kategori hanya boleh dimiliki satu tiket per email
        // (sama seperti pembelian via web).
        $existingCategories = TicketBooking::where('gmail_account', $request->gmail_account)
            ->where('status', '!=', 'cancelled')
            ->pluck('ticket_category')
            ->all();
        if (in_array($ticket->ticket_category, $existingCategories)) {
            return back()->with('error', 'Email "'.$request->gmail_account.'" sudah memiliki tiket kategori "'.$ticket->ticket_category.'". Setiap kategori hanya dapat dimiliki satu tiket per email.');
        }

        // Kunci kuota secara atomik — peserta manual juga mengonsumsi kuota seperti booking website.
        try {
            $booking = DB::transaction(function () use ($ticket, $request) {
                // Selalu pastikan ada akun User pendamping agar tombol Konfirmasi WA
                // tersedia untuk peserta manual baru. Akun yang sudah ada dipakai
                // apa adanya (tidak diubah); akun baru dibuat dengan password awal
                // = NIK agar pemilik bisa login / reset mandiri. Dibuat di dalam
                // transaksi yang sama agar tidak ada akun yatim jika kuota habis.
                // Data booking lama tidak disentuh.
                $linkedUser = User::where('email', $request->gmail_account)->first();

                if (! $linkedUser) {
                    $nikTaken = $request->filled('nik') && User::where('nik', $request->nik)->exists();
                    $linkedUser = User::create([
                        'name' => $request->full_name,
                        'email' => $request->gmail_account,
                        'phone_number' => $request->whatsapp_number,
                        'password' => Hash::make($request->nik),
                        'nik' => $nikTaken ? null : $request->nik,
                    ]);
                }

                $reserved = Ticket::where('id', $ticket->id)
                    ->where('quota', '>', 0)
                    ->decrement('quota');

                if ($reserved === 0) {
                    throw new \RuntimeException('kuota_habis');
                }

                return TicketBooking::create([
                    'user_id' => $linkedUser->id,
                    'ticket_id' => $ticket->id,
                    'ticket_name' => $ticket->ticket_name,
                    'ticket_category' => $ticket->ticket_category,
                    'full_name' => $request->full_name,
                    'name_with_title' => $request->name_with_title,
                    'gmail_account' => $request->gmail_account,
                    'whatsapp_number' => $request->whatsapp_number,
                    'nik' => $request->nik,
                    'amount' => $ticket->price ?? 0,
                    'status' => 'pending',
                    'source' => 'manual',
                    'institution_name' => $request->institution_name,
                    'institution_city' => $request->institution_city,
                    'institution_province' => $request->institution_province,
                    'institution_district' => $request->institution_district ?? null,
                    'profession' => $request->profession,
                    'plataran_sehat_email' => $request->plataran_sehat_email ?? $request->gmail_account,
                    'notes' => isset($request->notes) && trim($request->notes) !== '' ? trim($request->notes) : null,
                ]);
            });
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'kuota_habis') {
                return back()->with('error', 'Gagal menambahkan peserta manual: kuota tiket ini sudah habis.');
            }
            throw $e;
        }

        return back()->with('success', 'Peserta manual baru berhasil ditambahkan. Status sementara TERTUNDA — gunakan tombol Konfirmasi untuk mencatatnya sebagai peserta LUNAS (menghubungkan dengan data peserta).');
    }

    /**
     * CEK KATEGORI TIKET YANG SUDAH DIMILIKI OLEH EMAIL (AJAX).
     * Digunakan di modal peserta manual untuk menonaktifkan dropdown tiket
     * agar kategori yang sama tidak bisa dipilih dua kali.
     */
    public function checkOwnedCategories(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        $categories = TicketBooking::where('gmail_account', $request->email)
            ->where('status', '!=', 'cancelled')
            ->pluck('ticket_category')
            ->unique()
            ->values()
            ->all();

        return response()->json(['owned_categories' => $categories]);
    }

    // ==========================================
    // 4. QR CHECK-IN PESERTA
    // ==========================================

    /**
     * Halaman Scanner QR Check-in (2 Tab: Scan/Input & Peserta Sudah Check-in).
     */
    public function checkin(Request $request): View
    {
        $activeTab = $request->input('tab', 'scan') === 'checked' ? 'checked' : 'scan';

        return view('admin.checkin', [
            'activeTab' => $activeTab,
            'checkedInParticipants' => $this->checkedInParticipants(),
        ]);
    }

    /**
     * Proses hasil pindai QR / input manual: cari peserta berdasarkan checkin_token.
     */
    public function scanCheckin(Request $request): View
    {
        $request->validate([
            'token' => 'required|string',
        ]);

        $token = trim($request->token);
        $booking = TicketBooking::with('ticket')
            ->where('checkin_token', $token)
            ->first();

        $data = [
            'activeTab' => 'scan',
            'checkedInParticipants' => $this->checkedInParticipants(),
        ];

        if (! $booking) {
            return view('admin.checkin', $data + ['error' => 'Kode QR tidak ditemukan. Pastikan QR yang dipindai adalah QR tiket peserta BACT.']);
        }

        if ($booking->status !== 'paid') {
            return view('admin.checkin', $data + [
                'error' => 'Peserta "'.$booking->full_name.'" belum melakukan pembayaran. Check-in tidak dapat dilakukan.',
                'booking' => $booking,
            ]);
        }

        return view('admin.checkin', $data + ['booking' => $booking]);
    }

    /**
     * Konfirmasi Check-in peserta (menandai waktu check-in).
     */
    public function confirmCheckin(Request $request, $id): RedirectResponse
    {
        $booking = TicketBooking::findOrFail($id);

        if ($booking->status !== 'paid') {
            return back()->with('error', 'Peserta belum melakukan pembayaran, tidak dapat check-in.');
        }

        if ($booking->checked_in_at) {
            return back()->with('error', 'Peserta "'.$booking->full_name.'" sudah check-in pada '.$booking->checked_in_at->format('d M Y H:i').'.');
        }

        $booking->update(['checked_in_at' => now()]);

        return redirect()->route('admin.checkin.index')
            ->with('success', 'Check-in berhasil untuk '.$booking->full_name.'.');
    }

    /**
     * Daftar peserta yang sudah check-in (urutan terbaru).
     */
    private function checkedInParticipants(): LengthAwarePaginator
    {
        return TicketBooking::with('ticket')
            ->whereNotNull('checked_in_at')
            ->orderByDesc('checked_in_at')
            ->paginate(50)
            ->withQueryString();
    }
}
