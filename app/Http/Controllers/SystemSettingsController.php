<?php

namespace App\Http\Controllers;

use App\Models\SystemSetting;
use App\Services\IdGenerator;
use App\Services\SystemModeException;
use App\Services\SystemModeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Settings > System: the administrator page that switches BROMS between
 * Demo mode (sample organization, accounts and work for training) and
 * Production mode (empty system plus the setup wizard), and that edits the
 * control-number formats for documents, tasks and PAPs.
 *
 * Access: permission system.manage and the not-impersonating middleware,
 * both checked on the routes in routes/system.php (nothing is re-checked
 * here). All POST routes are throttled there as well (mode switches 6 per
 * minute, numbering 30 per minute); only GET /system is not.
 *
 * Collaborators: SystemModeService (counts, demo seeding, production wipe
 * and backup), SystemSetting (stored mode / setup state), IdGenerator
 * (numbering settings, validation and previews). numberingData() is also
 * used by SetupWizardController for its read-only Numbering step.
 */
class SystemSettingsController extends Controller
{
    /**
     * Sections of the System settings page. The tab strip appears once there
     * is more than one; each tab's data comes from tabData().
     *
     * @var array<string, array{label: string, view: string, description: string}>
     */
    public const TABS = [
        'mode' => [
            'label' => 'System mode',
            'view' => 'system.partials.mode',
            'description' => 'Choose how BROMS runs: Demo mode for training with sample data, or Production for real work.',
        ],
        'numbering' => [
            'label' => 'Numbering',
            'view' => 'system.partials.numbering',
            'description' => 'Choose how control numbers look for documents, tasks and PAPs.',
        ],
    ];

    /** Shown when config bro360.demo_password (env DEMO_USER_PASSWORD) is empty; used by demo() and the Mode tab. */
    private const DEMO_PASSWORD_MISSING = 'The demo accounts have no password set yet. Ask IT to set DEMO_USER_PASSWORD in the server settings (.env), then load the demo data.';

    /**
     * GET /system (route system.index): render the System settings page with
     * the tab named in ?tab=, falling back to the first tab for a missing or
     * unknown value. Read-only; returns the system.index view with the tab
     * list plus that tab's data from tabData().
     */
    public function index(Request $request, SystemModeService $service): View
    {
        $tab = $request->query('tab');
        $tab = is_string($tab) && isset(self::TABS[$tab]) ? $tab : array_key_first(self::TABS);

        return view('system.index', [
            'tabs' => self::TABS,
            'tab' => $tab,
            ...$this->tabData($tab, $service),
        ]);
    }

    /**
     * POST /system/demo (route system.demo): seed the reference and demo data
     * and switch to Demo mode via SystemModeService::enableDemo(). Refused
     * when already in Demo mode, when no demo password is configured, or when
     * the service reports a block (Production mode, or real work / set-up
     * records exist). Redirects back to system.index with a flash on success
     * and for every refusal; an unexpected seeder error is not caught here,
     * so the request fails with a server error instead.
     */
    public function demo(Request $request, SystemModeService $service): RedirectResponse
    {
        if (SystemSetting::isDemo()) {
            return redirect()->route('system.index')->with('info', 'BROMS is already in Demo mode.');
        }

        // Without it the demo accounts get a password nobody knows.
        if (! $this->demoPasswordSet()) {
            return redirect()->route('system.index')->with('error', self::DEMO_PASSWORD_MISSING);
        }

        try {
            $service->enableDemo($request->user());
        } catch (SystemModeException $e) {
            return redirect()->route('system.index')->with('error', $e->getMessage());
        }

        return redirect()
            ->route('system.index')
            ->with('success', 'Demo data loaded. BROMS is now in Demo mode: sign in with a demo account to practise.');
    }

