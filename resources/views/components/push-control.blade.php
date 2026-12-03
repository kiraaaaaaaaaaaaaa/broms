@props(['variant' => 'compact'])

{{-- Turn push notifications on/off for this device. Driven by public/js/push.js;
     hidden until the script works out which state applies. Not shown while
     an administrator acts as another user (App\Services\Impersonation). --}}
@unless(\App\Services\Impersonation::isActive())
<div {{ $attributes->class(['push-control', 'push-control--' . $variant]) }} data-push-control hidden>
    <div class="push-control-text">
        <strong class="push-control-title" data-push-show="off">Get reminders on this device</strong>
        <strong class="push-control-title" data-push-show="on">Notifications are on for this device</strong>
        <strong class="push-control-title" data-push-show="blocked">Notifications are blocked</strong>
        <strong class="push-control-title" data-push-show="ios-install">Get reminders on your iPhone</strong>
        <strong class="push-control-title" data-push-show="unsupported unavailable">Device notifications unavailable</strong>

        <span class="push-control-hint" data-push-show="off">Due tasks, upcoming activities and new assignments, even when BROMS is closed.</span>
        <span class="push-control-hint" data-push-show="blocked">Allow notifications for this site in your browser or phone settings, then reload.</span>
        <span class="push-control-hint" data-push-show="ios-install">In Safari, tap Share, then Add to Home Screen. Open BROMS from the Home Screen and turn notifications on there (iOS 16.4 or later).</span>
        <span class="push-control-hint" data-push-show="unsupported">This browser can't receive notifications. Try Chrome on Android, or the Home Screen app on iPhone.</span>
        <span class="push-control-hint" data-push-show="unavailable">Notifications haven't been set up on the server yet.</span>
        <span class="push-control-note" data-push-note hidden></span>
    </div>

    <div class="push-control-actions">
        <button type="button" class="push-control-button push-control-button--primary" data-push-action="enable" data-push-show="off">Turn on</button>
        <button type="button" class="push-control-button" data-push-action="test" data-push-show="on">Send test</button>
        <button type="button" class="push-control-button" data-push-action="disable" data-push-show="on">Turn off</button>
    </div>
</div>
@endunless
