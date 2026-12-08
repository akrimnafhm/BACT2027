<?php

namespace App\Http\Controllers;

use App\Mail\EmailVerificationOtpMail;
use App\Models\TicketBooking;
use App\Models\WaGroupLink;
use App\Services\FonnteService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

class ProfileController extends Controller
{
    const OTP_RESEND_COOLDOWN_SECONDS = 120; // 2 menit

    public function edit()
    {
        // Mengambil data user yang sedang login
        $user = Auth::user();

        // Sisa waktu cooldown kirim ulang OTP email (agar countdown bertahan saat halaman di-refresh)
        $emailOtpRemaining = $user->email_otp_sent_at
            ? max(0, self::OTP_RESEND_COOLDOWN_SECONDS - $user->email_otp_sent_at->diffInSeconds(now()))
            : 0;

        // Tiket yang sudah dibeli (lunas) untuk tabel di halaman profil
        $paidTickets = TicketBooking::where('user_id', $user->id)
            ->where('status', 'paid')
            ->latest()
            ->get();

        // Tombol join grup WA ditempel pada TIAP TIKET (bukan blok global).
        // Satu tiket = satu tombol untuk grup dengan kategori yang SAMA persis
        // (Basic -> grup Basic; Basic-Advanced -> grup Basic-Advanced, tanpa
        // ekspansi ke grup komponennya). Tombol hanya tampil bila admin sudah
        // mengisi link grup tersebut.
        foreach ($paidTickets as $ticket) {
            $link = WaGroupLink::linkFor($ticket->ticket_category);
            $ticket->wa_group_url = ($link !== null && trim($link) !== '') ? $link : null;
            $ticket->wa_group_label = WaGroupLink::normalizeCategory((string) $ticket->ticket_category);
        }

        $personalDataLocked = $user->isPersonalDataLocked();

        // Saat terkunci, hanya field pribadi yang masih kosong yang boleh diisi
        // sekali (mis. user lama yang belum mengisi jenis kelamin).
        $personalDataEdit = [
            'name' => ! $personalDataLocked || blank($user->name),
            'nik' => ! $personalDataLocked || blank($user->nik),
            'gender' => ! $personalDataLocked || blank($user->gender),
        ];

        return view('profile.edit', compact('user') + [
            'emailOtpRemaining' => $emailOtpRemaining,
            'paidTickets' => $paidTickets,
            'personalDataLocked' => $personalDataLocked,
            'personalDataEdit' => $personalDataEdit,
            'hasEditablePersonalData' => in_array(true, $personalDataEdit, true),
        ]);
    }

