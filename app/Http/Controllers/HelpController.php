<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Navigation;
use App\View\Composers\ShellComposer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The User's Guide (/help) and the quick tour's state.
 *
 * Every signed-in user may open the guide; its sections follow the same
 * rules as the sidebar (App\Support\Navigation), so nobody reads about a
 * screen they cannot open. The tour state only ever changes the signed-in
 * user's own account.
 */
class HelpController extends Controller
{
    /**
     * The User's Guide page. Works out which guide sections to show from
     * the sidebar's Navigation (same permission checks), plus the Settings
     * items the user can reach and whether they may act as another user.
     *
     * Route: GET /help (help.index), any signed-in user. Returns the
     * "help.index" view.
     */
    public function index(Request $request): View
    {
        // The same Navigation instance the layout uses (memoised checks).
        /** @var Navigation $navigation */
        $navigation = (new ShellComposer($request))->shell()['navigation'];
        $items = $navigation->items();

        $settings = collect($navigation->sections())->firstWhere('key', 'settings');
        $settingsItems = collect($settings['groups'] ?? [])->flatMap(fn (array $group) => $group['items'])->values();

        return view('help.index', [
            'show' => [
                'myTasks' => $navigation->showsMyTasks(),
                'reviews' => $navigation->showsActionCenter(),
                'paps' => isset($items['paps']),
                'activities' => isset($items['activities']),
                'tasks' => isset($items['tasks']),
                'calendar' => isset($items['calendar']),
                'documents' => isset($items['documents']),
                'reports' => isset($items['reports']),
                // PAP, activity and task pages (tabs, Next step, review steps).
                'detailPages' => isset($items['paps']) || isset($items['activities']) || isset($items['tasks']) || $navigation->showsMyTasks(),
                'admin' => $settingsItems->isNotEmpty(),
                // "Act as another user": same gate as the user-menu item.
                'actAs' => $request->user()->can('users.impersonate'),
            ],
            'settingsItems' => $settingsItems,
        ]);
    }

    /**
     * The tour was finished or skipped (public/js/tour.js). Keeps the first
     * date, so taking the tour again does not change it. 204, no body.
     *
     * Route: POST /help/tour/complete (help.tour.complete); blocked while
     * acting as another user, throttled. Writes users.tour_completed_at.
     */
    public function completeTour(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->tour_completed_at === null) {
            $user->forceFill(['tour_completed_at' => now()])->save();
        }

        return response()->json(null, 204);
    }

    /**
     * "Show me the tour again" (profile page): clears the date and opens the
     * home page with the tour running.
     *
     * Route: POST /help/tour/reset (help.tour.reset); blocked while acting
     * as another user, throttled. Redirects to /dashboard?tour=1.
     */
    public function resetTour(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $user->forceFill(['tour_completed_at' => null])->save();

        return redirect()->route('dashboard', ['tour' => 1]);
    }
}
