import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:review/screens/payout_screen.dart';
import 'package:review/services/auth_api.dart';

/// Mirrors the three signals `_buildAccountSetupCard` reads on the home screen:
/// an active marketplace plan, a withdrawal PIN and a saved payout profile.
Map<String, dynamic> _user({
  bool plan = false,
  bool pin = false,
  bool payout = false,
}) => {
  'id': 7,
  'full_name': 'Ada Tester',
  'preferred_currency': 'USD',
  'has_password': true,
  'security_pin_set': pin,
  'payout_profile': payout
      ? {
          'withdrawal_option_id': 2,
          'details': {'account_number': '0001234567'},
        }
      : null,
  'subscription_context': {
    'active_marketplace': plan
        ? {'id': 1, 'subscription_plan_id': 3, 'status': 'active'}
        : null,
    'active_marketplaces': plan
        ? [
            {
              'id': 1,
              'subscription_plan_id': 3,
              'group_key': 'group_b',
              'status': 'active',
            },
          ]
        : <Map<String, dynamic>>[],
    'catalog': {'subscription_groups': <Map<String, dynamic>>[]},
    'wallets': <Map<String, dynamic>>[],
  },
};

AuthApi _api(Map<String, dynamic> me) => AuthApi(
  client: MockClient((request) async {
    final path = request.url.path;
    final Map<String, dynamic> body;
    if (path.endsWith('/exchange-rates')) {
      body = {
        'data': [
          {'quote_currency': 'USD', 'rate': '1'},
        ],
      };
    } else if (path.endsWith('/withdrawal-options')) {
      body = {
        'data': [
          {
            'id': 2,
            'option_id': 'bank_transfer',
            'label': 'Bank transfer',
            'fields': ['account_number'],
            'currency': 'USD',
            'is_available': true,
            'min_withdrawal': '1',
            'order': 1,
          },
        ],
      };
    } else if (path.endsWith('/wallets')) {
      body = {
        'data': [
          {
            'id': 1,
            'type': 'review',
            'label': 'Review wallet',
            'currency': 'USD',
            'balance_minor': 500000,
            'available_balance_minor': 500000,
            'withdrawal_enabled': true,
          },
        ],
      };
    } else if (path.endsWith('/withdrawals')) {
      body = {'data': <Map<String, dynamic>>[]};
    } else if (path.endsWith('/me')) {
      body = {'data': me};
    } else {
      body = {'data': <Map<String, dynamic>>[]};
    }
    return http.Response(
      jsonEncode(body),
      200,
      headers: {'content-type': 'application/json'},
    );
  }),
);

/// Explicit pumps rather than `pumpAndSettle`, so the indeterminate loading
/// indicators can never make the test hang.
Future<void> _settle(WidgetTester tester) async {
  for (var i = 0; i < 6; i++) {
    await tester.pump(const Duration(milliseconds: 100));
  }
}

void main() {
  testWidgets('payouts stay locked until the account setup is complete', (
    tester,
  ) async {
    await tester.pumpWidget(
      MaterialApp(
        home: PayoutScreen(api: _api(_user()), token: 'test-token'),
      ),
    );
    await _settle(tester);

    expect(find.text('Complete Your Setup'), findsOneWidget);
    expect(find.text('Activate a plan'), findsOneWidget);
    expect(find.text('0 of 3 steps completed'), findsOneWidget);
    // The withdrawal form itself must not be reachable.
    expect(find.text('A little closer to payday.'), findsNothing);
    expect(find.text('Continue'), findsNothing);
  });

  testWidgets('the payout form opens once plan, PIN and details are in place', (
    tester,
  ) async {
    await tester.pumpWidget(
      MaterialApp(
        home: PayoutScreen(
          api: _api(_user(plan: true, pin: true, payout: true)),
          token: 'test-token',
        ),
      ),
    );
    await _settle(tester);

    expect(find.text('Complete Your Setup'), findsNothing);
    expect(find.text('A little closer to payday.'), findsOneWidget);
    expect(find.text('Continue'), findsOneWidget);
  });
}
