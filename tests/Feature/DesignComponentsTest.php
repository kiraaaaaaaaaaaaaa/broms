<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/**
 * Design system foundation: <x-icon>, <x-flash>, <x-confirm>, <x-modal>,
 * <x-priority>, <x-panel>, <x-status kind="state">, <x-page-header>
 * additions, the icon map, the core and vendored CSS/font files, and the
 * Carbon display macros.
 *
 * Components are rendered in isolation with Blade::render(); no database
 * fixtures are used. Some tests read files under public/ directly.
 */
class DesignComponentsTest extends TestCase
{
    public function test_icon_by_concept_is_solid_fixed_width_and_hidden(): void
    {
        $html = Blade::render('<x-icon concept="edit" />');

        $this->assertStringContainsString('<i class="fa-solid fa-pen fa-fw" aria-hidden="true"></i>', $html);
        $this->assertStringNotContainsString('visually-hidden', $html);
    }

    public function test_icon_by_name_with_label_renders_hidden_text(): void
    {
        $html = Blade::render('<x-icon name="trash-can" label="Delete PAP-T-001" class="extra" />');

        $this->assertStringContainsString('class="fa-solid fa-trash-can fa-fw extra" aria-hidden="true"', $html);
        $this->assertStringContainsString('<span class="visually-hidden">Delete PAP-T-001</span>', $html);
    }

    // An unmapped concept is used as the icon name; names are lower-cased, stripped to [a-z0-9-] and lose a leading "fa-".
    public function test_icon_unknown_concept_falls_back_to_name_and_strips_unsafe_text(): void
    {
        $this->assertStringContainsString('fa-solid fa-anchor', Blade::render('<x-icon concept="anchor" />'));
        $this->assertStringContainsString('fa-solid fa-pen ', Blade::render('<x-icon name="fa-pen" />'));
        $unsafe = Blade::render('<x-icon name="alert&quot;><script>xss" />');
        $this->assertStringContainsString('fa-solid fa-alertquotscriptxss fa-fw', $unsafe);
        $this->assertStringNotContainsString('<script', $unsafe);
    }

    // Every icon named in config/icons.php must exist in the vendored Font Awesome 6 Free CSS.
    public function test_every_mapped_icon_exists_in_the_vendored_font_awesome(): void
    {
        $css = file_get_contents(public_path('vendor/fontawesome/css/fontawesome.min.css'));
        $this->assertNotFalse($css);

        $concepts = collect(config('icons'))->collapse();
        $this->assertGreaterThan(80, $concepts->count());

        foreach ($concepts as $concept => $icon) {
            $this->assertMatchesRegularExpression(
                '/\.fa-'.preg_quote($icon, '/').'[,{]/',
                $css,
                "Icon concept [{$concept}] maps to [{$icon}], which Font Awesome 6 Free does not have."
            );
        }

        $this->assertSame('pen', $concepts['edit']);
        $this->assertSame('trash-can', $concepts['delete']);
        $this->assertSame('clipboard-list', $concepts['paps']);
        $this->assertSame('inbox', $concepts['received']);
    }

    public function test_vendored_assets_exist(): void
    {
        foreach ([
            'vendor/fontawesome/css/fontawesome.min.css',
            'vendor/fontawesome/css/solid.min.css',
            'vendor/fontawesome/webfonts/fa-solid-900.woff2',
            'vendor/public-sans/public-sans.css',
            'vendor/public-sans/files/public-sans-latin-400-normal.woff2',
            'vendor/public-sans/files/public-sans-latin-600-normal.woff2',
            'vendor/public-sans/files/public-sans-latin-700-normal.woff2',
        ] as $path) {
            $this->assertFileExists(public_path($path));
        }

        $this->assertStringContainsString('font-display: swap', file_get_contents(public_path('vendor/public-sans/public-sans.css')));
    }

