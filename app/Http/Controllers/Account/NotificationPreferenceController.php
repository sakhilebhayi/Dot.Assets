<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Services\Notifications\NoticeCatalogue;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** A person's own notices: the recent ones, and their choices for each category (spec section 32). Public: the one-click unsubscribe from a mail. */
class NotificationPreferenceController extends Controller
{
    public function edit(Request $request): View
    {
        $user = $request->user();
        $preferences = NotificationPreference::query()->where('user_id', $user->getKey())->get()->keyBy('category');

        return view('account.notifications', [
            'categories' => NoticeCatalogue::categories(), 'preferences' => $preferences, 'notices' => $user->notifications()->limit(30)->get(), 'unread' => $user->unreadNotifications()->count(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'prefs' => ['required', 'array'], 'prefs.*.mail' => ['nullable', 'boolean'], 'prefs.*.in_app' => ['nullable', 'boolean'], 'prefs.*.digest' => ['nullable', 'in:off,daily'],
            'prefs.*.quiet_from' => ['nullable', 'date_format:H:i'], 'prefs.*.quiet_until' => ['nullable', 'date_format:H:i'],
        ]);

        foreach (NoticeCatalogue::categories() as $category) {
            $in = $data['prefs'][$category] ?? [];
            $alerts = $category === NoticeCatalogue::ALERTS;
            NotificationPreference::query()->updateOrCreate(['user_id' => $request->user()->getKey(), 'category' => $category], [
                'mail' => (bool) ($in['mail'] ?? false), 'in_app' => $alerts ? (bool) ($in['in_app'] ?? false) : true,
                'digest' => $alerts ? ($in['digest'] ?? 'off') : 'off',
                'quiet_from' => $alerts && filled($in['quiet_from'] ?? null) && filled($in['quiet_until'] ?? null) ? $in['quiet_from'] : null,
                'quiet_until' => $alerts && filled($in['quiet_from'] ?? null) && filled($in['quiet_until'] ?? null) ? $in['quiet_until'] : null,
            ]);
        }

        return back()->with('status', 'Your choices are saved.');
    }

    public function readAll(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return back()->with('status', 'Everything is marked as read.');
    }

    /** The one-click unsubscribe: a signed address from a mail, no sign-in. It switches that category's e-mail off and nothing else. */
    public function unsubscribe(Request $request, User $user, string $category): View
    {
        abort_unless(in_array($category, NoticeCatalogue::categories(), true), 404);

        NotificationPreference::query()->updateOrCreate(['user_id' => $user->getKey(), 'category' => $category], ['mail' => false, 'digest' => 'off']);

        return view('account.unsubscribed', ['category' => $category]);
    }
}
