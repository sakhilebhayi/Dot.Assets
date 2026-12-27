<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\TidyQueryString;
use App\Models\Asset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/**
 * Round 4: `?q[]=x` and a forty-digit page number made a dozen pages fail with a server error. Every GET page is opened with lists and oversize values in every
 * common filter name; none may answer with a 5xx.
 */
class QueryStringHardeningTest extends TestCase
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

    /** @return list<string> */
    private function addresses(): array
    {
        $out = [];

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

            if ($numeric) {
                $out[] = '/'.preg_replace('/\{[^}]+\}/', '1', $uri);
            }
        }

        return array_values(array_unique($out));
    }

    public function test_no_page_fails_on_lists_or_oversize_values_in_its_query_string(): void
    {
        $this->asset('Switch');
        $hostile = http_build_query([
            'q' => ['x'], 'sort' => ['x'], 'direction' => ['x'], 'type' => ['x'], 'kind' => ['x'], 'status' => ['x'], 'show' => ['x'], 'category' => ['x'], 'view' => ['x'], 'filter' => ['x'],
            'per_page' => ['1'], 'from' => ['x'], 'to' => ['x'], 'page' => str_repeat('9', 40),
        ]);
        $deep = 'q='.str_repeat('a', 5000).'&page=-3&sort[a][b][c]=1';
        $failures = [];

        $this->assertGreaterThan(100, count($this->addresses()), 'the crawl found the pages');

        foreach ([$this->admin, $this->assetManager, $this->financeManager] as $person) {
            foreach ($this->addresses() as $uri) {
                foreach ([$hostile, $deep] as $query) {
                    $status = $this->actingAs($person)->get($uri.'?'.$query)->getStatusCode();

                    if ($status >= 500) {
                        $failures[] = "{$status} at {$uri}?".substr($query, 0, 60);
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($failures)), "These pages failed on a hostile query string:\n".implode("\n", array_unique($failures)));
    }

    public function test_the_door_drops_lists_and_silly_page_numbers_but_keeps_what_pages_really_take(): void
    {
        $request = Request::create('/x', 'GET', ['q' => ['x'], 'page' => '99999999999999999999', 'asset' => ['1', '2'], 'columns' => ['a'], 'status' => 'open']);
        (new TidyQueryString)->handle($request, fn ($r) => response('ok'));

        $this->assertNull($request->query('q'));
        $this->assertNull($request->query('page'));
        $this->assertSame(['1', '2'], $request->query('asset'));
        $this->assertSame(['a'], $request->query('columns'));
        $this->assertSame('open', $request->query('status'));
        $this->assertNotNull(Asset::class);
    }
}