    // The design tokens live in a single :root block, and rules removed in the clean-up stay removed.
    public function test_core_css_has_one_root_block_and_no_removed_rules(): void
    {
        // app.css was split into base / legacy / components (same cascade order).
        $this->assertFileDoesNotExist(public_path('css/app.css'));
        $this->assertSame(1, preg_match_all('/:root\s*\{/', file_get_contents(public_path('css/base.css'))));
        $this->assertStringContainsString('DESIGN SYSTEM', file_get_contents(public_path('css/components.css')));

        $css = $this->coreCss();

        $this->assertSame(1, preg_match_all('/:root\s*\{/', $css));
        $this->assertStringContainsString('--muted: #5c6b62;', $css);
        $this->assertStringContainsString('--border-strong: #8a978f;', $css);
        $this->assertStringContainsString("--font-sans: 'Public Sans'", $css);
        $this->assertStringNotContainsString('max-width: 150px', $css);
        $this->assertStringNotContainsString('min-height: 230px', $css);
        $this->assertStringNotContainsString('.welcome-banner', $css);
        $this->assertStringNotContainsString('.circular-progress', $css);
        $this->assertDoesNotMatchRegularExpression('/font-weight:\s*(650|750)\b/', $css);
        $this->assertStringContainsString('DESIGN SYSTEM', $css);
    }

    public function test_flash_renders_session_messages_with_roles_and_dismiss(): void
    {
        session()->flash('success', 'PAP saved.');
        session()->flash('error', 'Could not route the document.');

        $html = Blade::render('<x-flash />');

        $this->assertStringContainsString('class="x-flash x-flash--success" role="status"', $html);
        $this->assertStringContainsString('PAP saved.', $html);
        $this->assertStringContainsString('class="x-flash x-flash--error" role="alert"', $html);
        $this->assertStringContainsString('aria-label="Dismiss message"', $html);
        $this->assertStringContainsString('fa-circle-check', $html);
        $this->assertSame(2, substr_count($html, 'data-flash-dismiss aria-label'));

        // Messages present at load are re-inserted so screen readers announce them.
        $this->assertStringContainsString("querySelectorAll('[data-x-flash] .x-flash__body:not([data-flash-announced])')", $html);
        $this->assertStringContainsString("document.addEventListener('DOMContentLoaded', announceFlash)", $html);
    }

    public function test_flash_renders_validation_summary_and_nothing_when_empty(): void
    {
        $this->assertSame('', trim(Blade::render('<x-flash />')));

        $bag = (new ViewErrorBag)->put('default', new MessageBag([
            'name' => ['Enter a name.'],
            'code' => ['Enter a code.', 'Enter a code.'],
        ]));

        // ShareErrorsFromSession shares $errors with every view.
        view()->share('errors', $bag);

        $html = Blade::render('<x-flash />');
        $this->assertStringContainsString('role="alert"', $html);
        $this->assertStringContainsString('Fix these 2 problems and try again:', $html);
        $this->assertStringContainsString('<li>Enter a name.</li>', $html);
        $this->assertSame(1, substr_count($html, '<li>Enter a code.</li>'));

        $this->assertSame('', trim(Blade::render('<x-flash :summary="false" />')));
    }

    public function test_flash_escapes_message_text(): void
    {
        session()->flash('warning', '<b>Due</b> soon');

        $html = Blade::render('<x-flash />');
        $this->assertStringContainsString('&lt;b&gt;Due&lt;/b&gt; soon', $html);
        $this->assertStringContainsString('x-flash--warning" role="alert"', $html);
    }

    public function test_confirm_renders_a_dialog_confirmed_form(): void
    {
        $html = Blade::render(
            '<x-confirm action="/tasks/5" method="DELETE" label="Delete" confirm-label="Confirm: delete TSK-2026-0005" description="The task leaves every list." icon="delete" />'
        );

        $this->assertStringContainsString('<form method="POST" action="/tasks/5"', $html);
        $this->assertStringContainsString('data-x-confirm', $html);
        // public/js/dialog.js reads these (declarative data-confirm).
        $this->assertMatchesRegularExpression('/\sdata-confirm\s/', $html);
        $this->assertStringContainsString('data-confirm-title="Delete TSK-2026-0005?"', $html);
        $this->assertStringContainsString('data-confirm-text="The task leaves every list."', $html);
        $this->assertStringContainsString('data-confirm-tone="danger"', $html);
        $this->assertStringContainsString('data-confirm-button="Delete"', $html);
        $this->assertStringContainsString('name="_method" value="DELETE"', $html);
        $this->assertStringContainsString('name="_token"', $html);
        $this->assertStringContainsString('class="btn btn--danger btn--sm x-confirm__submit"', $html);
        $this->assertStringContainsString('<span class="x-confirm__label">Delete</span>', $html);
        $this->assertStringContainsString('fa-trash-can', $html);
        // No inline "press twice" script, no native confirm().
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('x-confirm__cancel', $html);
        $this->assertStringNotContainsString('confirm(', str_replace(['x-confirm', 'data-confirm'], '', $html));
    }

