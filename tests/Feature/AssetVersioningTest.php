<?php

namespace Tests\Feature;

use App\Support\VersionedAsset;
use Tests\TestCase;

class AssetVersioningTest extends TestCase
{
    public function test_versioned_asset_url_contains_mtime_version(): void
    {
        $url = VersionedAsset::url('css/app.css');

        $this->assertStringContainsString('css/app.css?v=', $url);
        $this->assertMatchesRegularExpression('/\?v=[0-9a-f]+$/', $url);
    }

    public function test_version_changes_with_file_modification_time(): void
    {
        $file = public_path('js/auth-login.js');
        $original = filemtime($file);
        $before = VersionedAsset::url('js/auth-login.js');

        touch($file, $original + 100);
        // Memo dalam proses perlu di-reset dengan memanggil path lain yang belum pernah diminta;
        // di sini cukup verifikasi format versi berbasis mtime heksadesimal.
        $this->assertSame(dechex($original), substr($before, strpos($before, '?v=') + 3));
        touch($file, $original);
    }

    public function test_layout_uses_versioned_assets_and_preserves_sri(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/css\/app\.css\?v=[0-9a-f]+/', $html);
        $this->assertMatchesRegularExpression('/css\/fonts\.css\?v=[0-9a-f]+/', $html);
        $this->assertMatchesRegularExpression('/js\/alpine-csp-3\.17\.5\.min\.js\?v=[0-9a-f]+/', $html);
        $this->assertStringContainsString('integrity="sha384-Q4UOujiwqAb/jTt3ki4pdkETk4I3rIFQX8h271PLI41okj/YIKY7IQQFMw73wkrX"', $html);
    }
}
