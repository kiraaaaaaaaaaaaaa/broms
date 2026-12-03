<?php

namespace Tests\Feature;

use App\Http\Controllers\Controller;
use App\Http\Controllers\SearchController;
use App\Models\User;
use App\Support\Like;
use Illuminate\Support\Facades\Blade;

/**
 * Shared list-table infrastructure, proven on the Users list:
 * <x-pagination> (rows per page 5/10/50, count, hidden filter inputs),
 * <x-column-toggle> + data-col markup, <x-filter-bar>, safe search
 * (App\Support\Like, Searchable), and one <h1> per page (<x-page-header>
 * or the layout's fallback). Fixtures: ReportTestCase.
 */
class TablePaginationTest extends ReportTestCase
{
    /**
     * Creates $count users named "Paged Person 00", "Paged Person 01", ...
     */
    private function makeUsers(int $count): void
    {
        User::factory()->count($count)
            ->sequence(fn ($s) => ['name' => 'Paged Person '.str_pad((string) $s->index, 2, '0', STR_PAD_LEFT)])
            ->create();
    }

    /**
     * Checked on the Users list with 60 extra users.
     */
    public function test_rows_per_page_is_five_ten_or_fifty_and_anything_else_is_ten(): void
    {
        $this->makeUsers(60);
        $total = User::count();

        $five = $this->actingAs($this->admin)->get(route('users.index', ['per_page' => 5]))->assertOk()->getContent();
        $this->assertStringContainsString('Showing 1–5 of '.$total.' users', $five);
        $this->assertStringContainsString('<option value="5" selected>5</option>', $five);

        $fifty = $this->actingAs($this->admin)->get(route('users.index', ['per_page' => 50]))->assertOk()->getContent();
        $this->assertStringContainsString('Showing 1–50 of '.$total.' users', $fifty);

        foreach (['100000', 'abc', '7', '-5'] as $bad) {
            $html = $this->actingAs($this->admin)->get(route('users.index', ['per_page' => $bad]))->assertOk()->getContent();
            $this->assertStringContainsString('Showing 1–10 of '.$total.' users', $html, $bad);
            $this->assertStringContainsString('<option value="10" selected>10</option>', $html);
        }
    }

