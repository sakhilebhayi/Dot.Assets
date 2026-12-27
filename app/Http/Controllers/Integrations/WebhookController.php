<?php

declare(strict_types=1);

namespace App\Http\Controllers\Integrations;

use App\Http\Controllers\Controller;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\WebhookEvents;
use App\Services\Webhooks\Webhooks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Webhooks (spec sections 30 and 32): set one up, send a test, switch it on, rotate its secret, read what was delivered. */
class WebhookController extends Controller
{
    public function __construct(private readonly Webhooks $webhooks) {}

    public function index(Request $request): View
    {
        return view('integrations.webhooks.index', ['webhooks' => WebhookEndpoint::query()->orderBy('name')->get(), 'events' => WebhookEvents::ALL, 'manage' => $request->user()->can('integrations-manage'), 'created' => null, 'secret' => null]);
    }

    public function store(Request $request): View
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'url' => ['required', 'string', 'max:500'], 'events' => ['required', 'array', 'min:1'], 'events.*' => ['string', 'max:80']]);
        $made = $this->webhooks->create($request->user(), $data['name'], $data['url'], $data['events']);

        return view('integrations.webhooks.index', ['webhooks' => WebhookEndpoint::query()->orderBy('name')->get(), 'events' => WebhookEvents::ALL, 'manage' => true, 'created' => $made['endpoint'], 'secret' => $made['secret']]);
    }

    public function show(Request $request, WebhookEndpoint $webhook): View
    {
        return view('integrations.webhooks.show', ['webhook' => $webhook, 'events' => WebhookEvents::ALL, 'manage' => $request->user()->can('integrations-manage'), 'deliveries' => WebhookDelivery::query()->where('endpoint_id', $webhook->getKey())->orderByDesc('id')->limit(50)->get(), 'secret' => null]);
    }

    public function update(Request $request, WebhookEndpoint $webhook): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'url' => ['required', 'string', 'max:500'], 'events' => ['required', 'array', 'min:1'], 'events.*' => ['string', 'max:80']]);
        $this->webhooks->update($request->user(), $webhook, $data['name'], $data['url'], $data['events']);

        return redirect()->route('webhooks.show', $webhook)->with('status', 'Saved.');
    }

    public function ping(Request $request, WebhookEndpoint $webhook): RedirectResponse
    {
        $delivery = $this->webhooks->ping($request->user(), $webhook);

        return redirect()->route('webhooks.show', $webhook)->with('status', $delivery->status === 'sent' ? 'The test arrived (the receiver answered '.$delivery->response_code.').' : 'The test did not arrive: '.$delivery->error);
    }

    public function activate(Request $request, WebhookEndpoint $webhook): RedirectResponse
    {
        $this->webhooks->setActive($request->user(), $webhook, true);

        return redirect()->route('webhooks.show', $webhook)->with('status', 'The webhook is on.');
    }

    public function deactivate(Request $request, WebhookEndpoint $webhook): RedirectResponse
    {
        $this->webhooks->setActive($request->user(), $webhook, false);

        return redirect()->route('webhooks.show', $webhook)->with('status', 'The webhook is off.');
    }

    public function rotate(Request $request, WebhookEndpoint $webhook): View
    {
        $secret = $this->webhooks->rotate($request->user(), $webhook);

        return view('integrations.webhooks.show', ['webhook' => $webhook->fresh(), 'events' => WebhookEvents::ALL, 'manage' => true, 'deliveries' => WebhookDelivery::query()->where('endpoint_id', $webhook->getKey())->orderByDesc('id')->limit(50)->get(), 'secret' => $secret]);
    }

    public function destroy(Request $request, WebhookEndpoint $webhook): RedirectResponse
    {
        $this->webhooks->delete($request->user(), $webhook);

        return redirect()->route('webhooks.index')->with('status', 'The webhook is removed.');
    }
}
