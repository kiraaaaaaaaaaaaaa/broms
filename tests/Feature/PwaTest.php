<?php

namespace Tests\Feature;

use App\Console\Commands\GeneratePwaIcons;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Install as an app: manifest, icons (app:pwa-icons), head tags on every
 * layout, the service worker's caching rules, the offline page, Clear-Site-
 * Data on sign-out and the Apache headers.
 *
 * Fixtures: none. Most tests read the committed public files (manifest,
 * sw.js, pwa.js, offline.html, .htaccess) rather than requesting pages.
 */
class PwaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Decodes public/manifest.webmanifest.
     *
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        return json_decode(File::get(public_path('manifest.webmanifest')), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Asserts the shared PWA head tags (partials.pwa-head): manifest link,
     * theme colour, icons, versioned pwa.js and the service worker URL.
     */
    private function assertPwaHead(string $html): void
    {
        $this->assertStringContainsString('<link rel="manifest" href="'.asset('manifest.webmanifest').'">', $html);
        $this->assertStringContainsString('<meta name="theme-color" content="#153b2a">', $html);
        $this->assertStringContainsString('rel="apple-touch-icon"', $html);
        $this->assertStringContainsString(asset('images/icons/favicon-32.png').'?v=', $html);
        $this->assertStringContainsString(asset('js/pwa.js').'?v=', $html);
        $this->assertStringContainsString('data-sw-url="'.asset('sw.js').'"', $html);
    }

    public function test_manifest_is_valid_and_points_at_existing_icons(): void
    {
        $manifest = $this->manifest();

        $this->assertSame('BROMS', $manifest['short_name']);
        $this->assertNotEmpty($manifest['name']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertStringEndsWith('dashboard', $manifest['start_url']);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $manifest['theme_color']);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $manifest['background_color']);

        // The theme colour is the brand green from base.css :root.
        $this->assertStringContainsString('--green-900: '.$manifest['theme_color'].';', File::get(public_path('css/base.css')));

        $purposes = [];

        foreach ($manifest['icons'] as $icon) {
            $path = public_path($icon['src']);
            $this->assertFileExists($path, $icon['src']);

            [$width, $height, $type] = getimagesize($path);
            $this->assertSame($icon['sizes'], "{$width}x{$height}", $icon['src']);
            $this->assertSame(IMAGETYPE_PNG, $type);

            $purposes[$icon['sizes'].' '.$icon['purpose']] = true;
        }

        $this->assertArrayHasKey('192x192 any', $purposes);
        $this->assertArrayHasKey('512x512 any', $purposes);
        $this->assertArrayHasKey('512x512 maskable', $purposes);
    }

    public function test_committed_icons_have_the_right_sizes(): void
    {
        foreach (GeneratePwaIcons::ICONS as $file => $spec) {
            $path = public_path('images/icons/'.$file);
            $this->assertFileExists($path);
            [$width, $height] = getimagesize($path);
            $this->assertSame([$spec['size'], $spec['size']], [$width, $height], $file);
        }
    }

    /**
     * Generates icons into a temporary folder (needs GD), then checks a missing source image fails.
     */
    public function test_icon_command_generates_every_icon(): void
    {
        if (! function_exists('imagecreatefrompng')) {
            $this->markTestSkipped('GD is not installed.');
        }

        $output = storage_path('framework/testing/pwa-icons-'.uniqid());

        try {
            $this->artisan('app:pwa-icons', ['--output' => $output])->assertSuccessful();

            foreach (GeneratePwaIcons::ICONS as $file => $spec) {
                [$width, $height] = getimagesize($output.'/'.$file);
                $this->assertSame([$spec['size'], $spec['size']], [$width, $height], $file);
            }

            // Apple touch icon: no transparent corners (iOS shows them black).
            $apple = imagecreatefrompng($output.'/apple-touch-icon-180.png');
            $this->assertSame(0, (imagecolorat($apple, 0, 0) >> 24) & 0x7F);
        } finally {
            File::deleteDirectory($output);
        }

        $this->artisan('app:pwa-icons', ['--source' => base_path('missing.png'), '--output' => $output])->assertFailed();
    }

    /**
     * The PWA head appears on the guest, error (404) and signed-in layouts.
     */
    public function test_head_tags_on_app_login_and_error_pages(): void
    {
        $this->assertPwaHead($this->get(route('login'))->assertOk()->getContent());

        $this->assertPwaHead($this->get('/this-page-does-not-exist')->assertNotFound()->getContent());

        $user = User::factory()->create();
        $this->assertPwaHead($this->actingAs($user)->get(route('profile.show'))->assertOk()->getContent());
    }

    /**
     * Reads public/sw.js: pages always come from the network; only static GET files are cached.
     */
    public function test_service_worker_never_caches_pages(): void
    {
        $sw = File::get(public_path('sw.js'));

        // Pages: network, offline page as the fallback.
        $this->assertStringContainsString("request.mode === 'navigate'", $sw);
        $this->assertStringContainsString('offline.html', $sw);
        $this->assertStringContainsString('text/html', $sw);

        // Only GET, only the static folders, never uploads.
        $this->assertStringContainsString("request.method !== 'GET'", $sw);
        $this->assertStringContainsString("var STATIC_DIRS = ['css/', 'js/', 'vendor/', 'images/'];", $sw);
        $this->assertStringContainsString("'storage/'", $sw);

        // The only cache.put is in the static-file handler.
        $this->assertSame(1, substr_count($sw, 'cache.put('));
        $navigate = substr($sw, strpos($sw, "request.mode === 'navigate'"));
        $navigate = substr($navigate, 0, strpos($navigate, 'return;'));
        $this->assertStringNotContainsString('cache.put', $navigate);
    }

    /**
     * Views that do not extend the main layouts include the PWA head partial themselves.
     */
    public function test_standalone_pages_include_the_pwa_head(): void
    {
        foreach (['setup/layout.blade.php', 'tasks/liaison.blade.php'] as $view) {
            $source = File::get(resource_path('views/'.$view));
            $this->assertStringContainsString("@include('partials.pwa-head')", $source, $view);
            $this->assertStringNotContainsString('<link rel="icon" type="image/png" href="{{ asset(\'images/mfbm.png\') }}">', $source, $view);
        }
    }

    /**
     * Static files with ?v= are served cache-first; unversioned ones network-first.
     */
    public function test_unversioned_static_files_come_from_the_network_first(): void
    {
        $sw = File::get(public_path('sw.js'));

        $this->assertStringContainsString("url.searchParams.has('v') ? cacheFirst(request) : networkFirst(request)", $sw);
        $this->assertStringContainsString('function networkFirst(request)', $sw);
    }

    /**
     * Also checks public/js/pwa.js handles the install prompts without innerHTML.
     */
    public function test_pwa_script_registers_the_worker_only_in_secure_contexts(): void
    {
        $js = File::get(public_path('js/pwa.js'));

        $this->assertStringContainsString('window.isSecureContext', $js);
        $this->assertStringContainsString('beforeinstallprompt', $js);
        $this->assertStringContainsString('[data-pwa-install]', $js);
        $this->assertStringContainsString("'install-ios'", $js);
        $this->assertStringContainsString("'install-trouble'", $js);
        $this->assertStringNotContainsString('innerHTML', $js);
    }

    /**
     * public/offline.html loads no external stylesheet, script or link target.
     */
    public function test_offline_page_is_self_contained(): void
    {
        $html = File::get(public_path('offline.html'));

        $this->assertStringContainsString('You are offline', $html);
        $this->assertStringContainsString('Try again', $html);
        $this->assertDoesNotMatchRegularExpression('/<link[^>]+rel="stylesheet"/i', $html);
        $this->assertDoesNotMatchRegularExpression('/\s(src|href)="(?!#)[^"]+"/i', $html);
    }

    public function test_sign_out_clears_the_browser_cache(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('logout'))
            ->assertRedirect('/login')
            ->assertHeader('Clear-Site-Data', '"cache"');
    }

    /**
     * public/.htaccess sets the manifest MIME type and service worker headers.
     */
    public function test_apache_serves_manifest_and_worker_headers(): void
    {
        $htaccess = File::get(public_path('.htaccess'));

        $this->assertStringContainsString('AddType application/manifest+json .webmanifest', $htaccess);
        $this->assertStringContainsString('<Files "sw.js">', $htaccess);
        $this->assertStringContainsString('Service-Worker-Allowed', $htaccess);
        $this->assertMatchesRegularExpression('/Cache-Control "no-cache/', $htaccess);
    }

    /**
     * docs/DOCKER.md explains the HTTPS setup needed to install the app.
     */
    public function test_docker_docs_explain_https_for_installing(): void
    {
        $docs = File::get(base_path('docs/DOCKER.md'));

        $this->assertStringContainsString('## Install as an app & HTTPS', $docs);
        $this->assertStringContainsString('SESSION_SECURE_COOKIE', $docs);
        $this->assertStringContainsString('trustProxies', $docs);
    }
}
