<?php

namespace App\View\Composers;

use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Impersonation;
use App\Support\Navigation;
use App\Support\Roles;
use App\Support\Theme;
use App\Support\TourSteps;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Data for the app shell: layouts/app (topbar, user menu, notifications,
 * flash), components/sidebar (navigation) and my-work/partials/tabs (the
 * My Work tab strip, from $navigation->myWorkTabs()).
 *
 * Registered in AppServiceProvider. The shell data is built once per request
 * and kept on the request (the sidebar is included by the layout, and error
 * pages may render the layout again). Nothing is cached across requests.
 * HelpController also calls shell() directly to reuse the same Navigation.
 *
 * Collaborators: App\Support\Navigation (sidebar, badges, My Work tabs),
 * App\Support\TourSteps (quick tour), App\Support\Theme, SystemSetting
 * (demo / production mode) and App\Services\Impersonation ("Act as").
 */
class ShellComposer
{
    /** Request attribute that holds the shell data for this request. */
    public const ATTRIBUTE = 'bro360.shell';

    /** The current request: source of the user and holder of the per-request shell data. */
    public function __construct(private Request $request) {}

    /**
     * Stand-alone pages (no app shell) that only need the colour theme for
     * <html data-theme> and the inline theme script in partials/theme-head.
     */
    public const THEME_ONLY_VIEWS = ['auth.login', 'errors.layout', 'setup.layout', 'tasks.liaison'];

    /**
     * View composer entry point. Theme-only views get just the theme data;
     * shell views get the shared shell data, and layouts/app additionally
     * gets the flash switches and the page heading.
     */
    public function compose(View $view): void
    {
        if (in_array($view->name(), self::THEME_ONLY_VIEWS, true)) {
            $view->with($this->theme());

            return;
        }

        $view->with($this->shell());

        if ($view->name() === 'layouts.app') {
            $view->with($this->flash($view));
            $view->with($this->heading($view));
        }
    }

    /**
     * The page's one <h1>: its <x-page-header> (which marks the request
     * while the content section renders, before the layout), or else the
     * layout's fallback header built from the "page-title" (or "title")
     * and "page-description" sections. Section values are stored escaped,
     * so they are decoded here and escaped on output.
     *
     * @return array{hasPageHeader: bool, pageTitle: string, pageDescription: string|null}
     */
    private function heading(View $view): array
    {
        $factory = $view->getFactory();
        $plain = fn (string $section, string $default = ''): string => html_entity_decode(
            trim($factory->yieldContent($section, $default)),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8',
        );

        $title = $factory->hasSection('page-title') ? $plain('page-title') : $plain('title', config('bro360.brand.short'));
        $description = $factory->hasSection('page-description') ? $plain('page-description') : '';

        return [
            'hasPageHeader' => (bool) $this->request->attributes->get('bro360.page_header', false),
            'pageTitle' => $title !== '' ? $title : config('bro360.brand.short'),
            'pageDescription' => $description !== '' ? $description : null,
        ];
    }