    public function update(Request $request)
    {
        $user = Auth::user();
        $personalDataLocked = $user->isPersonalDataLocked();

        // Saat terkunci, hanya field pribadi yang masih kosong yang boleh diisi.
        $canEditName = ! $personalDataLocked || blank($user->name);
        $canEditNik = ! $personalDataLocked || blank($user->nik);
        $canEditGender = ! $personalDataLocked || blank($user->gender);

        // Bersihkan pemisah umum (+, spasi, -, titik, tanda kurung) agar input seperti
        // "+62 812-3456-7890" tetap diterima dan tersimpan sebagai digit murni.
        if ($request->has('phone_number')) {
            $request->merge([
                'phone_number' => preg_replace('/[\s\-\.\(\)\+]+/', '', (string) $request->input('phone_number')),
            ]);
        }

        // 1. Aturan validasi ketat (tanpa address & tanpa gelar)
        $rules = [
            'phone_number' => ['required', 'string', 'regex:/^[0-9]{9,15}$/'],
        ];

        if ($canEditName) {
            $rules['name'] = 'required|string|max:255';
        }

        if ($canEditNik) {
            $rules['nik'] = [
                'required',
                'string',
                'size:16',
                Rule::unique('users', 'nik')->ignore($user->id),
            ];
        }

        if ($canEditGender) {
            $rules['gender'] = 'required|in:Laki-laki,Perempuan';
        }

        // 2. Jika user mengisi kolom password baru, tambahkan validasi password
        if ($request->filled('new_password')) {
            $rules['current_password'] = 'required|current_password';
            $rules['new_password'] = 'required|string|min:8|confirmed';
        }

        $request->validate($rules, [
            'name.required' => 'Nama lengkap wajib diisi.',
            'phone_number.required' => 'Nomor WhatsApp wajib diisi.',
            'phone_number.regex' => 'Nomor WhatsApp harus berupa angka 9–15 digit tanpa huruf atau simbol (contoh: 081234567890).',
            'nik.required' => 'NIK wajib diisi.',
            'nik.size' => 'NIK harus berjumlah persis 16 digit angka.',
            'nik.unique' => 'NIK ini sudah terdaftar pada akun lain.',
            'gender.required' => 'Silakan pilih jenis kelamin Anda.',
            'current_password.required' => 'Mohon masukkan password saat ini untuk keamanan.',
            'current_password.current_password' => 'Password saat ini yang Anda masukkan tidak sesuai.',
            'new_password.min' => 'Password baru minimal harus terdiri dari 8 karakter.',
            'new_password.confirmed' => 'Konfirmasi password baru tidak cocok.',
        ]);

        // 3. Jika nomor HP berubah, cabut status verifikasinya agar wajib verifikasi ulang
        $previousPhone = preg_replace('/[\s\-\.\(\)\+]+/', '', (string) $user->phone_number);
        if ($previousPhone !== $request->phone_number) {
            $user->phone_verified_at = null;
        }

        // 4. Update data profil ke database (tanpa address). Nama KTP, NIK, dan
        //    jenis kelamin hanya boleh diisi sekali, lalu dikunci permanen.
        //    Field yang sudah terisi saat terkunci tidak pernah ditimpa.
        $updatedPersonalData = false;

        if ($canEditName) {
            $user->name = $request->name;
            $updatedPersonalData = true;
        }

        if ($canEditNik) {
            $user->nik = $request->nik;
            $updatedPersonalData = true;
        }

        if ($canEditGender) {
            $user->gender = $request->gender;
            $updatedPersonalData = true;
        }

        if ($updatedPersonalData && $user->personal_data_locked_at === null) {
            $user->personal_data_locked_at = now();
        }

        $user->phone_number = $request->phone_number;

        if ($request->filled('new_password')) {
            $user->password = Hash::make($request->new_password);
        }

        $user->save();

        if ($updatedPersonalData) {
            return back()->with('success', 'Data pribadi berhasil disimpan dan dikunci permanen.');
        }

        return back()->with('success', 'Profil dan keamanan akun berhasil diperbarui!');
    }

    public function sendOtp(Request $request)
    {
        // 1. Validasi apakah form nomor HP kosong saat tombol diklik
        $request->validate([
            'phone_number' => 'required|string|max:20',
        ], [
            'phone_number.required' => 'Silakan isi nomor WhatsApp terlebih dahulu sebelum meminta OTP.',
        ]);

        $user = Auth::user();

        // Cooldown kirim ulang: tolak jika belum lewat 2 menit sejak kiriman terakhir berhasil.
        if ($user->otp_sent_at && $user->otp_sent_at->gt(now()->subSeconds(self::OTP_RESEND_COOLDOWN_SECONDS))) {
            $remaining = max(1, $user->otp_sent_at->addSeconds(self::OTP_RESEND_COOLDOWN_SECONDS)->diffInSeconds(now()));

            return back()->with('otp_sent', true)->withErrors([
                'otp_code' => "Mohon tunggu {$remaining} detik lagi sebelum mengirim ulang kode OTP.",
            ]);
        }

        // 2. Langsung perbarui nomor HP user dengan yang baru diketik
        $user->phone_number = $request->phone_number;
        $user->phone_verified_at = null; // Pastikan statusnya reset

        // 3. Buat kode OTP baru (belum disimpan — baru disimpan jika pengiriman sukses)
        $otp = rand(100000, 999999);

        $message = "Halo {$user->name},\n\n"
            ."Kode verifikasi WhatsApp Anda untuk BACT 2027 adalah:\n\n"
            ."{$otp}\n\n"
            ."Kode berlaku selama 10 menit. Mohon jangan bagikan kode ini kepada siapa pun.\n\n"
            ."Terima kasih,\nPanitia BACT 2027";

        // 4. Kirim OTP via Fonnte (WhatsApp sungguhan)
        $sent = false;
        try {
            $result = app(FonnteService::class)->sendMessage($user->phone_number, $message);
            Log::info("Notifikasi WA OTP dikirim ke {$user->phone_number}", [
                'response' => $result,
            ]);
            $sent = is_array($result) && ($result['status'] ?? false) === true;
        } catch (\Throwable $e) {
            Log::error('Gagal kirim OTP via Fonnte: '.$e->getMessage());
        }

        // 5. Hanya simpan kode jika pesan benar-benar terkirim. Jika gagal,
        //    kode lama tetap berlaku dan user bisa mencoba lagi (tanpa cooldown).
        if ($sent) {
            $user->otp_code = $otp;
            $user->otp_expires_at = now()->addMinutes(10);
            $user->otp_sent_at = now();
            $user->save();

            Log::info("OTP WA untuk {$user->phone_number} berhasil tersimpan (kode {$otp}).");

            return back()->with('otp_sent', true)->with('success', "Kode OTP telah dikirim ke nomor {$user->phone_number}!");
        }

        return back()->withErrors(['otp_code' => 'Gagal mengirim kode OTP via WhatsApp. Silakan coba beberapa saat lagi.']);
    }

