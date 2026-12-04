<?php

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Models\NotificationPreference;
use App\Models\SmsNumber;
use App\Models\User;
use App\Notifications\AssetsNotification;
use App\Services\Notifications\NoticeCatalogue;
use App\Services\Notifications\Sms\Sms;
use App\Support\CurrentOrganisation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** A person's own notices: the recent ones, and their choices for each category (spec section 32). Public: the one-click unsubscribe from a mail. */
class NotificationPreferenceController extends Controller
{
    public function __construct(private readonly Sms $sms) {}

    public function edit(Request $request): View
    {
        $user = $request->user();
        $preferences = NotificationPreference::query()->where('user_id', $user->getKey())->get()->keyBy('category');

        return view('account.notifications', [
            'categories' => NoticeCatalogue::categories(), 'preferences' => $preferences, 'notices' => AssetsNotification::inOrganisation($user->notifications(), CurrentOrganisation::id())->limit(30)->get(), 'unread' => AssetsNotification::inOrganisation($user->unreadNotifications(), CurrentOrganisation::id())->count(),
            'smsAvailable' => $this->sms->available(), 'smsRow' => SmsNumber::query()->where('user_id', $user->getKey())->first(), 'smsTypes' => collect(NoticeCatalogue::SMS_TYPES)->map(fn ($t) => NoticeCatalogue::describe($t))->all(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'prefs' => ['required', 'array'], 'prefs.*.mail' => ['nullable', 'boolean'], 'prefs.*.in_app' => ['nullable', 'boolean'], 'prefs.*.digest' => ['nullable', 'in:off,daily'],
            'prefs.*.quiet_from' => ['nullable', 'date_format:H:i', 'required_with:prefs.*.quiet_until'], 'prefs.*.quiet_until' => ['nullable', 'date_format:H:i', 'required_with:prefs.*.quiet_from'], 'prefs.*.sms' => ['nullable', 'boolean'],
        ], [
            'prefs.*.quiet_from.required_with' => 'Quiet hours need both a start and an end. Fill in both, or clear both.',
            'prefs.*.quiet_until.required_with' => 'Quiet hours need both a start and an end. Fill in both, or clear both.',
        ]);

        foreach (NoticeCatalogue::categories() as $category) {
            $in = $data['prefs'][$category] ?? [];
            $alerts = $category === NoticeCatalogue::ALERTS;
            $keepSms = ! $this->sms->available() ? [] : ['sms' => (bool) ($in['sms'] ?? false)];
            NotificationPreference::query()->updateOrCreate(['user_id' => $request->user()->getKey(), 'category' => $category], $keepSms + [
                'mail' => (bool) ($in['mail'] ?? false), 'in_app' => $alerts ? (bool) ($in['in_app'] ?? false) : true,
                'digest' => $alerts ? ($in['digest'] ?? 'off') : 'off',
                'quiet_from' => $alerts && filled($in['quiet_from'] ?? null) && filled($in['quiet_until'] ?? null) ? $in['quiet_from'] : null,
                'quiet_until' => $alerts && filled($in['quiet_from'] ?? null) && filled($in['quiet_until'] ?? null) ? $in['quiet_until'] : null,
            ]);
        }

        return back()->with('status', 'Your choices are saved.');
    }

    public function smsStart(Request $request): RedirectResponse
    {
        $data = $request->validate(['number' => ['required', 'string', 'max:30']]);
        $this->sms->start($request->user(), $data['number']);

        return back()->with('status', 'A code is on its way to that number.');
    }

    public function smsConfirm(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $this->sms->confirm($request->user(), $data['code']);

        return back()->with('status', 'Your number is confirmed.');
    }

    public function smsRemove(Request $request): RedirectResponse
    {
        $this->sms->remove($request->user());
        NotificationPreference::query()->where('user_id', $request->user()->getKey())->update(['sms' => false]);

        return back()->with('status', 'Your number is removed.');
    }

    public function readAll(Request $request): RedirectResponse
    {
        AssetsNotification::inOrganisation($request->user()->unreadNotifications(), CurrentOrganisation::id())->update(['read_at' => now()]);

        return back()->with('status', 'Everything is marked as read.');
    }

    /**
     * The unsubscribe link in a mail: a signed, expiring address, no sign-in. Opening it (GET: a person, or a mail scanner or link preview) only shows a page with a
     * button; the choice changes on POST, which is what the RFC 8058 one-click header sends (EA review N2). It switches that category's e-mail off and nothing else.
     */
    public function unsubscribe(Request $request, User $user, string $category): View
    {
        abort_unless(in_array($category, NoticeCatalogue::categories(), true), 404);

        if ($request->isMethod('get')) {
            return view('account.unsubscribe-confirm', ['category' => $category, 'action' => $request->fullUrl()]);
        }

        NotificationPreference::query()->updateOrCreate(['user_id' => $user->getKey(), 'category' => $category], ['mail' => false, 'digest' => 'off']);

        return view('account.unsubscribed', ['category' => $category]);
    }
}
