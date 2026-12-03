<?php

namespace App\Http\Controllers;

use App\Notifications\TestPushNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Device push subscriptions for the signed-in user (Web Push).
 * One user can have several devices; each browser/phone is one row in
 * push_subscriptions, keyed by its unique endpoint URL.
 *
 * Called as JSON by public/js/push.js (turn on / off / test) and by the
 * service worker public/sw.js (resubscribe). Routes in routes/web.php are
 * behind auth, not-impersonating and a throttle. Every action works on the
 * signed-in user's subscriptions, with one exception: subscribing a browser
 * endpoint that another account already registered (a shared device) moves
 * it to this user, and the other account's row is deleted
 * (HasPushSubscriptions::updatePushSubscription looks endpoints up across
 * all users).
 */
class PushSubscriptionController extends Controller
{
    /**
     * Endpoints turned on in this session. Signing out removes them
     * (AuthenticatedSessionController::destroy), so a shared PC does not
     * keep showing the previous person's notifications.
     */
    public const SESSION_KEY = 'push_endpoints';

    /**
     * POST /push/subscribe (push.subscribe). Saves (or refreshes) this
     * browser's push subscription for the user and remembers the endpoint in
     * the session so sign-out can remove it. If another account owns the same
     * endpoint (shared device), that account's row is deleted and a new one
     * is created for this user. Returns {subscribed: true}.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validateSubscription($request->all());

        $request->user()->updatePushSubscription(
            $data['endpoint'],
            $data['keys']['p256dh'],
            $data['keys']['auth'],
            'aes128gcm',
        );

        $this->rememberEndpoint($request, $data['endpoint']);

        return response()->json(['subscribed' => true]);
    }

    /**
     * POST /push/unsubscribe (push.unsubscribe). Deletes the user's
     * subscription for the given endpoint. Returns {subscribed: false}.
     */
    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'url:https', 'max:500'],
        ]);

        $request->user()->deletePushSubscription($data['endpoint']);

        return response()->json(['subscribed' => false]);
    }

    /**
     * POST /push/test (push.test, throttled 5 a minute). Sends a
     * TestPushNotification to all of the user's devices. Returns {sent: true},
     * or 422 with a message when no device is subscribed.
     */
    public function test(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->pushSubscriptions()->exists()) {
            return response()->json(['message' => 'This account has no device turned on yet.'], 422);
        }

        $user->notify(new TestPushNotification);

        return response()->json(['sent' => true]);
    }

    /**
     * The browser rotated a subscription: replace the old one, if it is this user's.
     *
     * POST /push/resubscribe (push.resubscribe), called by the service
     * worker. The route is CSRF-exempt because the service worker has no
     * token, so it may only replace a subscription the user already owns:
     * an unknown old endpoint returns 404 and nothing is saved. As in store(),
     * a new endpoint already held by another account is taken over and that
     * account's row deleted.
     */
    public function resubscribe(Request $request): JsonResponse
    {
        $request->validate([
            'old_endpoint' => ['required', 'string', 'url:https', 'max:500'],
            'subscription' => ['required', 'array'],
        ]);

        $user = $request->user();
        $old = $user->pushSubscriptions()->where('endpoint', $request->input('old_endpoint'))->first();

        if (! $old) {
            return response()->json(['subscribed' => false], 404);
        }

        $data = $this->validateSubscription($request->input('subscription', []));

        $old->delete();
        $user->updatePushSubscription($data['endpoint'], $data['keys']['p256dh'], $data['keys']['auth'], 'aes128gcm');
        $this->rememberEndpoint($request, $data['endpoint']);

        return response()->json(['subscribed' => true]);
    }

    /**
     * Add the endpoint to the session list (SESSION_KEY) that sign-out uses
     * to remove this session's subscriptions.
     */
    private function rememberEndpoint(Request $request, string $endpoint): void
    {
        $endpoints = (array) $request->session()->get(self::SESSION_KEY, []);

        if (! in_array($endpoint, $endpoints, true)) {
            // A few devices at most per session; keep the list small.
            $request->session()->put(self::SESSION_KEY, array_slice([...$endpoints, $endpoint], -5));
        }
    }

    /**
     * Validate a browser PushSubscription (as from subscription.toJSON()):
     * an https endpoint plus its p256dh and auth keys.
     *
     * @param  array<string, mixed>  $input
     * @return array{endpoint: string, keys: array{p256dh: string, auth: string}}
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    private function validateSubscription(array $input): array
    {
        return validator($input, [
            'endpoint' => ['required', 'string', 'url:https', 'max:500'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
        ])->validate();
    }
}
