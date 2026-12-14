<?php

use App\Models\HotelReservation;
use App\Models\HotelRoom;
use App\Models\Ticket;
use App\Models\TicketBooking;
use App\Models\User;
use App\Services\DokuApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.doku.client_id' => 'TEST-CLIENT-ID',
        'services.doku.secret_key' => 'TEST-SECRET-KEY',
        'services.doku.is_production' => false,
        'services.doku.notification_url' => 'http://localhost/api/doku/notification',
        'services.doku.check_status_cache_seconds' => 0,
        'services.doku.payment_due_date_minutes' => 1440,
        'services.doku.local_expiry_fallback_hours' => 24,
    ]);
});

it('mensanitasi customer.name dengan berbagai gelar dan tanda baca untuk DOKU', function (?string $input, string $expected) {
    expect(DokuApiService::formatName($input))->toBe($expected);
})->with([
    'kasus booking #236' => ['dr.Mercy Tiarmauli Panjaitan, SpPK(K)', 'dr Mercy Tiarmauli Panjaitan SpPK K'],
    'kasus booking #165' => ['Dr. dr. Rachmawati A. Muhiddin, Sp.PK (K)', 'Dr dr Rachmawati A Muhiddin Sp PK K'],
    'apostrof dan garis miring' => ["Prof. Dr. H. Ma'ruf / Amin, M.Kes", 'Prof Dr H Ma ruf Amin M Kes'],
    'dipotong maksimal 50 karakter' => [str_repeat('A', 65), str_repeat('A', 50)],
    'null atau kosong' => [null, ''],
]);

it('mensanitasi customer.address untuk DOKU', function (?string $input, string $expected) {
    expect(DokuApiService::formatAddress($input))->toBe($expected);
})->with([
    'instansi dengan kurung dan garis miring' => ['RSUP Dr. Sardjito (Lab/UTD), KOTA YOGYAKARTA', 'RSUP Dr. Sardjito Lab UTD , KOTA YOGYAKARTA'],
    'strip dan koma dipertahankan' => ['RSUD Dr. Soetomo - Jawa Timur, KOTA SURABAYA', 'RSUD Dr. Soetomo - Jawa Timur, KOTA SURABAYA'],
    'dipotong maksimal 200 karakter' => [str_repeat('B', 250), str_repeat('B', 200)],
    'null atau kosong' => [null, ''],
]);

it('mengirim customer.name dan customer.address bersih saat checkout tiket tanpa mengubah DB', function () {
    $rawName = 'dr.Mercy Tiarmauli Panjaitan, SpPK(K)';
    $rawInstitution = 'RSUP Dr. Sardjito (Lab/UTD)';

    $user = tap(User::create([
        'name' => $rawName,
        'email' => 'mercy-'.Str::random(6).'@test.com',
        'password' => bcrypt('password123'),
        'nik' => '3201010101'.random_int(100000, 999999),
        'gender' => 'Perempuan',
        'phone_number' => '08128521608',
    ]), fn (User $u) => $u->forceFill(['email_verified_at' => now()])->save());

    $ticket = Ticket::create([
        'ticket_name' => 'Regular',
        'ticket_category' => 'Online',
        'price' => 750000,
        'quota' => 10,
        'is_active' => true,
    ]);

    $booking = TicketBooking::create([
        'user_id' => $user->id,
        'ticket_id' => $ticket->id,
        'status' => 'pending',
        'source' => 'website',
        'ticket_name' => $ticket->ticket_name,
        'ticket_category' => $ticket->ticket_category,
        'amount' => $ticket->price,
        'full_name' => $rawName,
        'name_with_title' => $rawName,
        'nik' => $user->nik,
        'profession' => 'Dokter',
        'whatsapp_number' => $user->phone_number,
        'gmail_account' => $user->email,
        'plataran_sehat_email' => $user->email,
        'institution_name' => $rawInstitution,
        'institution_city' => 'KOTA DEPOK',
        'institution_province' => 'JAWA BARAT',
    ]);

    $capturedCustomer = null;

    Http::fake(function (HttpRequest $request) use (&$capturedCustomer) {
        if (str_contains($request->url(), '/checkout/v1/payment')) {
            $body = json_decode($request->body(), true);
            $capturedCustomer = $body['customer'] ?? null;

            return Http::response([
                'response' => [
                    'payment' => [
                        'url' => 'https://checkout-sandbox.doku.com/test-sanitized-ticket',
                        'expired_date' => now()->addHours(24)->format('YmdHis'),
                    ],
                ],
            ], 200);
        }

        return Http::response([], 404);
    });

    $this->actingAs($user)
        ->get(route('checkout', $booking->id))
        ->assertOk();

    expect($capturedCustomer['name'])->toBe('dr Mercy Tiarmauli Panjaitan SpPK K')
        ->and($capturedCustomer['address'])->toBe('RSUP Dr. Sardjito Lab UTD , KOTA DEPOK')
        ->and($booking->fresh()->full_name)->toBe($rawName)
        ->and($booking->fresh()->institution_name)->toBe($rawInstitution);
});

it('mengirim customer.name bersih saat checkout hotel tanpa mengubah DB', function () {
    $rawName = 'Dr. dr. Rachmawati A. Muhiddin, Sp.PK (K)';

    $user = tap(User::create([
        'name' => $rawName,
        'email' => 'rachma-'.Str::random(6).'@test.com',
        'password' => bcrypt('password123'),
        'nik' => '3201010101'.random_int(100000, 999999),
        'gender' => 'Perempuan',
        'phone_number' => '087700030168',
    ]), fn (User $u) => $u->forceFill(['email_verified_at' => now()])->save());

    $room = HotelRoom::create([
        'room_type' => 'Deluxe King',
        'price_per_night' => 1850000,
        'quota' => 5,
        'is_active' => true,
    ]);

    $reservation = HotelReservation::create([
        'booking_code' => 'HTL-20270118-NAME',
        'user_id' => $user->id,
        'hotel_room_id' => $room->id,
        'check_in' => '2027-01-18',
        'check_out' => '2027-01-19',
        'total_nights' => 1,
        'quantity' => 1,
        'total_price' => 1850000,
        'guest_name' => $rawName,
        'guest_nik' => $user->nik,
        'guest_phone' => $user->phone_number,
        'guest_email' => $user->email,
        'status' => 'pending',
    ]);

    $capturedName = null;

    Http::fake(function (HttpRequest $request) use (&$capturedName) {
        if (str_contains($request->url(), '/checkout/v1/payment')) {
            $body = json_decode($request->body(), true);
            $capturedName = $body['customer']['name'] ?? null;

            return Http::response([
                'response' => [
                    'payment' => [
                        'url' => 'https://checkout-sandbox.doku.com/test-sanitized-hotel',
                        'expired_date' => now()->addHours(24)->format('YmdHis'),
                    ],
                ],
            ], 200);
        }

        return Http::response([], 404);
    });

    $this->actingAs($user)
        ->get(route('hotels.checkout', $reservation->id))
        ->assertOk();

    expect($capturedName)->toBe('Dr dr Rachmawati A Muhiddin Sp PK K')
        ->and($reservation->fresh()->guest_name)->toBe($rawName);
});
