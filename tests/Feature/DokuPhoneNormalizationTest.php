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

function dokuPhoneUser(array $overrides = []): User
{
    return tap(User::create(array_merge([
        'name' => 'Peserta Uji Telepon',
        'email' => 'phone-'.Str::random(6).'@test.com',
        'password' => bcrypt('password123'),
        'nik' => '3201010101'.random_int(100000, 999999),
        'gender' => 'Laki-laki',
        'phone_number' => '+62 812-3456-7890',
    ], $overrides)), function (User $user) {
        $user->forceFill(['email_verified_at' => now()])->save();
    });
}

it('menormalisasi berbagai format nomor telepon untuk payload DOKU', function (string $input, string $expected) {
    expect(DokuApiService::formatPhone($input))->toBe($expected);
})->with([
    'awalan 08 biasa' => ['081234567890', '6281234567890'],
    'dengan spasi dan strip' => ['0812-3456 7890', '6281234567890'],
    'format +62 dengan spasi dan strip' => ['+62 812-3456-7890', '6281234567890'],
    'typo +62 08' => ['+62 0812-3456-7890', '6281234567890'],
    'tanpa awalan 0' => ['81234567890', '6281234567890'],
    'dengan tanda kurung dan titik' => ['(0812) 3456.7890', '6281234567890'],
    'nomor internasional non-ID' => ['+65 9123 4567', '6591234567'],
    'dipotong maksimal 16 digit' => ['+62 812345678901234567', '6281234567890123'],
    'kosong' => ['', ''],
]);

it('mengirim customer.phone yang sudah dinormalisasi saat checkout tiket pending lama', function () {
    $user = dokuPhoneUser(['phone_number' => '+62 812-3456-7890']);
    $ticket = Ticket::create([
        'ticket_name' => 'Regular',
        'ticket_category' => 'Basic',
        'price' => 1100000,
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
        'invoice_number' => null,
        'payment_url' => null,
        'full_name' => $user->name,
        'name_with_title' => $user->name,
        'nik' => $user->nik,
        'profession' => 'Dokter',
        'whatsapp_number' => '+62 812-3456-7890',
        'gmail_account' => $user->email,
        'plataran_sehat_email' => $user->email,
        'institution_name' => 'RS Test',
        'institution_city' => 'Yogyakarta',
        'institution_province' => 'DI Yogyakarta',
    ]);

    $capturedPhone = null;

    Http::fake(function (HttpRequest $request) use (&$capturedPhone) {
        if (str_contains($request->url(), '/checkout/v1/payment')) {
            $body = json_decode($request->body(), true);
            $capturedPhone = $body['customer']['phone'] ?? null;

            return Http::response([
                'response' => [
                    'payment' => [
                        'url' => 'https://checkout-sandbox.doku.com/test-ticket',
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

    expect($capturedPhone)->toBe('6281234567890')
        ->and($booking->fresh()->whatsapp_number)->toBe('+62 812-3456-7890')
        ->and($booking->fresh()->payment_url)->toBe('https://checkout-sandbox.doku.com/test-ticket');
});

it('mengirim customer.phone yang sudah dinormalisasi saat checkout hotel', function () {
    $user = dokuPhoneUser(['phone_number' => '0812-9876 5432']);
    $room = HotelRoom::create([
        'room_type' => 'Deluxe King',
        'price_per_night' => 1850000,
        'quota' => 5,
        'is_active' => true,
    ]);

    $reservation = HotelReservation::create([
        'booking_code' => 'HTL-20270118-TEST',
        'user_id' => $user->id,
        'hotel_room_id' => $room->id,
        'check_in' => '2027-01-18',
        'check_out' => '2027-01-19',
        'total_nights' => 1,
        'quantity' => 1,
        'total_price' => 1850000,
        'guest_name' => $user->name,
        'guest_nik' => $user->nik,
        'guest_phone' => '0812-9876 5432',
        'guest_email' => $user->email,
        'status' => 'pending',
    ]);

    $capturedPhone = null;

    Http::fake(function (HttpRequest $request) use (&$capturedPhone) {
        if (str_contains($request->url(), '/checkout/v1/payment')) {
            $body = json_decode($request->body(), true);
            $capturedPhone = $body['customer']['phone'] ?? null;

            return Http::response([
                'response' => [
                    'payment' => [
                        'url' => 'https://checkout-sandbox.doku.com/test-hotel',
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

    expect($capturedPhone)->toBe('6281298765432')
        ->and($reservation->fresh()->guest_phone)->toBe('0812-9876 5432')
        ->and($reservation->fresh()->payment_url)->toBe('https://checkout-sandbox.doku.com/test-hotel');
});

it('membersihkan pemisah nomor WA di profil dan menolak input tidak valid', function () {
    $user = dokuPhoneUser([
        'phone_number' => '0812-3456-7890',
    ]);
    $user->forceFill(['phone_verified_at' => now()])->save();

    // Nomor sama hanya beda pemisah -> tersimpan bersih & phone_verified_at tidak ter-reset.
    $this->actingAs($user)
        ->post(route('profile.update'), [
            'name' => $user->name,
            'nik' => $user->nik,
            'gender' => $user->gender,
            'phone_number' => '0812 3456-7890',
        ])
        ->assertSessionHasNoErrors();

    $user->refresh();
    expect($user->phone_number)->toBe('081234567890')
        ->and($user->phone_verified_at)->not->toBeNull();

    // Input mengandung huruf -> ditolak validasi.
    $this->actingAs($user)
        ->post(route('profile.update'), [
            'phone_number' => '0812abc4567',
        ])
        ->assertSessionHasErrors('phone_number');

    // Input terlalu pendek -> ditolak validasi.
    $this->actingAs($user)
        ->post(route('profile.update'), [
            'phone_number' => '08123',
        ])
        ->assertSessionHasErrors('phone_number');
});
