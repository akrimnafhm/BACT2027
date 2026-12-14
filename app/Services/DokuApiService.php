<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Klien DOKU Non-SNAP untuk Check Status API.
 *
 * GET {base}/orders/v1/status/{invoice_number}
 * Didokumentasikan untuk dipanggil minimal 60 detik setelah pembayaran.
 */
class DokuApiService
{
    public function __construct(private DokuSignatureService $signature) {}

    public function baseUrl(): string
    {
        $isProduction = filter_var(config('services.doku.is_production', false), FILTER_VALIDATE_BOOL);

        return $isProduction ? 'https://api.doku.com' : 'https://api-sandbox.doku.com';
    }

    /**
     * Format nomor telepon untuk payload `customer.phone` DOKU Checkout.
     *
     * DOKU mensyaratkan digit numerik murni tanpa simbol/spasi (maks 16 digit)
     * dengan kode negara (mis. 6281234567890). Data asli di database tidak diubah.
     */
    public static function formatPhone(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        if ($digits === '' || $digits === null) {
            return '';
        }

        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        } elseif (str_starts_with($digits, '620')) {
            $digits = '62'.substr($digits, 3);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '62'.$digits;
        }

        return substr($digits, 0, 16);
    }

    /**
     * Format nama pelanggan untuk payload `customer.name` DOKU Checkout.
     *
     * Menghapus simbol/tanda baca (mis. titik, koma, tanda kurung pada gelar
     * medis seperti "dr. Mercy..., SpPK(K)") agar tidak ditolak channel ketat
     * seperti DOKU e-Wallet / VA / PayLater. Data asli di DB tidak diubah.
     */
    public static function formatName(?string $name): string
    {
        $clean = preg_replace('/[^A-Za-z0-9\s]+/', ' ', (string) $name);
        $clean = trim((string) preg_replace('/\s+/', ' ', (string) $clean));

        return rtrim(substr($clean, 0, 50));
    }

    /**
     * Format alamat pelanggan untuk payload `customer.address` DOKU Checkout.
     *
     * Menghapus simbol tak wajar, hanya menyisakan huruf, angka, spasi, koma,
     * titik, dan strip, lalu membatasi maksimal 200 karakter.
     */
    public static function formatAddress(?string $address): string
    {
        $clean = preg_replace('/[^A-Za-z0-9\s,.\-]+/', ' ', (string) $address);
        $clean = trim((string) preg_replace('/\s+/', ' ', (string) $clean));

        return rtrim(substr($clean, 0, 200));
    }

    /**
     * Panggil Check Status API dan terjemahkan hasilnya menjadi outcome.
     *
     * Murni read-only terhadap data bisnis: tidak pernah menulis ke database.
     * Setiap pengecekan dicatat sebagai satu baris log terstruktur
     * (`DOKU check-status`) untuk bukti uji A/B sandbox. Tidak ada kredensial,
     * signature, Client-Id, atau nomor VA yang dicatat.
     *
     * @return array{outcome:string, transaction_status:?string, order_status:?string, transaction_date:?Carbon, original_request_id:?string, http_status:?int, service_id:?string, channel_id:?string, acquirer_id:?string, expired_date:?string, cached:bool}
     */
    public function checkStatus(string $invoiceNumber, bool $fresh = false): array
    {
        $invoiceNumber = trim($invoiceNumber);

        if ($invoiceNumber === '') {
            return $this->unknown(null, false);
        }

        $cacheSeconds = (int) config('services.doku.check_status_cache_seconds', 60);
        $cacheKey = $this->statusCacheKey($invoiceNumber);

        // Cache dinonaktifkan (mis. DOKU_CHECK_STATUS_CACHE_SECONDS=0 saat uji
        // sandbox) atau pembacaan fresh diminta -> selalu tembak API langsung.
        if ($fresh || $cacheSeconds <= 0) {
            if ($fresh) {
                Cache::forget($cacheKey);
            }

            return $this->requestStatus($invoiceNumber, false);
        }

        $cached = Cache::has($cacheKey);

        $result = Cache::remember($cacheKey, $cacheSeconds, function () use ($invoiceNumber) {
            return $this->requestStatus($invoiceNumber, false);
        });

        // Tandai hasil yang disajikan dari cache agar mudah dibedakan di log uji.
        if ($cached) {
            $result['cached'] = true;
            $this->logEvidence($invoiceNumber, $result, 'cached');
        }

        return $result;
    }

    /**
     * Hapus cache Check Status untuk invoice tertentu saja.
     *
     * Dipakai webhook agar scheduler tidak memakai status basi setelah
     * notifikasi PAID/EXPIRED/ORDER_EXPIRED/ORDER_RECOVERED. Key dibuat lewat
     * helper yang sama dengan checkStatus() agar invalidasi tepat sasaran.
     */
    public function forgetStatusCache(string $invoiceNumber): void
    {
        $invoiceNumber = trim($invoiceNumber);

        if ($invoiceNumber === '') {
            return;
        }

        Cache::forget($this->statusCacheKey($invoiceNumber));
    }

    private function statusCacheKey(string $invoiceNumber): string
    {
        return 'doku_check_status:'.sha1($invoiceNumber);
    }

    /**
     * @return array{outcome:string, transaction_status:?string, order_status:?string, transaction_date:?Carbon, original_request_id:?string, http_status:?int, service_id:?string, channel_id:?string, acquirer_id:?string, expired_date:?string, cached:bool}
     */
    private function requestStatus(string $invoiceNumber, bool $cached): array
    {
        $requestTarget = '/orders/v1/status/'.rawurlencode($invoiceNumber);
        $headers = $this->signature->signedHeaders('GET', $requestTarget);

        try {
            $response = Http::withHeaders($headers)
                ->timeout(15)
                ->acceptJson()
                ->get($this->baseUrl().$requestTarget);
        } catch (\Throwable $e) {
            Log::warning('DOKU Check Status request exception', [
                'invoice_number' => $invoiceNumber,
                'error' => $e->getMessage(),
            ]);

            return $this->unknown(null, $cached);
        }

        // 404 / non-2xx: tidak dapat dipastikan -> tahan (revisi #3, jangan auto-cancel).
        if (! $response->successful()) {
            Log::warning('DOKU Check Status non-success response', [
                'invoice_number' => $invoiceNumber,
                'http_status' => $response->status(),
            ]);

            return $this->unknown($response->status(), $cached);
        }

        $body = $response->json() ?? [];

        $transactionStatus = isset($body['transaction']['status'])
            ? strtoupper(trim((string) $body['transaction']['status']))
            : null;
        $orderStatus = isset($body['order']['status'])
            ? strtoupper(trim((string) $body['order']['status']))
            : null;

        $result = [
            'outcome' => DokuStatus::outcome($transactionStatus, $orderStatus),
            'transaction_status' => $transactionStatus,
            'order_status' => $orderStatus,
            'transaction_date' => $this->parseTransactionDate($body['transaction']['date'] ?? null),
            'original_request_id' => isset($body['transaction']['original_request_id'])
                ? (string) $body['transaction']['original_request_id']
                : null,
            'http_status' => $response->status(),
            'service_id' => isset($body['service']['id']) ? (string) $body['service']['id'] : null,
            'channel_id' => isset($body['channel']['id']) ? (string) $body['channel']['id'] : null,
            'acquirer_id' => isset($body['acquirer']['id']) ? (string) $body['acquirer']['id'] : null,
            // Batas waktu channel (mis. VA) bila DOKU menyertakannya; mentah apa adanya.
            'expired_date' => $this->extractChannelExpiredDate($body),
            'cached' => $cached,
        ];

        $this->logEvidence($invoiceNumber, $result, 'fresh');

        return $result;
    }

    /**
     * Satu baris log bukti per pengecekan Check Status (untuk uji A/B sandbox).
     * Hanya status & identitas non-sensitif; tanpa secret/signature/Client-Id/VA.
     */
    private function logEvidence(string $invoiceNumber, array $result, string $source): void
    {
        Log::info('DOKU check-status', [
            'invoice_number' => $invoiceNumber,
            'transaction_status' => $result['transaction_status'] ?? null,
            'order_status' => $result['order_status'] ?? null,
            'service_id' => $result['service_id'] ?? null,
            'channel_id' => $result['channel_id'] ?? null,
            'acquirer_id' => $result['acquirer_id'] ?? null,
            'expired_date' => $result['expired_date'] ?? null,
            'outcome' => $result['outcome'] ?? DokuStatus::HOLD,
            'source' => $source,
            'http_status' => $result['http_status'] ?? null,
        ]);
    }

    /**
     * Ambil batas waktu channel pembayaran bila ada (format mentah dari DOKU).
     */
    private function extractChannelExpiredDate(array $body): ?string
    {
        $raw = $body['virtual_account_info']['expired_date']
            ?? $body['online_to_offline_info']['expired_date']
            ?? null;

        return $raw === null || $raw === '' ? null : (string) $raw;
    }

    /**
     * @return array{outcome:string, transaction_status:?string, order_status:?string, transaction_date:?Carbon, original_request_id:?string, http_status:?int, service_id:?string, channel_id:?string, acquirer_id:?string, expired_date:?string, cached:bool}
     */
    private function unknown(?int $httpStatus, bool $cached): array
    {
        return [
            'outcome' => DokuStatus::HOLD,
            'transaction_status' => null,
            'order_status' => null,
            'transaction_date' => null,
            'original_request_id' => null,
            'http_status' => $httpStatus,
            'service_id' => null,
            'channel_id' => null,
            'acquirer_id' => null,
            'expired_date' => null,
            'cached' => $cached,
        ];
    }

    /**
     * Catat status DOKU terakhir pada booking/reservasi bila kolomnya tersedia.
     *
     * Kolom (`last_doku_transaction_status`, `last_doku_order_status`,
     * `last_doku_checked_at`) bersifat opsional: bila migrasi belum dijalankan
     * (mis. production), penulisan dilewati tanpa error agar tidak merusak alur.
     * Tidak pernah mengubah `status` lokal — itu wewenang DokuStatus::outcome().
     */
    public function rememberEvidence(Model $booking, array $result): void
    {
        try {
            if (! self::evidenceColumnsAvailable($booking->getTable())) {
                return;
            }

            $booking->forceFill([
                'last_doku_transaction_status' => $result['transaction_status'] ?? null,
                'last_doku_order_status' => $result['order_status'] ?? null,
                'last_doku_checked_at' => now(),
            ])->save();
        } catch (\Throwable) {
            Log::warning('DOKU: gagal mencatat status terakhir, dilewati (status lokal tidak diubah)', [
                'invoice_number' => $booking->invoice_number ?? null,
            ]);
        }
    }

    /** @var array<string, bool> */
    private static array $evidenceColumnsCache = [];

    private static function evidenceColumnsAvailable(string $table): bool
    {
        if (! array_key_exists($table, self::$evidenceColumnsCache)) {
            try {
                self::$evidenceColumnsCache[$table] = Schema::hasColumns($table, [
                    'last_doku_transaction_status',
                    'last_doku_order_status',
                    'last_doku_checked_at',
                ]);
            } catch (\Throwable) {
                self::$evidenceColumnsCache[$table] = false;
            }
        }

        return self::$evidenceColumnsCache[$table];
    }

    private function parseTransactionDate(mixed $raw): ?Carbon
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        try {
            if (is_numeric($raw)) {
                $date = strlen((string) $raw) >= 13
                    ? Carbon::createFromTimestampMs((int) $raw)
                    : Carbon::createFromTimestamp((int) $raw);
            } else {
                $date = Carbon::parse((string) $raw);
            }

            return $date->setTimezone(config('app.timezone'));
        } catch (\Throwable $e) {
            Log::warning('DOKU Check Status: gagal parse transaction.date', ['raw' => $raw]);

            return null;
        }
    }
}