    /**
     * POST /system/production (route system.production): empty the system and
     * start the setup wizard. Needs the word RESET and the person's current
     * password (checked here, not only in the browser), plus a confirmed
     * backup on any database other than SQLite (a file-based SQLite database
     * is copied to storage/backups automatically by the service; an
     * in-memory one is not backed up). If already in Production mode,
     * redirects back to system.index with an info flash.
     *
     * SystemModeService::switchToProduction() empties every table except
     * SystemModeService::KEEP_TABLES (access control, status lists, Drive
     * settings and connections, system settings, framework tables). It
     * deletes all other user accounts and their rows in the kept tables,
     * clears the kept account's sector, division, section and position
     * links, and deletes uploaded files. Validation errors go to the
     * "production" error bag.
     * On success redirects to setup.index with success / info / warning
     * flashes; on a SystemModeException redirects back to system.index.
     */
    public function production(Request $request, SystemModeService $service): RedirectResponse
    {
        if (SystemSetting::isProduction()) {
            return redirect()->route('system.index')->with('info', 'BROMS is already in Production mode.');
        }

        $needsBackup = $service->needsManualBackup();

        $request->validateWithBag('production', [
            'confirmation' => ['required', 'string', Rule::in(['RESET'])],
            'password' => ['required', 'string', 'current_password'],
            'backup_confirmed' => $needsBackup ? ['accepted'] : ['nullable'],
        ], [
            'confirmation.required' => 'Type RESET (in capital letters) to confirm.',
            'confirmation.in' => 'Type RESET (in capital letters) to confirm.',
            'password.required' => 'Enter your current password.',
            'password.current_password' => 'That is not your current password.',
            'backup_confirmed.accepted' => 'Make a backup of the database first, then tick this box.',
        ]);

        try {
            // The checkbox only counts where a manual backup is required;
            // on SQLite the service makes its own copy before wiping.
            $report = $service->switchToProduction($request->user(), $needsBackup ? $request->boolean('backup_confirmed') : false);
        } catch (SystemModeException $e) {
            return redirect()->route('system.index')->with('error', $e->getMessage());
        }

        $message = 'BROMS is now in Production mode. All data and '
            .$report['users_removed'].' '.Str::plural('other account', $report['users_removed']).' were removed. Set up your organization to start.';

        $redirect = redirect()->route('setup.index')->with('success', $message);

        if ($report['backup']) {
            $redirect->with('info', 'A backup of the old database was saved as '.basename($report['backup']).' in storage/backups.');
        }

        $warnings = [];

        // The kept account may be a demo login whose password every trainee
        // knows; it is now the only (real) administrator.
        if ($service->usesSharedDemoPassword($request->user())) {
            $warnings[] = 'You are signed in with a demo account whose password other people know. Change your password now (My profile).';
        }

        if ($report['files_failed'] > 0) {
            $warnings[] = 'Some uploaded files could not be deleted. Ask IT to empty the storage folders by hand.';
        }

        if ($warnings !== []) {
            $redirect->with('warning', $warnings);
        }

        return $redirect;
    }

