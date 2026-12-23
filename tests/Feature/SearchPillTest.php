<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

/**
 * Owner, 2026-12-15: every search box on every Dot platform looks like the header's search pill. Since dot-ui 0.7.0 the in-page
 * filter (.dsr-filter) is that pill without the arrow; Assets' <x-ds.input type="search"> draws it, keeping its label and hint.
 */
class SearchPillTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownRegister();
        parent::tearDown();
    }

    public function test_the_shared_pill_is_dot_ui_0_7(): void
    {
        $this->assertStringStartsWith('0.7.', (string) file(base_path('dot-ui/VERSION'))[1]);

        $css = (string) file_get_contents(public_path('dot-ui/css/dot-search.css'));
        $this->assertMatchesRegularExpression('/\.dsr-filter\s*\{[^}]*height:\s*var\(--dsr-h\)[^}]*border-radius:\s*var\(--dsr-radius\)/s', $css);
    }

    public function test_the_register_and_search_pages_draw_their_search_box_as_the_pill(): void
    {
        [, $owner] = $this->company();
        $this->actingAs($owner)->get('/dashboard')->assertOk();

        foreach ([route('assets.index', ['q' => 'laptop']), route('search.index', ['q' => 'laptop', 'go' => 0])] as $url) {
            $html = $this->actingAs($owner)->get($url)->assertOk()->getContent();

            $this->assertMatchesRegularExpression('/<input[^>]*name="q"[^>]*type="search"[^>]*value="laptop"[^>]*class="dsr-filter"/', $html, $url);
            $this->assertDoesNotMatchRegularExpression('/<input[^>]*type="search"[^>]*class="ds-input"/', $html, $url);
        }
    }

    public function test_no_view_writes_a_search_input_that_is_not_the_pill(): void
    {
        $plain = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'))) as $file) {
            $path = $file->getPathname();
            // components/dot is dot-ui's own; ds/search-field is the old shop search, used by no page.
            if (! str_ends_with($path, '.blade.php') || str_contains($path, '/components/dot/') || str_ends_with($path, '/ds/search-field.blade.php')) {
                continue;
            }
            preg_match_all('/<input\b[^>]*>/s', (string) file_get_contents($path), $inputs);
            foreach ($inputs[0] as $input) {
                if (str_contains($input, 'type="search"') && ! str_contains($input, 'dsr-filter')) {
                    $plain[] = $file->getFilename();
                }
            }
        }

        $this->assertSame([], $plain, 'a search box that is not the pill: use <x-ds.input type="search">, <x-dot.filter-search> or <x-dot.search>');
    }
}
