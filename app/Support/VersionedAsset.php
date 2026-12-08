<?php

namespace App\Support;

/**
 * URL aset statis dengan versi dari waktu modifikasi berkas (?v=<mtime hex>).
 *
 * git pull hanya menulis ulang berkas yang isinya berubah, sehingga mtime ikut
 * berubah tepat ketika konten berubah — URL baru memaksa unduhan ulang meski
 * nginx menyajikan aset dengan Cache-Control immutable. Biaya per request hanya
 * satu syscall filemtime per berkas (dimemoisasi dalam proses), tanpa kueri
 * database atau cache store. Atribut integrity SRI tidak terpengaruh karena
 * SRI memvalidasi konten, bukan URL.
 */
class VersionedAsset
{
    /** @var array<string, string> */
    private static array $versions = [];

    public static function url(string $path): string
    {
        return asset($path).'?v='.(self::$versions[$path] ??= self::compute($path));
    }

    private static function compute(string $path): string
    {
        $mtime = @filemtime(public_path($path));

        return $mtime === false ? '0' : dechex($mtime);
    }
}
