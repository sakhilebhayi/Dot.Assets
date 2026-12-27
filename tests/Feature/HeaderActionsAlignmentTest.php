<?php

namespace Tests\Feature;

use Tests\TestCase;

class HeaderActionsAlignmentTest extends TestCase
{
    /** The shared header grid has a search column Dot.Assets does not use; without this rule Sign in / Create account land mid-bar. */
    public function test_header_actions_are_pinned_to_the_last_column_on_wide_screens(): void
    {
        $css = (string) file_get_contents(resource_path('css/shell.css'));

        $this->assertMatchesRegularExpression('/@media \(min-width: 861px\)\s*\{\s*\.dh-end\s*\{\s*grid-column:\s*3;/', $css);
    }
}
