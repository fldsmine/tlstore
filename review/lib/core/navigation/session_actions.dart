import 'package:flutter/material.dart';

import '../../services/auth_api.dart';
import '../../services/push_notification_service.dart';
import '../../widgets/auth_components.dart';
import 'app_routes.dart';
import 'auth_session.dart';

/// The one sign-out flow, shared by the dashboard shell and the routed screens
/// so both ask for confirmation and both end on `/login`.
Future<void> signOutFromApp(
  BuildContext context, {
  required AuthApi api,
  required String token,
}) async {
  final shouldLogout = await showDialog<bool>(
    context: context,
    builder: (dialogContext) => AlertDialog(
      title: const Text('Sign out?'),
      content: const Text('Are you sure you want to sign out of TrustLens?'),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(dialogContext, false),
          child: const Text('Cancel'),
        ),
        FilledButton(
          onPressed: () => Navigator.pop(dialogContext, true),
          child: const Text('Sign out'),
        ),
      ],
    ),
  );
  if (shouldLogout != true || !context.mounted) return;

  await PushNotificationService.instance.disconnect(api, token);
  try {
    await api.logout(token);
  } on AuthException catch (error) {
    if (context.mounted) showAuthMessage(context, error.message);
  }
  if (!context.mounted) return;

  leaveSession(context);
}

/// Drop the session and let the router move to sign-in.
void leaveSession(BuildContext context) {
  AuthSession.instance.signOut();
  goAndClearStack(context, AppRoutePaths.login);
}
