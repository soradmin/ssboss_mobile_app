import 'dart:async';

import 'package:app_links/app_links.dart';
import 'package:flutter/foundation.dart';

import '../../app_router.dart';

/// Открывает https://ssboss.shop/... (заказ / товар) внутри приложения.
class DeepLinkService {
  DeepLinkService._();

  static final DeepLinkService instance = DeepLinkService._();

  final AppLinks _appLinks = AppLinks();
  StreamSubscription<Uri>? _sub;
  bool _started = false;

  Future<void> start() async {
    if (_started || kIsWeb) return;
    _started = true;

    try {
      final initial = await _appLinks.getInitialLink();
      if (initial != null) {
        await _openWhenReady(initial);
      }
    } catch (e) {
      debugPrint('[DeepLink] initial link error: $e');
    }

    _sub = _appLinks.uriLinkStream.listen(
      (uri) {
        unawaited(_openWhenReady(uri));
      },
      onError: (Object e) {
        debugPrint('[DeepLink] stream error: $e');
      },
    );
  }

  Future<void> dispose() async {
    await _sub?.cancel();
    _sub = null;
    _started = false;
  }

  Future<void> _openWhenReady(Uri uri) async {
    // Даём роутеру и splash дорисоваться после cold start.
    await Future<void>.delayed(const Duration(milliseconds: 350));
    handleUri(uri);
  }

  /// Публично — удобно тестировать и из уведомлений.
  void handleUri(Uri uri) {
    final route = mapToAppRoute(uri);
    if (route == null) {
      debugPrint('[DeepLink] ignore: $uri');
      return;
    }
    debugPrint('[DeepLink] -> $route (from $uri)');
    appRouter.go(route);
  }

  /// https://ssboss.shop/user/order/205 → /order/205
  /// https://ssboss.shop/product/123 → /product/123
  /// https://ssboss.shop/{vendor}/product/123 → /product/123
  /// ssboss://order/205 / ssboss://product/123
  static String? mapToAppRoute(Uri uri) {
    final host = uri.host.toLowerCase();
    final isHttpsHost =
        host == 'ssboss.shop' || host == 'www.ssboss.shop' || host.isEmpty;
    final isCustom = uri.scheme.toLowerCase() == 'ssboss';

    if (!isCustom && !(uri.scheme == 'https' || uri.scheme == 'http') && host.isNotEmpty) {
      return null;
    }
    if (!isCustom && !isHttpsHost) return null;

    final segments = uri.pathSegments
        .where((s) => s.trim().isNotEmpty)
        .map((s) => s.trim())
        .toList();

    if (isCustom) {
      // ssboss://order/205  или ssboss:///order/205
      if (host == 'order' || host == 'product') {
        final id = segments.isNotEmpty ? segments.first : uri.pathSegments.isNotEmpty
            ? uri.pathSegments.first
            : '';
        final n = int.tryParse(id);
        if (n != null && n > 0) return '/$host/$n';
      }
      if (segments.length >= 2) {
        final kind = segments[0];
        final id = int.tryParse(segments[1]);
        if (id != null && id > 0 && (kind == 'order' || kind == 'product')) {
          return '/$kind/$id';
        }
      }
      return null;
    }

    // /user/order/{id}
    if (segments.length >= 3 &&
        segments[0] == 'user' &&
        segments[1] == 'order') {
      final id = int.tryParse(segments[2]);
      if (id != null && id > 0) return '/order/$id';
    }

    // /order/{id}
    if (segments.length >= 2 && segments[0] == 'order') {
      final id = int.tryParse(segments[1]);
      if (id != null && id > 0) return '/order/$id';
    }

    final av = uri.queryParameters['av'];
    final avSuffix =
        (av != null && av.isNotEmpty) ? '?av=${Uri.encodeComponent(av)}' : '';

    // /product/{id}
    if (segments.length >= 2 && segments[0] == 'product') {
      final id = int.tryParse(segments[1]);
      if (id != null && id > 0) return '/product/$id$avSuffix';
    }

    // /{vendor}/product/{id}
    if (segments.length >= 3 && segments[1] == 'product') {
      final id = int.tryParse(segments[2]);
      if (id != null && id > 0) return '/product/$id$avSuffix';
    }

    return null;
  }
}
