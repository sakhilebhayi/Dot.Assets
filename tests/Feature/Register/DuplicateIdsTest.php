<?php

namespace Tests\Feature\Register;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/**
 * Round 4: two forms on one page both had a field with id="reason", so each label and hint pointed at the first one. No page the administrator can open may repeat an id.
 */
class DuplicateIdsTest extends TestCase
{
    use BuildsGovernance;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGovernance();
    }

    protected function tearDown(): void
    {
        $this->tearDownGovernance();
        parent::tearDown();
    }

    public function test_no_page_repeats_an_id(): void
    {
        $asset = $this->asset('Switch');
        $this->logCall($this->admin, ['title' => 'A call', 'asset_ids' => [(int) $asset->id]]);
        $problems = [];
        $checked = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();

            if (! in_array('GET', $route->methods(), true) || str_starts_with($uri, 'api/') || str_starts_with($uri, 'sanctum') || str_contains($uri, 'logout') || str_starts_with($uri, '_') || in_array('signed', $route->gatherMiddleware(), true)) {
                continue;
            }

            $numeric = true;

            foreach ($route->parameterNames() as $name) {
                if (($route->wheres[$name] ?? null) !== '[0-9]+') {
                    $numeric = false;
                }
            }

            if (! $numeric) {
                continue;
            }

            $response = $this->actingAs($this->admin)->get('/'.preg_replace('/\{[^}]+\}/', '1', $uri));
            $html = $response->getStatusCode() === 200 ? (string) $response->getContent() : '';

            if ($html === '' || ! str_contains($html, '<html')) {
                continue;
            }

            $checked++;
            preg_match_all('/<[a-z][^>]*\sid="([^"]+)"/i', $html, $m);
            $dupes = array_keys(array_filter(array_count_values($m[1]), fn (int $n) => $n > 1));

            if ($dupes !== []) {
                $problems[] = "/{$uri}: ".implode(', ', $dupes);
            }
        }

        $this->assertGreaterThan(50, $checked, 'the crawl found the pages');
        $this->assertSame([], $problems, "These pages repeat an id:\n".implode("\n", $problems));
    }
}
