import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/material.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:webview_flutter/webview_flutter.dart';


class PushNotificationsManager {
  static final PushNotificationsManager _instance = PushNotificationsManager._internal();
  final FirebaseMessaging _firebaseMessaging = FirebaseMessaging.instance;
  FlutterLocalNotificationsPlugin flutterLocalNotificationsPlugin = FlutterLocalNotificationsPlugin();
  bool _initialized = false;
  bool _listening = false;
  late WebViewController _webviewController;

  PushNotificationsManager._internal();

  static PushNotificationsManager getInstance() {
    return _instance;
  }

  Future<bool> init(WebViewController webviewController, bool shouldAskForPushPermission) async {
    _webviewController = webviewController;
    if(_initialized) { return false; }

    if(!_listening) {
      _listening = true;
      FirebaseMessaging.onMessageOpenedApp.listen(_handleMessage);
      FirebaseMessaging.onMessage.listen(_handleForegroundMessage);
      // FCM can replace the device token at any time, so hand the new one to the page
      _firebaseMessaging.onTokenRefresh.listen((_) => syncTokenToPage());
    }
    // _firebaseMessaging.getInitialMessage().then(_handleMessage);

    var bool = false;

    if(Platform.isAndroid) {
      bool = true;
      flutterLocalNotificationsPlugin.initialize(
        const InitializationSettings(
          android: AndroidInitializationSettings('@mipmap/ic_launcher'),
        ),
        onDidReceiveNotificationResponse: onSelectNotification
      );
    }


    if (Platform.isIOS && !shouldAskForPushPermission) {
      bool = await requestPermission();
    }

    _initialized = bool;
    return bool;
  }

  Future<bool> requestPermission() async {
    NotificationSettings settings = await _firebaseMessaging.requestPermission(
      alert: true,
      announcement: false,
      badge: true,
      carPlay: false,
      criticalAlert: false,
      provisional: false,
      sound: true,
    );
    await _firebaseMessaging.setForegroundNotificationPresentationOptions(
      alert: true,
      badge: true,
      sound: true,
    );
    return settings.authorizationStatus == AuthorizationStatus.authorized;
  }

  Future<void> _handleMessage(RemoteMessage message) async {
    debugPrint('handlePushNotification: ${message.data.toString()}');

    _openUrl(message.data['url']);
  }

  /// Loads the `url` of a push notification in the webview
  void _openUrl(dynamic url) {
    if (url is! String || url.isEmpty) { return; }
    final uri = Uri.tryParse(url);
    if (uri == null || !uri.hasScheme) { return; }
    _webviewController.loadRequest(uri);
  }

  /// Hands the current token to the page without asking for permission.
  /// Does nothing until the user has allowed notifications.
  Future<void> syncTokenToPage() async {
    final settings = await _firebaseMessaging.getNotificationSettings();
    if (settings.authorizationStatus != AuthorizationStatus.authorized &&
        settings.authorizationStatus != AuthorizationStatus.provisional) {
      return;
    }
    sendTokenToPage(await getToken());
  }

  /// Calls `setPushToken(token)` in the page, if the page defines it
  void sendTokenToPage(String? token) {
    if (token == null || token.isEmpty) { return; }
    _webviewController.runJavaScript(
      "if (typeof setPushToken === 'function') { setPushToken(${jsonEncode(token)}); }"
    );
  }

  void _handleForegroundMessage(RemoteMessage message) {
    RemoteNotification? notification = message.notification;
    AndroidNotification? android = message.notification?.android;

    if (notification != null && android != null) {
      flutterLocalNotificationsPlugin.show(
          notification.hashCode,
          notification.title,
          notification.body,
          const NotificationDetails(
            android: AndroidNotificationDetails('pwa_wrapper', 'PWA wrapper',
              importance: Importance.high
            ),
          ),
          payload: jsonEncode(message.data)
      );
    }
  }

  void onSelectNotification(NotificationResponse? response) {
    String? payload = response?.payload;
    debugPrint('onSelectNotification: $payload');
    if (payload == null) { return; }
    var data = jsonDecode(payload);
    if (data is Map) {
      _openUrl(data['url']);
    }
  }

  Future<String?> getToken() {
    return _firebaseMessaging.getToken();
  }

}
