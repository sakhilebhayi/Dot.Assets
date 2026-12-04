<?php

/*
 * Times the pages and the API against the large register perf-seed.php built (production caches on, in-process). Prints milliseconds, query count and
 * response size per request, then the budget verdict. Exit 1 when a budget is broken.
 *
 *   sh tests/Support/perf.sh
 */

use App\Models\User;
use App\Services\Api\ApiTokens;
use App\Services\Audit\AuditLog;
use App\Services\Reports\ReportCatalogue;
use App\Support\CurrentOrganisation;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

$host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';
$kernel = $app->make(HttpKernel::class);
$owner = User::query()->where('email', 'perf@example.test')->firstOrFail();
$teamId = (int) $owner->currentTeam->id;
CurrentOrganisation::run($teamId, function () use ($owner, &$token): void {
    $token = app(ApiTokens::class)->create($owner, 'perf', ['assets.view', 'structure.view', 'reports.view'], 1);
});

// A page budget in milliseconds (production caches, SQLite, one request at a time). The API and lists are the hot ones.
$budgets = [
    ['web', '/assets', 800], ['web', '/assets?page=500', 800], ['web', '/assets?q=laptop', 1500], ['web', '/assets?q=A0050000', 1500], ['web', '/assets?department=3&status=active', 1200],
    ['web', '/assets?sort=asset_number&dir=desc', 800],
    ['web', '/search?q=A0050000', 1500], ['web', '/search?q=printer', 3000], ['web', '/dashboard', 2000], ['web', '/dashboards', 2000], ['web', '/reports', 800],
    ['web', '/audit', 1000], ['web', '/audit?action=movement.recorded', 1500], ['web', '/structure/departments', 1500], ['web', '/quality', 3000], ['web', '/verification', 800], ['web', '/reconciliation', 800],
    ['web', '/operations', 1500], ['web', '/operations/capacity', 1500], ['web', '/governance', 1500],
    ['api', '/api/v1/assets?per_page=100', 800], ['api', '/api/v1/assets?per_page=100&page=900', 800], ['api', '/api/v1/assets?q=A0050000', 1500], ['api', '/api/v1/assets?filter[status]=active&per_page=100', 1000],
    ['api', '/api/v1/departments', 500], ['api', '/api/v1/locations', 500],
];

// Every report in the catalogue, and the exports (which are capped by config/assets.php, so they must stay quick however large the register is).
foreach (app(ReportCatalogue::class)->all() as $definition) {
    $budgets[] = ['web', '/reports/'.$definition->key(), 3000];
    $budgets[] = ['web', '/reports/'.$definition->key().'/export?format=csv', 15000];
}
foreach (['/support', '/movements', '/conditions', '/disposals', '/changes', '/incidents', '/verification/1', '/imports', '/maintenance', '/documents', '/automation', '/search?q=Printer+99'] as $uri) {
    $budgets[] = ['web', $uri, 1500];
}
foreach (['/assets-export', '/audit-export', '/reports/assets/export?format=csv', '/reports/assets/export?format=xlsx', '/reports/audit/export?format=csv'] as $uri) {
    $budgets[] = ['web', $uri, 15000];
}

printf("%-5s %-58s %8s %7s %9s %s\n", 'KIND', 'REQUEST', 'MS', 'QUERIES', 'BYTES', 'STATUS');
$failures = 0;

foreach ($budgets as [$kind, $uri, $budget]) {
    $app['session.store']->flush();
    Auth::forgetGuards();

    if ($kind === 'web') {
        Auth::shouldUse('web');
        Auth::guard('web')->setUser($owner->fresh());
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $request = Request::create('https://'.$host.$uri, 'GET', [], [], [], ['HTTP_ACCEPT' => $kind === 'api' ? 'application/json' : 'text/html'] + ($kind === 'api' ? ['HTTP_AUTHORIZATION' => 'Bearer '.$token['plain']] : []));
    $start = hrtime(true);
    $response = $kernel->handle($request);
    $streamed = 0;

    if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
        // A streamed answer does its work when it is sent: run it, count the bytes, throw them away.
        ob_start();
        $response->sendContent();
        $streamed = strlen((string) ob_get_clean());
    }

    $ms = (hrtime(true) - $start) / 1e6;
    $log = DB::getQueryLog();
    $queries = count($log);

    if (getenv('PERF_SHOW') !== false && str_contains($uri, (string) getenv('PERF_SHOW'))) {
        usort($log, fn ($a, $b) => $b['time'] <=> $a['time']);
        foreach (array_slice($log, 0, 3) as $q) {
            fprintf(STDERR, "   %.0f ms  %s\n", $q['time'], substr(preg_replace('/\s+/', ' ', (string) $q['query']), 0, 400));
        }
    }
    DB::disableQueryLog();
    $status = $response->getStatusCode();
    $bytes = $streamed > 0 ? $streamed : (($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) ? 0 : strlen((string) $response->getContent()));
    $kernel->terminate($request, $response);

    $ok = in_array($status, $uri === '/search?q=A0050000' ? [200, 302] : [200], true) && $ms <= $budget;
    $failures += $ok ? 0 : 1;
    printf("%-5s %-58s %8.0f %7d %9d %d%s\n", $kind, $uri, $ms, $queries, $bytes, $status, $ok ? '' : "   <-- OVER BUDGET ({$budget} ms) or not 200");
}

$start = hrtime(true);
$verdict = app(AuditLog::class)->verify($teamId);
printf("\n%-5s %-58s %8.0f   %s\n", 'cmd', 'audit verify ('.$verdict['checked'].' entries)', (hrtime(true) - $start) / 1e6, $verdict['message']);
$failures += $verdict['ok'] ? 0 : 1;

echo $failures === 0 ? "\nOK: every request is inside its budget.\n" : "\n{$failures} OVER BUDGET\n";
exit($failures === 0 ? 0 : 1);