    // Without method, description or type-to-confirm: a plain POST form, and tone "secondary" maps to a warning confirm.
    public function test_confirm_defaults_and_post_method(): void
    {
        $html = Blade::render('<x-confirm action="/users/3/status" label="Deactivate" tone="secondary" size="md" />');

        $this->assertStringContainsString('data-confirm-title="Deactivate?"', $html);
        $this->assertStringContainsString('data-confirm-tone="warning"', $html);
        $this->assertStringNotContainsString('data-confirm-text', $html);
        $this->assertStringNotContainsString('data-confirm-type', $html);
        $this->assertStringNotContainsString('name="_method"', $html);
        $this->assertStringContainsString('class="btn btn--secondary  x-confirm__submit"', $html);
    }

    public function test_modal_is_a_labelled_dialog_with_close_button(): void
    {
        $html = Blade::render(
            '<x-modal id="add-fund-source" title="Add fund source" description="Funds for PAPs." :open="true">'
            .'<form id="f"></form><x-slot:footer><button type="submit" form="f">Save fund source</button></x-slot:footer>'
            .'</x-modal>'
        );

        $this->assertStringContainsString('<dialog id="add-fund-source"', $html);
        $this->assertStringContainsString('aria-labelledby="add-fund-source-title"', $html);
        $this->assertStringContainsString('aria-describedby="add-fund-source-description"', $html);
        $this->assertStringContainsString('<h2 class="x-modal__title" id="add-fund-source-title">Add fund source</h2>', $html);
        $this->assertStringContainsString('data-modal-close aria-label="Close add fund source"', $html);
        $this->assertStringContainsString('data-open-on-load', $html);
        $this->assertStringContainsString('<div class="x-modal__footer"><button type="submit" form="f">Save fund source</button></div>', $html);
        $this->assertStringContainsString('data-modal-open', $html);
        $this->assertStringContainsString('opener.focus()', $html);
    }

    public function test_priority_levels(): void
    {
        $this->assertStringContainsString('class="x-priority x-priority--normal" data-priority="normal">Normal</span>', Blade::render('<x-priority value="normal" />'));
        $this->assertStringContainsString('x-priority--low', Blade::render('<x-priority value="Low" />'));

        $high = Blade::render('<x-priority value="High" />');
        $this->assertStringContainsString('x-priority--high', $high);
        $this->assertStringContainsString('fa-arrow-up fa-fw" aria-hidden="true"', $high);

        $this->assertStringContainsString('x-priority--urgent" data-priority="urgent">Urgent</span>', Blade::render('<x-priority value="URGENT" />'));
        $this->assertStringContainsString('x-priority--blank" data-priority="blank">—</span>', Blade::render('<x-priority :value="null" />'));
    }

    public function test_panel_with_title_actions_footer_and_variant(): void
    {
        $html = Blade::render(
            '<x-panel id="linked-documents" title="Linked documents" description="Routed with this task." variant="action">'
            .'<x-slot:actions><a href="/documents/create">Link document</a></x-slot:actions>'
            .'<p>Body</p>'
            .'<x-slot:footer><a href="/documents">View all documents</a></x-slot:footer>'
            .'</x-panel>'
        );

        $this->assertStringContainsString('id="linked-documents"', $html);
        $this->assertStringContainsString('class="panel panel--action"', $html);
        $this->assertStringContainsString('aria-labelledby="linked-documents-title"', $html);
        $this->assertStringContainsString('<h3 class="panel__title" id="linked-documents-title">Linked documents</h3>', $html);
        $this->assertStringContainsString('<p class="panel__description">Routed with this task.</p>', $html);
        $this->assertStringContainsString('<div class="panel__actions"><a href="/documents/create">Link document</a></div>', $html);
        $this->assertStringContainsString('<footer class="panel__footer"><a href="/documents">View all documents</a></footer>', $html);

        $plain = Blade::render('<x-panel><p>Only body</p></x-panel>');
        $this->assertStringNotContainsString('panel__head', $plain);
        $this->assertStringNotContainsString('aria-labelledby', $plain);
    }