    /**
     * POST /system/numbering/{entity} (route system.numbering.update): save
     * the prefix, number format and reset rule for one kind of record (an
     * IdGenerator::ENTITIES key; unknown keys give 404). New records only:
     * numbers already given keep their old format (they are stored).
     *
     * Writes the numbering.{entity}.* keys in system_settings through
     * IdGenerator::save(). Errors go to a per-entity bag (numbering_{entity})
     * so each form on the Numbering tab shows only its own messages. Redirects
     * back to that entity's form on the Numbering tab.
     *
     * @throws ValidationException when the input or the format is invalid
     */
    public function updateNumbering(Request $request, string $entity): RedirectResponse
    {
        abort_unless(isset(IdGenerator::ENTITIES[$entity]), 404);

        $bag = 'numbering_'.$entity;
        $label = IdGenerator::ENTITIES[$entity]['label'];
        $back = route('system.index', ['tab' => 'numbering']).'#numbering-'.$entity;

        $validator = Validator::make($request->all(), [
            'prefix' => ['nullable', 'string', 'max:'.IdGenerator::MAX_PREFIX],
            'template' => ['required', 'string', 'max:'.IdGenerator::MAX_TEMPLATE],
            'reset' => ['required', 'string', Rule::in(array_keys(IdGenerator::RESETS))],
        ], [
            'prefix.max' => 'The prefix can be at most '.IdGenerator::MAX_PREFIX.' characters.',
            'template.required' => 'Enter a number format, for example {PREFIX}-{YYYY}-{SEQ:4}.',
            'template.max' => 'The format can be at most '.IdGenerator::MAX_TEMPLATE.' characters.',
            'reset.required' => 'Choose when the running number starts again at 1.',
            'reset.in' => 'Choose when the running number starts again at 1.',
        ]);

        // Back to this kind of record's form, with the errors in its own bag.
        if ($validator->fails()) {
            throw (new ValidationException($validator))->errorBag($bag)->redirectTo($back);
        }

        $input = $validator->validated();
        $prefix = (string) ($input['prefix'] ?? '');

        // Format-level checks the basic rules above cannot express: known
        // tokens and allowed characters only, a {SEQ} part with a valid digit
        // count, the year/month a reset rule needs, and a result that fits
        // the column the number is stored in.
        if ($errors = IdGenerator::validate($entity, $prefix, $input['template'], $input['reset'])) {
            throw ValidationException::withMessages($errors)->errorBag($bag)->redirectTo($back);
        }

        IdGenerator::save($entity, $prefix, $input['template'], $input['reset']);

        return redirect()->to($back)->with(
            'success',
            "Number format for {$label} saved. The next one will be ".IdGenerator::example($entity).'. Numbers already given stay as they are.'
        );
    }

    /** True when config bro360.demo_password (env DEMO_USER_PASSWORD) holds a non-empty string. */
    private function demoPasswordSet(): bool
    {
        $password = config('bro360.demo_password');

        return is_string($password) && $password !== '';
    }

    /**
     * Data for system/partials/numbering (also shown read-only in the setup
     * wizard's Numbering step, via SetupWizardController). For each
     * IdGenerator entity: current and default settings, whether it is still
     * on the defaults, a preview of the next number and the column length
     * limit ("max"); plus the token, reset-rule and preview-value lists the
     * form needs. Keys: numbering, numberingTokens, numberingResets,
     * numberingValues.
     *
     * @return array<string, mixed>
     */
    public static function numberingData(): array
    {
        // Previews use the signed-in person's division so {DIV} formats show
        // a realistic next number.
        $division = auth()->user()?->division_id;
        $entities = [];

        foreach (IdGenerator::ENTITIES as $key => $meta) {
            $entities[$key] = [
                'label' => $meta['label'],
                'settings' => IdGenerator::settings($key),
                'defaults' => IdGenerator::defaults($key),
                'isDefault' => IdGenerator::isDefault($key),
                'next' => IdGenerator::peek($key, ['division' => $division]),
                'nextNumber' => IdGenerator::peekNumber($key, ['division' => $division]),
                'max' => $meta['max'],
            ];
        }

        return [
            'numbering' => $entities,
            'numberingTokens' => IdGenerator::TOKENS,
            'numberingResets' => IdGenerator::RESETS,
            'numberingValues' => IdGenerator::previewValues(),
        ];
    }

    /**
     * View data for one tab of the System settings page, so only the open
     * tab's queries run. "mode" gathers the current mode, record counts and
     * the reasons a switch is or is not allowed; "numbering" delegates to
     * numberingData().
     *
     * @return array<string, mixed>
     */
    private function tabData(string $tab, SystemModeService $service): array
    {
        return match ($tab) {
            'mode' => [
                'realWork' => $service->realWorkCount(),
                'demoPasswordSet' => $this->demoPasswordSet(),
                'demoPasswordMissing' => self::DEMO_PASSWORD_MISSING,
                'mode' => SystemSetting::mode(),
                'modeLabel' => SystemSetting::modeLabel(),
                'counts' => $service->counts(),
                'demoBlocked' => $service->demoBlockedReason(),
                'needsManualBackup' => $service->needsManualBackup(),
                'needsSetup' => SystemSetting::needsSetup(),
                'setupCompletedAt' => SystemSetting::setupCompletedAt(),
            ],
            'numbering' => self::numberingData(),
            default => [],
        };
    }
}
