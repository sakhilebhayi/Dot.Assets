<?php

declare(strict_types=1);

namespace App\Http\Controllers\Integrations;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\ApiRequestLog;
use App\Models\ImportSource;
use App\Models\PersonalAccessToken;
use App\Models\WebhookEndpoint;
use App\Services\Access\AccessResolver;
use App\Services\Api\ApiResources;
use App\Services\Api\ApiTokens;
use App\Services\Api\OpenApi;
use App\Services\Integrations\PhpseclibSftp;
use App\Services\Notifications\Sms\Sms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The integration layer in one place (spec sections 30 and 31): what is connected, the API and its documentation, and the API tokens. */
class IntegrationsController extends Controller
{
    public function __construct(private readonly ApiTokens $tokens, private readonly AccessResolver $access) {}

    public function index(Request $request): View
    {
        return view('integrations.index', [
            'webhooks' => WebhookEndpoint::query()->orderBy('name')->get(), 'sources' => ImportSource::query()->orderBy('name')->get(),
            'sms' => app(Sms::class)->available(), 'smsDriver' => (string) config('assets.sms.driver'), 'sftpInstalled' => PhpseclibSftp::installed(),
            'tokenCount' => $this->tokens->everyone()->count(), 'requests' => ApiRequestLog::query()->where('created_at', '>=', now()->subDay())->count(),
            'manage' => $this->access->can($request->user(), Permission::IntegrationsManage),
        ]);
    }

    public function api(Request $request): View
    {
        $user = $request->user();
        $manage = $this->access->can($user, Permission::IntegrationsManage);

        return view('integrations.api', [
            'spec' => app(OpenApi::class)->build(), 'resources' => ApiResources::all(),
            'tokens' => $manage ? $this->tokens->everyone()->load('tokenable') : $this->tokens->live($user), 'manage' => $manage,
            'canMake' => $this->access->can($user, Permission::IntegrationsTokens),
            'choices' => collect(ApiResources::TOKEN_PERMISSIONS)->filter(fn (Permission $p) => $this->access->can($user, $p))->mapWithKeys(fn (Permission $p) => [$p->value => $p->label()])->all(),
            'created' => null, 'plain' => null, 'defaultDays' => ApiTokens::DEFAULT_DAYS, 'maxDays' => ApiTokens::MAX_DAYS,
        ]);
    }

    /** Makes the token and shows it in this response only: it is not kept anywhere it could be read again. */
    public function store(Request $request): View
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'permissions' => ['required', 'array', 'min:1'], 'permissions.*' => ['string', 'max:40'], 'days' => ['required', 'integer', 'between:1,'.ApiTokens::MAX_DAYS]]);
        $made = $this->tokens->create($request->user(), $data['name'], $data['permissions'], (int) $data['days']);

        return view('integrations.api', array_merge($this->api($request)->getData(), ['created' => $made['token'], 'plain' => $made['plain']]));
    }

    public function destroy(Request $request, int $token): RedirectResponse
    {
        $row = PersonalAccessToken::query()->findOrFail($token);
        $this->tokens->revoke($request->user(), $row);

        return redirect()->route('integrations.api')->with('status', 'The token is revoked. Anything using it stops working now.');
    }
}
