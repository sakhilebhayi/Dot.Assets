<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Api\ApiResources;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Every read endpoint of the API (spec section 31) is this one controller, driven by the fixed list in ApiResources. A request may page, search, filter and sort,
 * only by what the resource lists; anything else is a 422 that says so. Responses are `{data, meta}` with a page of at most 100.
 */
class ResourceController extends Controller
{
    public function __construct(private readonly ApiResources $resources) {}

    public function index(Request $request, string $resource): JsonResponse
    {
        $def = ApiResources::find($resource) ?? abort(404);

        $rules = ['per_page' => ['nullable', 'integer', 'between:1,100'], 'page' => ['nullable', 'integer', 'min:1', 'max:1000000'], 'q' => ['nullable', 'string', 'max:80'],
            'sort' => ['nullable', 'string', 'max:40'], 'filter' => ['nullable', 'array'], 'filter.*' => ['nullable', 'string', 'max:80']];

        if ($resource === 'assets') {
            $rules['include_archived'] = ['nullable', 'boolean'];
        }

        $data = Validator::make($request->query(), $rules)->validate();

        $sort = (string) ($data['sort'] ?? $def['default_sort']);
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column = ltrim($sort, '-');

        if (! in_array($column, $def['sorts'], true)) {
            abort(422, 'You can sort by: '.implode(', ', $def['sorts']).'.');
        }

        $query = $this->resources->query($resource, $def, $request->user());

        foreach ($data['filter'] ?? [] as $field => $value) {
            if (! in_array($field, $def['filters'], true)) {
                abort(422, 'You can filter by: '.($def['filters'] === [] ? 'nothing on this resource' : implode(', ', $def['filters'])).'.');
            }

            // A number column is only ever compared with a whole number (PostgreSQL refuses "1;drop" for an integer, and an answer of "none" would hide the mistake).
            if (str_ends_with($field, '_id') && (! ctype_digit((string) $value) || strlen((string) $value) > 18)) {
                abort(422, "The filter \"{$field}\" takes a whole number.");
            }

            $query->where($query->getModel()->qualifyColumn($field), $value);
        }

        if (filled($data['q'] ?? null)) {
            $like = '%'.addcslashes(mb_strtolower((string) $data['q']), '\\%_').'%';
            $query->where(function ($q) use ($def, $like, $query): void {
                foreach ($def['search'] as $column) {
                    $q->orWhereRaw('lower('.$query->getModel()->qualifyColumn($column).") like ? escape '\\'", [$like]);
                }
            });
        }

        if ($resource === 'assets' && ! $request->boolean('include_archived')) {
            $query->whereNull('assets.archived_at');
        }

        $perPage = (int) ($data['per_page'] ?? 25);
        $page = $query->orderBy($query->getModel()->qualifyColumn($column), $direction)->orderBy($query->getModel()->qualifyColumn('id'))->paginate($perPage, ['*'], 'page', (int) ($data['page'] ?? 1));

        $rows = [];

        foreach ($page->items() as $row) {
            /** @var Model $row */
            $rows[] = $this->resources->present($row, $def['fields']);
        }

        return response()->json([
            'data' => $rows,
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** The route's own parameter (id) comes before the one its definition adds (resource): the order here is the order they arrive in. */
    public function show(Request $request, string $id, string $resource): JsonResponse
    {
        $def = ApiResources::find($resource) ?? abort(404);
        $row = $this->resources->query($resource, $def, $request->user())->whereKey((int) $id)->first() ?? abort(404);

        return response()->json(['data' => $this->resources->present($row, $def['fields'])]);
    }
}
