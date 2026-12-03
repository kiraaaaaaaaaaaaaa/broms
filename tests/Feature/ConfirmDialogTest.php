<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;

/**
 * Confirmation dialogs (public/js/dialog.js, BroDialog): <x-confirm>
 * renders declarative data-confirm attributes instead of the old inline
 * "press twice" script, the layout loads the dialog script and styles
 * globally, and flash messages are marked for toasts.
 * Fixtures: ReportTestCase.
 */
class ConfirmDialogTest extends ReportTestCase
{
    public function test_x_confirm_renders_data_confirm_attributes_without_inline_script(): void
    {
        $html = Blade::render(
            '<x-confirm :action="$url" method="DELETE" label="Delete" confirm-label="Confirm: delete PAP-T-001" description="It leaves every list." icon="delete" />',
            ['url' => '/paps/1']
        );

        $this->assertStringContainsString('data-confirm-title="Delete PAP-T-001?"', $html);
        $this->assertStringContainsString('data-confirm-text="It leaves every list."', $html);
        $this->assertStringContainsString('data-confirm-tone="danger"', $html);
        $this->assertStringContainsString('data-confirm-button="Delete"', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('__broConfirmBound', $html);
        $this->assertStringNotContainsString('x-confirm__label" data-default-label', $html);
    }

    // type-to-confirm makes the user type a word before confirming; the description is HTML-escaped.
    public function test_x_confirm_typed_confirmation_and_escaped_text(): void
    {
        $html = Blade::render(
            '<x-confirm action="/system/production" label="Switch to Production" type-to-confirm="RESET" :description="$d" />',
            ['d' => 'Deletes <b>all</b> "demo" data']
        );

        $this->assertStringContainsString('data-confirm-type="RESET"', $html);
        $this->assertStringContainsString('data-confirm-title="Switch to Production?"', $html);
        $this->assertStringContainsString('data-confirm-text="Deletes &lt;b&gt;all&lt;/b&gt; &quot;demo&quot; data"', $html);
    }

    public function test_layout_loads_dialog_assets_once_on_every_page(): void
    {
        $html = $this->actingAs($this->staff)->get(route('profile.show'))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'js/dialog.js'));
        $this->assertSame(1, substr_count($html, 'css/dialog.css'));
        $this->assertFileExists(public_path('js/dialog.js'));
        $this->assertFileExists(public_path('css/dialog.css'));

        $js = file_get_contents(public_path('js/dialog.js'));
        foreach (['window.BroDialog', 'confirm: confirmDialog', 'alert: alertDialog', 'toast:', 'data-confirm-type', 'showModal', 'requestSubmit'] as $needle) {
            $this->assertStringContainsString($needle, $js);
        }
        // Text is never inserted as HTML.
        $this->assertStringNotContainsString('innerHTML', $js);
    }

    // Spot-checks the user deactivate form and the task delete form for the declarative confirm attributes.
    public function test_destructive_forms_on_key_screens_carry_data_confirm(): void
    {
        $users = $this->actingAs($this->admin)->get(route('users.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression(
            '/<form method="POST" action="'.preg_quote(route('users.toggle-status', $this->staff), '/').'"[^>]*data-confirm\s[^>]*data-confirm-title="Deactivate Jamal Usman\?"[^>]*data-confirm-tone="warning"/s',
            $users
        );

        $task = $this->actingAs($this->admin)->get(route('tasks.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/action="[^"]*\/tasks\/\d+"[^>]*data-confirm\s[^>]*data-confirm-title="Delete TSK-/s', $task);
    }

    public function test_flash_messages_are_marked_for_toasts_and_keep_the_inline_message(): void
    {
        $html = $this->actingAs($this->staff)
            ->withSession(['success' => 'Saved the record.', 'error' => 'Could not send.'])
            ->get(route('profile.show'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('class="x-flash x-flash--success" role="status" data-toast="success"', $html);
        $this->assertStringContainsString('class="x-flash x-flash--error" role="alert" data-toast="error"', $html);
        $this->assertSame(1, substr_count($html, 'Saved the record.'));
    }
}
