<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Cache halaman publik per tenant dengan invalidasi berbasis versi.
 *
 * Driver cache database tidak mendukung tags, jadi setiap kunci data menyertakan
 * nomor versi tenant. Invalidasi cukup menaikkan versi: semua kunci lama menjadi
 * yatim dan kedaluwarsa sendiri, tanpa perlu melacak satu per satu. Kenaikan versi
 * yang tidak perlu (misalnya transaksi batal) tidak berbahaya — hanya memicu satu
 * komputasi ulang — sedangkan versi yang terlewat berarti data basi, jadi titik
 * mutasi memanggil invalidate() tanpa syarat.
 */
class PublicSiteCache
{
    private const VERSION_TTL = 2592000; // 30 hari, backstop penghitung versi

    private const DATA_TTL = 86400; // 1 hari, backstop jika invalidasi terlewat

    public function remember(string $tenantId, string $key, \Closure $callback): mixed
    {
        $version = $this->version($tenantId);

        return Cache::remember("pub:{$tenantId}:v{$version}:{$key}", self::DATA_TTL, $callback);
    }

    public function invalidate(string $tenantId): void
    {
        $key = "pub:{$tenantId}:version";
        Cache::add($key, 0, self::VERSION_TTL);
        Cache::increment($key);
    }

    private function version(string $tenantId): int
    {
        return (int) Cache::remember("pub:{$tenantId}:version", self::VERSION_TTL, fn (): int => 0);
    }
}