    public function verifyOtp(Request $request)
    {
        $user = Auth::user();

        $request->validate([
            'otp_code' => 'required|numeric',
        ]);

        // Cek apakah kodenya sama dan belum kedaluwarsa
        if ($user->otp_code === $request->otp_code && now()->lessThanOrEqualTo($user->otp_expires_at)) {
            $user->phone_verified_at = now();
            $user->otp_code = null; // Bersihkan kode setelah dipakai
            $user->otp_expires_at = null;
            $user->save();

            return back()->with('success', 'Nomor WhatsApp berhasil diverifikasi!');
        }

        // Jika salah, form OTP tetap dimunculkan beserta pesan error
        return back()->with('otp_sent', true)->withErrors(['otp_code' => 'Kode OTP salah atau sudah kedaluwarsa.']);
    }

    public function sendEmailOtp(Request $request)
    {
        $user = Auth::user();

        // Cooldown kirim ulang: tolak jika belum lewat 2 menit sejak kiriman terakhir.
        if ($user->email_otp_sent_at && $user->email_otp_sent_at->gt(now()->subSeconds(self::OTP_RESEND_COOLDOWN_SECONDS))) {
            $remaining = max(1, $user->email_otp_sent_at->addSeconds(self::OTP_RESEND_COOLDOWN_SECONDS)->diffInSeconds(now()));

            return back()->with('email_otp_sent', true)->withErrors([
                'email_otp_code' => "Mohon tunggu {$remaining} detik lagi sebelum mengirim ulang kode verifikasi.",
            ]);
        }

        // 1. Buat & simpan OTP email (berlaku 10 menit)
        $otp = rand(100000, 999999);
        $user->email_otp_code = $otp;
        $user->email_otp_expires_at = now()->addMinutes(10);
        $user->email_verified_at = null; // Pastikan statusnya reset
        $user->email_otp_sent_at = now();
        $user->save();

        Log::info("SIMULASI EMAIL BACT: Kode OTP verifikasi email untuk {$user->email} adalah [ {$otp} ]");

        // 2. Kirim email sungguhan via Brevo (jika mailer sudah dikonfigurasi)
        try {
            Mail::to($user->email)->send(new EmailVerificationOtpMail($user->name, $otp));
            Log::info("Email verifikasi terkirim ke {$user->email}");
        } catch (\Throwable $e) {
            Log::error('Gagal mengirim email verifikasi: '.$e->getMessage());
        }

        return back()->with('email_otp_sent', true)->with('success', 'Kode verifikasi telah dikirim ke email Anda!');
    }

    public function verifyEmailOtp(Request $request)
    {
        $user = Auth::user();

        $request->validate([
            'email_otp_code' => 'required|numeric',
        ]);

        // Cek apakah kodenya sama dan belum kedaluwarsa
        if ($user->email_otp_code === $request->email_otp_code && now()->lessThanOrEqualTo($user->email_otp_expires_at)) {
            $user->email_verified_at = now();
            $user->email_otp_code = null; // Bersihkan kode setelah dipakai
            $user->email_otp_expires_at = null;
            $user->save();

            return back()->with('success', 'Email berhasil diverifikasi!');
        }

        // Jika salah, form OTP tetap dimunculkan beserta pesan error
        return back()->with('email_otp_sent', true)->withErrors(['email_otp_code' => 'Kode verifikasi salah atau sudah kedaluwarsa.']);
    }
}