    public function test_per_page_form_keeps_filters_and_drops_the_page(): void
    {
        $this->makeUsers(30);

        $html = $this->actingAs($this->admin)
            ->get(route('users.index', ['search' => 'Paged', 'status' => 'active', 'page' => 2, 'per_page' => 5]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Showing 6–10 of 30 users', $html);

        preg_match('/<form method="GET" action="[^"]*" class="table-pagination__size" data-per-page-form>(.*?)<\/form>/s', $html, $m);
        $this->assertNotEmpty($m, 'rows-per-page form');
        $form = $m[1];

        $this->assertStringContainsString('<input type="hidden" name="search" value="Paged">', $form);
        $this->assertStringContainsString('<input type="hidden" name="status" value="active">', $form);
        $this->assertStringNotContainsString('name="page"', $form);
        $this->assertStringNotContainsString('type="hidden" name="per_page"', $form);
        $this->assertStringContainsString('<label for="per-page-per-page">Rows per page</label>', $form);
        $this->assertStringContainsString('data-per-page data-native', $form);
        // Apply works without JavaScript; table-tools.js hides it.
        $this->assertStringContainsString('data-per-page-apply>Apply</button>', $form);

        // Pager links keep the filters and the page size.
        $this->assertMatchesRegularExpression('/href="[^"]*per_page=5[^"]*page=3|href="[^"]*page=3[^"]*per_page=5/', $html);

        // The filter bar keeps the page size when filters change, and Reset keeps it too.
        $this->assertStringContainsString('<input type="hidden" name="per_page" value="5">', $html);
        $this->assertStringContainsString('href="'.route('users.index').'?per_page=5" class="btn btn--ghost"', $html);
    }

    /**
     * <x-pagination> with a custom page-size key, an extra hidden input and a
     * null extra that removes a query key; an empty paginator renders nothing.
     */
    public function test_pagination_component_extra_overrides_and_drops_keys(): void
    {
        $this->makeUsers(12);

        $html = Blade::render(
            '<x-pagination :paginator="$p" per-page-key="offices_per_page" label="sectors" :extra="[\'tab\' => \'offices\', \'search\' => null]" />',
            ['p' => User::query()->orderBy('name')->paginate(5, ['*'], 'offices_page')]
        );

        $this->assertStringContainsString('name="offices_per_page"', $html);
        $this->assertStringContainsString('<input type="hidden" name="tab" value="offices">', $html);
        $this->assertStringNotContainsString('name="search"', $html);
        $this->assertStringContainsString('of '.User::count().' sectors', $html);

        $this->assertSame('', trim(Blade::render('<x-pagination :paginator="$p" />', [
            'p' => User::query()->whereRaw('1 = 0')->paginate(10),
        ])));
    }

    public function test_users_table_has_column_toggle_markup_with_required_columns(): void
    {
        $html = $this->actingAs($this->admin)->get(route('users.index'))->assertOk()->getContent();

        $this->assertStringContainsString('<table class="table" data-table-id="users" data-col-toggle>', $html);
        $this->assertStringContainsString('<th scope="col" data-col="name" data-col-required>Name</th>', $html);
        $this->assertStringContainsString('data-col="actions" data-col-label="Actions" data-col-required', $html);
        $this->assertStringContainsString('data-col="position" data-col-priority="low"', $html);
        $this->assertMatchesRegularExpression('/<div class="col-toggle" data-col-toggle-for="users" hidden>/', $html);
        $this->assertStringContainsString('aria-controls="col-toggle-users-panel"', $html);
        // The account id keys the saved column choices (shared office PCs).
        $this->assertStringContainsString('<meta name="bro360-user" content="'.$this->admin->id.'">', $html);
        // Global table tools, no Tailwind pager markup.
        $this->assertStringContainsString('js/table-tools.js', $html);
        $this->assertStringContainsString('<nav class="pager" aria-label="Pagination">', $this->actingAs($this->admin)->get(route('users.index', ['per_page' => 5]))->getContent());
        $this->assertStringNotContainsString('relative inline-flex', $html);
    }

    public function test_filter_bar_component_renders_search_and_reset(): void
    {
        $html = $this->actingAs($this->admin)->get(route('users.index', ['search' => 'Jamal']))->assertOk()->getContent();

        $this->assertStringContainsString('class="filter-bar x-filter-bar" role="search" aria-label="Filter users"', $html);
        $this->assertStringContainsString('<label for="user-filter-search">Search</label>', $html);
        $this->assertStringContainsString('value="Jamal"', $html);
        $this->assertStringContainsString('class="btn btn--ghost"', $html);
        $this->assertStringContainsString('Jamal Usman', $html);
        $this->assertStringNotContainsString('Omar Legal', $html);
    }

    public function test_users_search_is_escaped(): void
    {
        User::factory()->create(['name' => 'Rate 50% Officer']);
        User::factory()->create(['name' => 'Rate 500 Officer']);
        User::factory()->create(['name' => 'Code a_b Clerk']);
        User::factory()->create(['name' => 'Code axb Clerk']);

        $this->actingAs($this->admin)->get(route('users.index', ['search' => '50%']))
            ->assertOk()->assertSee('Rate 50% Officer')->assertDontSee('Rate 500 Officer');

        $this->actingAs($this->admin)->get(route('users.index', ['search' => 'a_b']))
            ->assertOk()->assertSee('Code a_b Clerk')->assertDontSee('Code axb Clerk');
    }

    /**
     * Like::escape/contains/term, SearchController::escapeLike, and the SQL the Searchable scope builds.
     */
    public function test_like_helper_escapes_wildcards_and_search_controller_delegates(): void
    {
        $this->assertSame('50!%', Like::escape('50%'));
        $this->assertSame('a!_b', Like::escape('a_b'));
        $this->assertSame('!!', Like::escape('!'));
        $this->assertSame('%50!%%', Like::contains('50%'));
        $this->assertSame(Like::escape('50%_!'), SearchController::escapeLike('50%_!'));
        $this->assertSame('', Like::term(['x']));
        $this->assertSame('abc', Like::term('  abc  '));
        $this->assertSame(Like::MAX_LENGTH, mb_strlen(Like::term(str_repeat('a', 500))));

        $sql = User::query()->search('x')->toSql();
        $this->assertStringContainsString("LIKE ? ESCAPE '!'", $sql);
        $this->assertStringContainsString('"users"."employee_no"', $sql);
        $this->assertSame(User::query()->toSql(), User::query()->search('   ')->toSql());
    }

    public function test_every_page_has_exactly_one_h1(): void
    {
        // A page with its own <x-page-header>: the header is the <h1>.
        $users = $this->actingAs($this->admin)->get(route('users.index'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($users, '<h1'));
        $this->assertStringContainsString('<h1 class="x-page-header__title">All users</h1>', $users);
        // The topbar names the module, not as a heading.
        $this->assertStringContainsString('<p class="topbar-module">Users</p>', $users);
        $this->assertStringNotContainsString('class="page-heading"', $users);
        $this->assertStringNotContainsString('x-page-header--fallback', $users);

        // The office overview has no <x-page-header>: the layout renders the fallback.
        $overview = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($overview, '<h1'));
        $this->assertStringContainsString('<header class="x-page-header x-page-header--fallback">', $overview);
        $this->assertStringContainsString('<h1 class="x-page-header__title">Office overview</h1>', $overview);

        foreach ([$this->staff, $this->supervisor, $this->divisionHead, $this->sectorHead] as $user) {
            $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
            $this->assertSame(1, substr_count($html, '<h1'), $user->name);
        }

        foreach ([route('paps.index'), route('tasks.index'), route('my-work.index'), route('search.index')] as $url) {
            $html = $this->actingAs($this->admin)->get($url)->assertOk()->getContent();
            $this->assertSame(1, substr_count($html, '<h1'), $url);
        }
    }

    /**
     * Reads public/js/table-tools.js: the client pager offers the same sizes as Controller::PER_PAGE_OPTIONS.
     */
    public function test_client_paged_tables_offer_rows_per_page_5_10_50(): void
    {
        $js = file_get_contents(public_path('js/table-tools.js'));

        $this->assertStringContainsString('var ROW_OPTIONS = [5, 10, 50];', $js);
        $this->assertStringContainsString("sizeLabel.textContent = 'Rows per page';", $js);
        // Remembered per account on shared PCs, like column choices.
        $this->assertStringContainsString("'bro360.rows.' + userKey()", $js);
        $this->assertSame([5, 10, 50], Controller::PER_PAGE_OPTIONS);
    }
}
