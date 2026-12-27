<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The pages read their filters as text (`?q=`, `?sort=`, `?status=`). A browser sends text, but anybody can send `?q[]=x` or a page number with forty digits, and a
 * page that was written for text would fail on it with a server error (round 4 review: a dozen pages did). One door cleans the query string of every web page:
 * a value that is a list is dropped unless the page asks for lists by that name, and a page number that is not a plain number of a reasonable size is dropped, so the page
 * answers as if it had not been given. Nothing is rejected, and the API (whose own filters are lists by design) is left alone.
 */
class TidyQueryString
{
    /** The names the pages really do take as lists: report columns and filters, and the assets a form is opened for. */
    public const LISTS = ['asset', 'columns', 'filters'];

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->getMethod(), ['GET', 'HEAD'], true) && ! $request->is('api/*')) {
            foreach ($request->query->all() as $name => $value) {
                if (is_array($value) && ! in_array($name, self::LISTS, true)) {
                    $request->query->remove((string) $name);
                } elseif ($name === 'page' && (! is_string($value) || preg_match('/^[1-9]\d{0,6}$/', $value) !== 1)) {
                    $request->query->remove('page');
                }
            }
        }

        return $next($request);
    }
}
