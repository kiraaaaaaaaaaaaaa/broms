<?php

namespace Tests\Feature;

use App\Support\Theme;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Dark mode (plan Step 17): users.theme per account (light is the default,
 * never the computer's own setting), the "Dark mode" switch in the user
 * menu and My profile > Appearance (ProfileController@theme), the inline
 * head script in every layout (partials/theme-head), and the CSS rules:
 * dark tokens are screen-only (print stays light) and module CSS uses
 * tokens instead of hard-coded colours.
 *
 * Fixtures: ReportTestCase.
 */
class ThemeTest extends ReportTestCase
{
    // A line from the inline theme-head script, used to find it in a page.
    private const SCRIPT_MARKER = "localStorage.setItem('bro360.theme', saved)";

    /**
     * Asserts the <html> tag carries data-theme and returns its value (light or dark).
     */
    private function htmlTag(string $html): string
    {
        $this->assertMatchesRegularExpression('/<html lang="en" data-theme="(light|dark)">/', $html);
        preg_match('/<html lang="en" data-theme="(light|dark)">/', $html, $match);

        return $match[1];
    }

    public function test_users_table_has_a_theme_column(): void
    {
        $this->assertTrue(Schema::hasColumn('users', 'theme'));
    }

    /**
     * A null users.theme renders light; the head script and the user-menu switch get the saved value.
     */
    public function test_light_is_the_default_for_a_new_account(): void
    {
        $this->assertNull($this->staff->fresh()->theme);

        $html = $this->actingAs($this->staff)->get(route('dashboard'))->assertOk()->getContent();

        $this->assertSame('light', $this->htmlTag($html));
        $this->assertStringContainsString('<meta name="theme-color" content="'.Theme::META_COLORS['light'].'">', $html);
        $this->assertStringContainsString(self::SCRIPT_MARKER, $html);
        // The saved value for a signed-in user is passed to the script.
        $this->assertStringContainsString('})(document.documentElement, "light",', $html);
        // Never follows the computer's own setting.
        $this->assertStringNotContainsString('prefers-color-scheme', $html);

        // User menu switch: a real button, labelled, not pressed.
        $this->assertMatchesRegularExpression(
            '/<button type="button"\s+class="user-menu__item theme-toggle"\s+data-theme-toggle\s+data-theme-url="'.preg_quote(route('profile.theme'), '/').'"\s+aria-pressed="false">/',
            $html
        );
        $this->assertStringContainsString('<span>Dark mode</span>', $html);
        $this->assertStringContainsString(asset('js/theme.js').'?v=', $html);
    }

    /**
     * The user-menu switch (PATCH JSON) saves dark per account; light is stored as null.
     */
    public function test_switching_saves_per_account_as_json(): void
    {
        $this->actingAs($this->staff)
            ->patchJson(route('profile.theme'), ['theme' => 'dark'])
            ->assertOk()
            ->assertExactJson(['theme' => 'dark']);

        $this->assertSame('dark', $this->staff->fresh()->theme);

        $html = $this->actingAs($this->staff)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertSame('dark', $this->htmlTag($html));
        $this->assertStringContainsString('<meta name="theme-color" content="'.Theme::META_COLORS['dark'].'">', $html);
        $this->assertStringContainsString('})(document.documentElement, "dark",', $html);
        $this->assertMatchesRegularExpression('/data-theme-toggle\s+data-theme-url="[^"]+"\s+aria-pressed="true"/', $html);

        // Other accounts (shared office PCs) keep their own choice.
        $other = $this->actingAs($this->divisionHead)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertSame('light', $this->htmlTag($other));
        $this->assertNull($this->divisionHead->fresh()->theme);

        // Back to light: stored as null (the default).
        $this->actingAs($this->staff)
            ->patchJson(route('profile.theme'), ['theme' => 'light'])
            ->assertOk()
            ->assertExactJson(['theme' => 'light']);

        $this->assertNull($this->staff->fresh()->theme);
    }

    /**
     * Only "light" or "dark" is accepted.
     */
    public function test_the_theme_is_validated(): void
    {
        foreach ([['theme' => 'blue'], ['theme' => ''], [], ['theme' => ['dark']]] as $payload) {
            $this->actingAs($this->staff)
                ->patchJson(route('profile.theme'), $payload)
                ->assertStatus(422)
                ->assertJsonValidationErrors('theme');
        }

        $this->assertNull($this->staff->fresh()->theme);
    }

    /**
     * Guests are refused, and profile.theme is a PATCH route in the web (CSRF) and auth middleware.
     */
    public function test_guests_cannot_save_a_theme_and_the_route_needs_csrf(): void
    {
        $this->patchJson(route('profile.theme'), ['theme' => 'dark'])->assertUnauthorized();
        $this->patch(route('profile.theme'), ['theme' => 'dark'])->assertRedirect(route('login'));

        // The route is in the web group (CSRF checked outside tests).
        $route = app('router')->getRoutes()->getByName('profile.theme');
        $this->assertContains('PATCH', $route->methods());
        $this->assertContains('web', $route->gatherMiddleware());
        $this->assertContains('auth', $route->gatherMiddleware());
    }

    /**
     * My profile > Appearance posts a normal form and redirects back with a flash.
     */
    public function test_profile_appearance_form_works_without_javascript(): void
    {
        $html = $this->actingAs($this->staff)->get(route('profile.show'))->assertOk()->getContent();

        $this->assertStringContainsString('action="'.route('profile.theme').'"', $html);
        $this->assertStringContainsString('data-theme-form', $html);
        $this->assertMatchesRegularExpression('/<input type="radio" name="theme" value="light" checked>/', $html);
        $this->assertMatchesRegularExpression('/<input type="radio" name="theme" value="dark"\s*>/', $html);
        $this->assertStringContainsString('<legend>Colour theme</legend>', $html);

        $this->actingAs($this->staff)
            ->from(route('profile.show'))
            ->patch(route('profile.theme'), ['theme' => 'dark'])
            ->assertRedirect(route('profile.show'))
            ->assertSessionHas('success', 'Dark mode is on.');

        $this->assertSame('dark', $this->staff->fresh()->theme);

        $html = $this->actingAs($this->staff)->get(route('profile.show'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<input type="radio" name="theme" value="dark" checked>/', $html);

        $this->actingAs($this->staff)
            ->from(route('profile.show'))
            ->patch(route('profile.theme'), ['theme' => 'purple'])
            ->assertRedirect(route('profile.show'))
            ->assertSessionHasErrorsIn('theme', 'theme');
    }

    /**
     * Guests have no saved theme; the sign-in page switch only uses localStorage.
     */
    public function test_guests_default_to_light_and_use_this_browsers_choice(): void
    {
        $html = $this->get(route('login'))->assertOk()->getContent();

        $this->assertSame('light', $this->htmlTag($html));
        $this->assertStringContainsString(self::SCRIPT_MARKER, $html);
        $this->assertStringContainsString("theme = localStorage.getItem('bro360.theme');", $html);
        // No saved account value for a guest: localStorage only.
        $this->assertStringContainsString('})(document.documentElement, null,', $html);
        $this->assertStringContainsString('<meta name="theme-color" content="'.Theme::META_COLORS['light'].'">', $html);

        // The sign-in page is always light: no switch, and the theme is forced
        // without touching this browser's saved choice.
        $this->assertStringNotContainsString('data-theme-toggle', $html);
        $this->assertStringNotContainsString('data-theme-url', $html);
        $this->assertStringContainsString(', "light");', $html);
    }

    /**
     * The script runs before the first stylesheet on guest, app and error pages,
     * and every stand-alone layout and offline.html set data-theme.
     */
    public function test_the_inline_theme_script_is_in_every_layout(): void
    {
        // The script runs in <head>, before the first stylesheet.
        $html = $this->get(route('login'))->getContent();
        $this->assertLessThan(strpos($html, 'rel="stylesheet"'), strpos($html, self::SCRIPT_MARKER));

        $html = $this->actingAs($this->staff)->get(route('dashboard'))->getContent();
        $this->assertLessThan(strpos($html, 'rel="stylesheet"'), strpos($html, self::SCRIPT_MARKER));

        // Error pages use the signed-in user's choice too.
        $this->staff->forceFill(['theme' => 'dark'])->save();
        $html = $this->actingAs($this->staff)->get(route('users.index'))->assertForbidden()->getContent();
        $this->assertSame('dark', $this->htmlTag($html));
        $this->assertStringContainsString(self::SCRIPT_MARKER, $html);

        $html = $this->actingAs($this->staff)->get('/this-page-does-not-exist')->assertNotFound()->getContent();
        $this->assertStringContainsString(self::SCRIPT_MARKER, $html);

        // Every stand-alone layout includes the head partial (theme-head
        // comes in through pwa-head) and puts data-theme on <html>.
        $this->assertStringContainsString("@include('partials.theme-head')", File::get(resource_path('views/partials/pwa-head.blade.php')));

        foreach (['layouts/app', 'auth/login', 'errors/layout', 'setup/layout', 'tasks/liaison'] as $layout) {
            $source = File::get(resource_path("views/{$layout}.blade.php"));
            if ($layout === 'auth/login') {
                // The sign-in page is always light.
                $this->assertStringContainsString("@include('partials.pwa-head', ['forceTheme' => 'light'])", $source, $layout);
                $this->assertStringContainsString('<html lang="en" data-theme="light">', $source, $layout);

                continue;
            }
            $this->assertStringContainsString("@include('partials.pwa-head')", $source, $layout);
            $this->assertStringContainsString('<html lang="en" data-theme="{{ $uiTheme ?? \'light\' }}">', $source, $layout);
        }

        // The offline page (no server) reads this browser's choice itself.
        $offline = File::get(public_path('offline.html'));
        $this->assertStringContainsString("localStorage.getItem('bro360.theme')", $offline);
        $this->assertStringContainsString(':root[data-theme="dark"]', $offline);
    }

    /**
     * Scans public/css: every [data-theme="dark"] rule is inside @media screen,
     * or is a print rule forcing the light colour scheme.
     */
    public function test_dark_tokens_are_screen_only_so_print_stays_light(): void
    {
        $base = File::get(public_path('css/base.css'));

        $this->assertMatchesRegularExpression('/@media screen \{\s*:root\[data-theme="dark"\] \{/', $base);
        $this->assertMatchesRegularExpression('/@media print \{\s*:root\[data-theme="dark"\] \{\s*color-scheme: light;/', $base);

        // Every dark rule in every stylesheet sits inside @media screen.
        foreach (File::glob(public_path('css/*.css')) as $path) {
            $css = preg_replace('#/\*.*?\*/#s', '', File::get($path));
            $offset = 0;

            while (($pos = strpos($css, '[data-theme="dark"]', $offset)) !== false) {
                $before = substr($css, 0, $pos);
                $screen = strrpos($before, '@media screen');
                $print = strrpos($before, '@media print');

                // Inside the nearest @media screen block, or a print block
                // that only forces the light colour scheme.
                $this->assertTrue(
                    $screen !== false && ($print === false || $screen > $print) || ($print !== false && str_contains(substr($css, $pos, 80), 'color-scheme: light')),
                    basename($path).': dark rule outside @media screen'
                );
                $offset = $pos + 1;
            }
        }
    }

    /**
     * Every colour custom property in :root of base.css and shell.css is redefined for dark mode.
     */
    public function test_every_colour_token_has_a_dark_value(): void
    {
        foreach (['base.css', 'shell.css'] as $file) {
            $css = File::get(public_path("css/{$file}"));

            preg_match('/^:root \{(.*?)^\}/ms', $css, $light);
            preg_match('/:root\[data-theme="dark"\] \{(.*?)\n    \}/s', $css, $dark);
            $this->assertNotEmpty($light, $file);
            $this->assertNotEmpty($dark, $file);

            preg_match_all('/(--[a-z0-9-]+):\s*(#[0-9a-f]{3,8}|rgba?\()/i', $light[1], $colours);
            preg_match_all('/(--[a-z0-9-]+):/', $dark[1], $darkNames);

            $this->assertNotEmpty($colours[1], $file);
            $this->assertSame([], array_values(array_diff($colours[1], $darkNames[1])), "{$file}: colour tokens without a dark value");
        }
    }

    /**
     * Outside token definitions and var() fallbacks, no stylesheet line holds a literal colour.
     */
    public function test_stylesheets_use_tokens_instead_of_hard_coded_colours(): void
    {
        foreach (File::glob(public_path('css/*.css')) as $path) {
            $css = preg_replace('#/\*.*?\*/#s', '', File::get($path));
            $lines = explode("\n", $css);

            foreach ($lines as $number => $line) {
                // Token definitions (custom properties) may hold raw colours.
                if (preg_match('/^\s*--[a-z0-9-]+\s*:/i', $line)) {
                    continue;
                }

                // Fallbacks inside var() are allowed (the print view loads
                // reports.css without the core stylesheets).
                $line = preg_replace('/var\(--[a-z0-9-]+,[^)]*\)+/i', 'var()', $line);

                $this->assertDoesNotMatchRegularExpression(
                    '/#[0-9a-f]{3,8}\b|\b(rgba?|hsla?)\(|:\s*(white|black)\s*(;|!)/i',
                    $line,
                    basename($path).':'.($number + 1).' hard-coded colour: '.trim($line)
                );
            }
        }
    }

    /**
     * Dialog ::backdrop rules give var(--overlay) a literal rgba() fallback.
     */
    public function test_dialog_backdrops_dim_the_page_in_browsers_without_backdrop_custom_properties(): void
    {
        foreach (['components.css' => '.x-modal::backdrop', 'dialog.css' => '.bro-dialog::backdrop'] as $file => $selector) {
            $css = File::get(public_path('css/'.$file));
            $this->assertMatchesRegularExpression(
                '/'.preg_quote($selector, '/').'\s*\{[^}]*background:\s*var\(--overlay,\s*rgba\(/',
                $css,
                $file.': '.$selector.' needs a literal fallback inside var(--overlay, …)'
            );
        }
    }

    /**
     * Computes WCAG contrast ratios between the dark chart colours and the dark backgrounds.
     */
    public function test_dark_chart_fills_reach_3_to_1_against_the_surface_and_the_empty_bar(): void
    {
        $css = File::get(public_path('css/base.css'));
        preg_match('/:root\[data-theme="dark"\]\s*\{(.*?)\n    \}/s', $css, $block);
        $this->assertNotEmpty($block);

        preg_match_all('/(--[a-z0-9-]+):\s*(#[0-9a-f]{6})\s*;/i', $block[1], $pairs, PREG_SET_ORDER);
        $tokens = [];
        foreach ($pairs as $pair) {
            $tokens[$pair[1]] = $pair[2];
        }

        $luminance = function (string $hex): float {
            $channels = array_map(function ($i) use ($hex) {
                $v = hexdec(substr($hex, $i, 2)) / 255;

                return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
            }, [1, 3, 5]);

            return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
        };
        $ratio = function (string $a, string $b) use ($luminance): float {
            [$x, $y] = [$luminance($a), $luminance($b)];

            return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
        };

        foreach (['--chart-pending', '--chart-progress', '--chart-revision', '--chart-hold', '--chart-cancelled'] as $fill) {
            $this->assertArrayHasKey($fill, $tokens);
            foreach (['--white', '--surface-soft', '--border-soft'] as $ground) {
                $this->assertArrayHasKey($ground, $tokens);
                $this->assertGreaterThanOrEqual(3.0, $ratio($tokens[$fill], $tokens[$ground]), "{$fill} on {$ground}");
            }
        }
    }

    /**
     * FullCalendar's --fc-* variables map to the app's colour tokens.
     */
    public function test_fullcalendar_is_themed_from_tokens(): void
    {
        $css = File::get(public_path('css/components.css'));

        foreach (['--fc-page-bg-color: var(--surface)', '--fc-border-color: var(--border)', '--fc-today-bg-color: var(--surface-soft)'] as $rule) {
            $this->assertStringContainsString($rule, $css);
        }
    }
}