    /**
     * Everything the shell prints, built once per request: the current user,
     * role and unit line, unread count and latest 5 notifications, global
     * search value, sidebar sections and Navigation instance, tour config,
     * system mode, "Act as" banner / permission and the theme. Reads the user
     * with role and office / division / unit names, notifications,
     * system_settings (mode), permissions (Gate checks) and, through
     * Navigation, the sidebar badge counts (task reviews, returned tasks,
     * overdue documents); writes nothing to the database.
     *
     * @return array<string, mixed>
     */
    public function shell(): array
    {
        $shell = $this->request->attributes->get(self::ATTRIBUTE);

        if (is_array($shell)) {
            return $shell;
        }

        /** @var User|null $user */
        $user = $this->request->user();

        $user?->loadMissing([
            'organizationalUnit:id,name',
            'division:id,name',
            'office:id,name',
        ]);

        $primaryRole = $user?->primaryRole();

        // The unit shown is the one the role is accountable for:
        // Sector (office) > Division > Section (organizational unit).
        $primaryUnit = match ($primaryRole) {
            Roles::SECTOR_HEAD => $user?->office?->name ?? $user?->division?->name,
            Roles::DIVISION_HEAD => $user?->division?->name ?? $user?->office?->name,
            default => $user?->organizationalUnit?->name
                ?? $user?->division?->name
                ?? $user?->office?->name,
        };

        $displayName = $user->name ?? 'User';

        $navigation = new Navigation($user, $this->request);

        $shell = [
            'currentUser' => $user,
            'primaryRole' => $primaryRole,
            'userContextLine' => collect([$primaryRole ?? 'No role assigned', $primaryUnit])->filter()->implode(' · '),
            'userDisplayName' => $displayName,
            'userInitial' => mb_strtoupper(mb_substr(trim($displayName) ?: 'U', 0, 1)),
            'unreadNotificationCount' => $user ? $user->unreadNotifications()->count() : 0,
            'latestNotifications' => $user ? $user->notifications()->latest()->take(5)->get() : collect(),
            'globalSearchValue' => $this->request->routeIs('search.index') && is_string($this->request->query('q'))
                ? $this->request->query('q')
                : '',
            'navSections' => $navigation->sections(),
            // Small label above the page in the topbar (the page's own
            // <h1> is its <x-page-header>, or the layout's fallback header).
            'moduleLabel' => $navigation->activeLabel(),
            // The same instance (memoised checks) for my-work/partials/tabs.
            'navigation' => $navigation,
            // Quick tour (public/js/tour.js), signed-in users only; layouts/app
            // prints it as <script type="application/json" id="tourConfig">.
            'tourConfig' => $user ? (new TourSteps($user, $navigation, $this->request))->config() : null,
            // Settings > System mode: the layout shows a DEMO MODE strip.
            'systemMode' => SystemSetting::mode(),
            'canManageSystem' => $user !== null && $navigation->canOpen('system.index', 'system.manage'),
            ...$this->theme(),
        ];

        // "Act as" another user (App\Services\Impersonation): the banner data
        // while acting (layouts/app, partials/acting-banner), else whether
        // the user menu offers "Act as…" (partials/act-as-dialog).
        $shell['actingAs'] = Impersonation::banner($user);
        $shell['canActAs'] = $shell['actingAs'] === null && Impersonation::canImpersonate($user);

        // While acting the tour never starts by itself and is not marked
        // as seen for the person.
        if ($shell['actingAs'] !== null && is_array($shell['tourConfig'])) {
            $shell['tourConfig']['autoStart'] = false;
            $shell['tourConfig']['completeUrl'] = null;
        }

        $this->request->attributes->set(self::ATTRIBUTE, $shell);

        return $shell;
    }

    /**
     * Light / dark theme (App\Support\Theme) for <html data-theme>, the
     * theme-color meta and the inline script in partials/theme-head.
     * uiThemeSaved is the signed-in user's choice (it wins over the
     * browser's localStorage); null for guests and while acting as someone
     * else ("Act as"), which use localStorage only.
     * Error pages may render before the session or without a database, so
     * a failure to read the user falls back to the guest default (light).
     *
     * @return array{uiTheme: string, uiThemeSaved: string|null, uiThemeColors: array<string, string>}
     */
    public function theme(): array
    {
        try {
            /** @var User|null $user */
            $user = $this->request->user();
            // While an administrator acts as someone else, the person's
            // saved theme is not applied: this browser's own choice
            // (localStorage) stays, and the switch saves nothing.
            $saved = $user && ! Impersonation::isActive() ? Theme::for($user) : null;
        } catch (\Throwable) {
            $saved = null;
        }

        return [
            'uiTheme' => $saved ?? Theme::LIGHT,
            'uiThemeSaved' => $saved,
            'uiThemeColors' => Theme::META_COLORS,
        ];
    }

    /**
     * Flash messages (<x-flash/>) are rendered once, at the top of the main
     * content. A page that still prints its own feedback turns this off:
     *
     *   @section('suppress_flash', true)       no layout flash at all
     *   @section('flash_summary', 'off')       messages only, no validation
     *                                          summary (page shows errors
     *                                          next to the fields)
     *
     * or passes $suppressFlash / $suppressFlashSummary = true to the view.
     *
     * @return array{layoutFlash: bool, layoutFlashSummary: bool}
     */
    private function flash(View $view): array
    {
        $factory = $view->getFactory();
        $data = $view->getData();

        return [
            'layoutFlash' => ! ($factory->hasSection('suppress_flash') || ($data['suppressFlash'] ?? false)),
            'layoutFlashSummary' => trim($factory->yieldContent('flash_summary')) !== 'off'
                && ! ($data['suppressFlashSummary'] ?? false),
        ];
    }
}
