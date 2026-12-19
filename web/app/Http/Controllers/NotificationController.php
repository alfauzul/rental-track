<?php

namespace App\Http\Controllers;

use App\Support\Notify;
use App\Support\WebPush;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The bell list, each person's notification choices, and the devices that get phone alerts. */
class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $items = DB::table('user_notifications')->where('staff_id', $request->user()->id)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get();

        return view('notifications.index', ['items' => $items]);
    }

    /** Opens what the notification is about, and marks it read. */
    public function open(Request $request, int $id)
    {
        $n = DB::table('user_notifications')->where('staff_id', $request->user()->id)->where('id', $id)->first();
        abort_unless($n, 404);
        DB::table('user_notifications')->where('id', $id)->whereNull('read_at')->update(['read_at' => now()]);

        return redirect()->to($n->url ?: route('notifications'));
    }

    public function readAll(Request $request)
    {
        DB::table('user_notifications')->where('staff_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return redirect()->route('notifications')->with('status', 'All marked as read.');
    }

    /** Clear all: removes every notification in the person's list (zul 19 Dec, update-51). */
    public function clearAll(Request $request)
    {
        $n = DB::table('user_notifications')->where('staff_id', $request->user()->id)->delete();

        return redirect()->route('notifications')->with('status', $n ? 'All notifications cleared.' : 'Nothing to clear.');
    }

    public function settings(Request $request)
    {
        $me = $request->user();
        $allowed = Notify::allowedTypes($me);
        $groups = collect(Notify::TYPES)->only($allowed)->groupBy(fn ($t) => $t[0], true);

        return view('notifications.settings', [
            'me' => $me, 'groups' => $groups, 'off' => Notify::offTypes($me),
            'vapid' => WebPush::publicKey(),
            'devices' => DB::table('push_subscriptions')->where('staff_id', $me->id)->orderByDesc('created_at')->get(),
        ]);
    }

    public function save(Request $request)
    {
        $me = $request->user();
        $data = $request->validate(['enabled' => ['nullable', 'boolean'], 'types' => ['nullable', 'array'], 'types.*' => ['string']]);
        $on = array_intersect(array_keys(Notify::TYPES), $data['types'] ?? []);
        // Only kinds shown to the person are switched off; others (no access now) stay as they were.
        $off = array_values(array_unique(array_merge(
            array_diff(Notify::offTypes($me), Notify::allowedTypes($me)),
            array_diff(Notify::allowedTypes($me), $on),
        )));
        $me->forceFill(['notify_enabled' => $request->boolean('enabled'), 'notify_off' => $off ? implode(',', $off) : null])->save();

        return redirect()->route('notifications.settings')->with('status', $me->notify_enabled ? 'Notification choices saved.' : 'Notifications are off.');
    }

    /** The browser on this device allowed alerts: keep its push address. */
    public function subscribe(Request $request)
    {
        $data = $request->validate([
            'endpoint' => ['required', 'url:https', 'max:2000'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'device' => ['nullable', 'string', 'max:255'],
        ]);
        if (strlen(WebPush::unb64($data['keys']['p256dh'])) !== 65 || strlen(WebPush::unb64($data['keys']['auth'])) !== 16) {
            return response()->json(['message' => 'This browser gave keys that do not look right.'], 422);
        }
        DB::table('push_subscriptions')->updateOrInsert(['endpoint_hash' => hash('sha256', $data['endpoint'])], [
            'staff_id' => $request->user()->id, 'endpoint' => $data['endpoint'],
            'p256dh' => $data['keys']['p256dh'], 'auth' => $data['keys']['auth'],
            'device' => $data['device'] ?? null, 'created_at' => now(),
        ]);

        return response()->json(['ok' => true]);
    }

    public function unsubscribe(Request $request)
    {
        $data = $request->validate(['endpoint' => ['nullable', 'string', 'max:2000'], 'id' => ['nullable', 'integer']]);
        $q = DB::table('push_subscriptions')->where('staff_id', $request->user()->id);
        if (! empty($data['id'])) {
            $q->where('id', $data['id'])->delete();
        } elseif (! empty($data['endpoint'])) {
            $q->where('endpoint_hash', hash('sha256', $data['endpoint']))->delete();
        }

        return $request->expectsJson() ? response()->json(['ok' => true])
            : redirect()->route('notifications.settings')->with('status', 'Device removed. It will not get alerts any more.');
    }

    /** A test to the person themself: bell list and every device of theirs. */
    public function test(Request $request)
    {
        $me = $request->user();
        $id = DB::table('user_notifications')->insertGetId([
            'staff_id' => $me->id, 'type' => 'test', 'title' => 'Test notification',
            'body' => 'Notifications are working on this device.', 'url' => route('notifications.settings'), 'created_at' => now(),
        ]);
        $subs = DB::table('push_subscriptions')->where('staff_id', $me->id)->get();
        $sent = WebPush::send($subs, ['title' => 'Test notification', 'body' => 'Notifications are working on this device.',
            'url' => route('notifications.settings'), 'tag' => 'test', 'badge' => 1]);

        $msg = $subs->isEmpty()
            ? 'Test added to your bell list. No device has phone alerts turned on yet.'
            : "Test sent to $sent of ".$subs->count().' device'.($subs->count() === 1 ? '' : 's').'.';

        return $request->expectsJson() ? response()->json(['message' => $msg, 'sent' => $sent, 'id' => $id])
            : redirect()->route('notifications.settings')->with('status', $msg);
    }
}
