<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/**
 * Base class for all application (Laravel) tests; boots the framework for
 * each test. Feature tests that need the shared report fixtures extend
 * Tests\Feature\ReportTestCase instead, which builds on this class.
 */
abstract class TestCase extends BaseTestCase
{
    /**
     * The core stylesheets (base, legacy, components) in cascade order, as one string.
     *
     * Read straight from public/css so CSS assertions check the shipped files.
     */
    protected function coreCss(): string
    {
        return implode("\n", array_map(
            fn (string $file) => (string) file_get_contents(public_path('css/'.$file)),
            ['base.css', 'legacy.css', 'components.css'],
        ));
    }
}
