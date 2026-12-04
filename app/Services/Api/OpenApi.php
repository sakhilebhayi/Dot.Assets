<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Services\Reports\ReportCatalogue;

/**
 * The machine-readable description of the API (OpenAPI 3.0), built from the same fixed lists the endpoints use, so the documentation can never drift from what the
 * API does. It is served without a token (it describes, it holds no data) at /api/v1/openapi.json, and the documentation page is drawn from it.
 */
class OpenApi
{
    /** @return array<string, mixed> */
    public function build(): array
    {
        $paths = [];

        foreach (ApiResources::all() as $key => $def) {
            $name = ucfirst(str_replace('-', ' ', $key));
            $params = [
                ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25]],
                ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1]],
                ['name' => 'q', 'in' => 'query', 'description' => 'Search in: '.implode(', ', $def['search']).'.', 'schema' => ['type' => 'string', 'maxLength' => 80]],
                ['name' => 'sort', 'in' => 'query', 'description' => 'One of: '.implode(', ', $def['sorts']).'. Prefix with - for descending.', 'schema' => ['type' => 'string', 'default' => $def['default_sort']]],
            ];

            foreach ($def['filters'] as $filter) {
                $params[] = ['name' => "filter[$filter]", 'in' => 'query', 'schema' => ['type' => 'string']];
            }

            if ($key === 'assets') {
                $params[] = ['name' => 'include_archived', 'in' => 'query', 'schema' => ['type' => 'boolean']];
            }

            $paths["/$key"]['get'] = ['tags' => [$name], 'summary' => "List $key", 'description' => $def['summary'].' Needs the permission "'.$def['permission']->value.'".', 'parameters' => $params, 'responses' => $this->listResponses($def['fields'])];
            $paths["/$key/{id}"]['get'] = ['tags' => [$name], 'summary' => "One of $key", 'description' => 'Needs the permission "'.$def['permission']->value.'".', 'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]], 'responses' => ['200' => ['description' => 'The record.'], '404' => ['description' => 'No such record, or your role cannot see it.']] + $this->errors()];
        }

        $paths['/assets']['post'] = ['tags' => ['Assets'], 'summary' => 'Register an asset', 'description' => 'Same fields and rules as the register form (amounts in rands as text, e.g. "12500.50"). The asset waits for a second person to approve it. Needs "assets.create". Limited to 30 writes a minute.', 'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => ['description', 'depreciation_method', 'status', 'condition', 'ownership', 'lifecycle']]]]], 'responses' => ['201' => ['description' => 'Registered, awaiting approval.'], '422' => ['description' => 'A field was refused; the body says which.']] + $this->errors()];
        $paths['/assets/{id}']['put'] = ['tags' => ['Assets'], 'summary' => 'Change an asset', 'description' => 'Send the whole asset as the edit form does. A change to department, cost centre, location, custodian or a financial value becomes an approval request (send "reason"). Needs "assets.update".', 'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]], 'responses' => ['200' => ['description' => 'Applied, or waiting for approval (see meta).'], '422' => ['description' => 'A field was refused.']] + $this->errors()];
        $paths['/reports']['get'] = ['tags' => ['Reports'], 'summary' => 'The reports your role may run', 'description' => 'Needs "reports.view".', 'responses' => ['200' => ['description' => 'Reports with their columns and filters.']] + $this->errors()];
        $paths['/reports/{key}']['get'] = ['tags' => ['Reports'], 'summary' => 'Run a report', 'description' => 'One page (50 rows) of a report. Choose columns[]=, sort=, direction=, group= and filters[name]=value from the report list. Values are formatted as on screen. Needs "reports.view".', 'parameters' => [['name' => 'key', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'enum' => array_keys(app(ReportCatalogue::class)->all())]], ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]], 'responses' => ['200' => ['description' => 'The page of rows.'], '422' => ['description' => 'A column or filter is not one of the report\'s own.']] + $this->errors()];
        $paths['/notifications']['get'] = ['tags' => ['Notifications'], 'summary' => 'Your notices', 'description' => 'Needs "integrations.tokens". Only the token owner\'s own notices.', 'responses' => ['200' => ['description' => 'Notices, newest first.']] + $this->errors()];
        $paths['/notifications/{id}/read']['post'] = ['tags' => ['Notifications'], 'summary' => 'Mark a notice read', 'description' => 'Needs "integrations.tokens".', 'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]], 'responses' => ['200' => ['description' => 'Marked read.'], '404' => ['description' => 'Not yours.']] + $this->errors()];
        $paths['/me']['get'] = ['tags' => ['Token'], 'summary' => 'About this token', 'description' => 'Its name, permissions and expiry. Any valid token.', 'responses' => ['200' => ['description' => 'The token.']] + $this->errors()];

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Dot.Assets API', 'version' => '1.0.0', 'description' => 'Read the register and the things around it, and register or change assets (through the same approvals as the screens). A token belongs to one person and one organisation and can only do what that person may do. Limits: '.config('assets.api.per_minute').' requests a minute per token. Errors are {"error": {"status", "message"}} or, for a refused field, {"message", "errors"}.'],
            'servers' => [['url' => rtrim((string) config('app.url'), '/').'/api/v1']],
            'components' => ['securitySchemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer']]],
            'security' => [['bearer' => []]],
            'paths' => $paths,
        ];
    }

    /**
     * @param  list<string>  $fields
     * @return array<int|string, mixed>
     */
    private function listResponses(array $fields): array
    {
        return ['200' => ['description' => 'A page: {data: [...], meta: {page, per_page, total, last_page}}. Each record has: '.implode(', ', $fields).'.']] + $this->errors();
    }

    /** @return array<int|string, array{description: string}> */
    private function errors(): array
    {
        return ['401' => ['description' => 'No token, or it is expired or revoked.'], '403' => ['description' => 'The token or its owner may not do this.'], '429' => ['description' => 'Too many requests. Wait for the Retry-After seconds.']];
    }
}
