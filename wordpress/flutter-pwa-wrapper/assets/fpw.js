/**
 * Talks to the Flutter PWA Wrapper app.
 *
 * The app calls `setPushToken(token)` after the page asked for it through
 * `flutterChannel`. Once notifications are allowed it also calls it after
 * every page load and whenever Firebase replaces the token, which keeps the
 * stored token and its user up to date without asking for permission again.
 */
(function () {
  'use strict';

  var cfg = window.fpwSettings;
  if (!cfg) { return; }

  var STORAGE_KEY = 'fpw_registered';
  var ONE_DAY = 24 * 60 * 60 * 1000;
  var sending = {};
  var themeHandler = typeof window.setPushToken === 'function' ? window.setPushToken : null;

  function alreadyRegistered(id) {
    try {
      var saved = JSON.parse(window.localStorage.getItem(STORAGE_KEY) || 'null');
      return !!saved && saved.id === id && Date.now() - saved.time < ONE_DAY;
    } catch (e) {
      return false;
    }
  }

  function remember(id) {
    try {
      window.localStorage.setItem(STORAGE_KEY, JSON.stringify({ id: id, time: Date.now() }));
    } catch (e) { /* private mode */ }
  }

  function setPushToken(token) {
    if (themeHandler) {
      try { themeHandler(token); } catch (e) { /* keep going */ }
    }
    if (typeof token !== 'string' || token.length < 32) { return; }

    // The same device is saved again when another user logs in on it.
    var id = cfg.userId + ':' + token;
    if (alreadyRegistered(id) || sending[id]) { return; }
    sending[id] = true;
    // Forget the last registration first: if the answer to this one gets lost,
    // the old entry must not hide a later change back to that user.
    try { window.localStorage.removeItem(STORAGE_KEY); } catch (e) { /* private mode */ }

    var headers = { 'Content-Type': 'application/json' };
    if (cfg.nonce) { headers['X-WP-Nonce'] = cfg.nonce; }

    window.fetch(cfg.endpoint, {
      method: 'POST',
      credentials: 'same-origin',
      headers: headers,
      body: JSON.stringify({ token: token })
    }).then(function (response) {
      if (response.ok) { remember(id); }
    }).catch(function () { /* tried again on the next page load */ }).then(function () {
      delete sending[id];
    });
  }

  function inApp() {
    return !!(window.flutterChannel && typeof window.flutterChannel.postMessage === 'function');
  }

  /** Asks the app for push permission and the token. Returns false outside the app. */
  function enablePush() {
    if (!inApp()) { return false; }
    window.flutterChannel.postMessage('getPushToken');
    return true;
  }

  function onAppReady() {
    document.documentElement.classList.add('fpw-in-app');

    var buttons = document.querySelectorAll('[data-fpw-enable-push]');
    for (var i = 0; i < buttons.length; i++) {
      buttons[i].hidden = false;
      buttons[i].addEventListener('click', enablePush);
    }

    if (cfg.autoAsk) { enablePush(); }
  }

  // The app adds `flutterChannel` around page load, so look for it for a few seconds.
  function waitForApp(triesLeft) {
    if (inApp()) {
      onAppReady();
    } else if (triesLeft > 0) {
      window.setTimeout(function () { waitForApp(triesLeft - 1); }, 250);
    }
  }

  window.setPushToken = setPushToken;
  window.fpwEnablePush = enablePush;

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { waitForApp(20); });
  } else {
    waitForApp(20);
  }
})();
