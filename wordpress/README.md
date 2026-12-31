# WordPress plugin

`flutter-pwa-wrapper/` is a WordPress plugin for sites that are wrapped with this Flutter app. It is the website half of the setup: you still build the app yourself (see the [main README](../README.md)).

What it does:

- adds the JavaScript that asks the app for the push token (no theme changes needed)
- stores the tokens, tied to the logged-in user when there is one
- sends push notifications through Firebase Cloud Messaging: a test notification from the settings page, and optionally one for every newly published post
- shows the `SETTINGS` block for `lib/main.dart`, filled in for your site

## Install

1. Zip the `flutter-pwa-wrapper` folder and upload it in WordPress under **Plugins > Add New > Upload Plugin** (or copy the folder to `wp-content/plugins/`).
2. Activate it and open **Settings > App Push**. The page walks through the rest.

You need a Firebase service account key (Firebase console > Project settings > Service accounts > Generate new private key). The key lets its holder send notifications to your app. Paste it on the settings page, or keep it out of the database:

```php
// wp-config.php
define( 'FPW_SERVICE_ACCOUNT_FILE', '/path/outside/webroot/service-account.json' );
```

## Asking for permission

By default the page asks for notification permission as soon as the app opens it. To ask with a button instead, turn that off in the settings and use the shortcode. The button is hidden outside the app:

```
[fpw_enable_push label="Enable notifications"]
```

or call `fpwEnablePush()` from your own JavaScript. Inside the app the `<html>` element has the class `fpw-in-app`.

## For developers

```php
// to every device
fpw_send_push( 'Title', 'Text', 'https://example.com/page-to-open/' );

// to the devices of one user
fpw_send_push( 'Your order shipped', '', $order_url, $user_id );

// change or skip (return false) the notification of a published post
add_filter( 'fpw_post_push', function ( $push, $post ) {
	$push['title'] = 'New: ' . $push['title'];
	return $push;
}, 10, 2 );
```

Notifications are sent in the background by WP-Cron, about 20 seconds of sending per run. When Firebase is busy the plugin waits (1 to 16 minutes, or as long as Firebase asks) and continues where it stopped. Tokens that Firebase reports as unregistered are deleted.

## Good to know

- A device belongs to whoever used it last. The app hands over its token on every page load once notifications are allowed, so after logging out it counts as anonymous and only gets notifications that go to all devices.
- Tapping a notification opens its URL in the app while the app is running or in the background. If the app was closed completely, it opens the start page.
- `POST /wp-json/fpw/v1/token` is public, because visitors who are not logged in register too. New devices are limited to 30 per hour per IP address (filter `fpw_token_rate_limit`).
- Deleting the plugin in WordPress removes its table and options.