    // kind="state" maps booleans to Active/Inactive and record states (Draft, Closed, Archived) to their own tones.
    public function test_status_state_kind(): void
    {
        $this->assertStringContainsString('x-status x-status--success x-status--state" data-status="Active">Active</span>', Blade::render('<x-status kind="state" :status="true" />'));
        $this->assertStringContainsString('x-status--cancelled x-status--state" data-status="Inactive">Inactive</span>', Blade::render('<x-status kind="state" :status="false" />'));
        $this->assertStringContainsString('x-status--review x-status--state" data-status="Draft"', Blade::render('<x-status kind="state" status="Draft" />'));
        $this->assertStringContainsString('x-status--neutral x-status--state" data-status="Closed"', Blade::render('<x-status kind="state" status="Closed" />'));
        $this->assertStringContainsString('x-status--cancelled x-status--state" data-status="Archived"', Blade::render('<x-status kind="state" status="Archived" />'));

        // Workflow statuses are unchanged.
        $this->assertStringContainsString('x-status x-status--success" data-status="Completed"', Blade::render('<x-status status="Completed" />'));
        $this->assertStringContainsString('data-status="Pending">Pending</span>', Blade::render('<x-status />'));
    }

    // Breadcrumbs given as [label, href] pairs; the last crumb is the current page and is not a link.
    public function test_page_header_positional_crumbs_meta_slot_and_aria_current(): void
    {
        $html = Blade::render(
            '<x-page-header title="PAP-T-001" :breadcrumbs="$crumbs">'
            .'<x-slot:meta><ul class="page-meta"><li><strong>3</strong> activities</li></ul></x-slot:meta>'
            .'<x-slot:actions><a href="/paps/1/edit" class="btn btn--secondary">Edit PAP</a></x-slot:actions>'
            .'</x-page-header>',
            ['crumbs' => [['PAPs', '/paps'], ['PAP-T-001', '/paps/1']]]
        );

        $this->assertStringContainsString('<nav class="x-page-header__crumbs" aria-label="Breadcrumb">', $html);
        $this->assertStringContainsString('<a href="/paps">PAPs</a>', $html);
        $this->assertStringContainsString('<span aria-current="page">PAP-T-001</span>', $html);
        $this->assertStringNotContainsString('<a href="/paps/1">', $html);
        $this->assertStringContainsString('<h1 class="x-page-header__title">PAP-T-001</h1>', $html);
        $this->assertStringContainsString('<div class="x-page-header__meta"><ul class="page-meta"><li><strong>3</strong> activities</li></ul></div>', $html);
        $this->assertStringContainsString('<div class="x-page-header__actions"><a href="/paps/1/edit" class="btn btn--secondary">Edit PAP</a></div>', $html);
    }

    public function test_empty_and_control_no_use_the_solid_icon_component(): void
    {
        $this->assertStringContainsString('class="fa-solid fa-inbox fa-fw x-empty__icon" aria-hidden="true"', Blade::render('<x-empty title="Nothing here" icon="empty" />'));

        $html = Blade::render('<x-control-no value="TSK-2026-0001" />');
        $this->assertStringContainsString('fa-solid fa-copy fa-fw', $html);
        $this->assertStringNotContainsString('fa-regular', $html);
    }

    // display() and displayTime() are registered on both mutable and immutable Carbon.
    public function test_carbon_display_macros(): void
    {
        $date = Carbon::parse('2026-11-03 14:05:00');

        $this->assertSame('3 Nov 2026', $date->display());
        $this->assertSame('3 Nov 2026, 2:05 PM', $date->displayTime());
        $this->assertSame('9 Jan 2026, 9:00 AM', CarbonImmutable::parse('2026-01-09 09:00')->displayTime());
        $this->assertSame('9 Jan 2026', \Carbon\Carbon::parse('2026-01-09')->display());
        $this->assertSame('3 Nov 2026', Blade::render('{{ $d->display() }}', ['d' => $date]));
    }
}
