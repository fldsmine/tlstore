import 'package:flutter/material.dart';

Future<void> showProxyInformation(BuildContext context) =>
    showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      showDragHandle: true,
      builder: (sheetContext) {
        final theme = Theme.of(sheetContext);
        final colors = theme.colorScheme;

        return FractionallySizedBox(
          heightFactor: .9,
          child: Column(
            children: [
              Padding(
                padding: const EdgeInsets.fromLTRB(20, 4, 12, 12),
                child: Row(
                  children: [
                    Icon(Icons.shield_outlined,
                        color: colors.primary, size: 27),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Text(
                        'Why do you need a TLStore Proxy?',
                        style: theme.textTheme.titleLarge?.copyWith(
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                    ),
                    IconButton(
                      tooltip: 'Close',
                      onPressed: () => Navigator.pop(sheetContext),
                      icon: const Icon(Icons.close_rounded),
                    ),
                  ],
                ),
              ),
              const Divider(height: 1),
              Expanded(
                child: ListView(
                  padding: const EdgeInsets.fromLTRB(20, 18, 20, 24),
                  children: [
                    Text(
                      'A secure connection. A reliable work environment. '
                      'Access to more opportunities.',
                      style: theme.textTheme.titleMedium?.copyWith(
                        color: colors.primary,
                        fontWeight: FontWeight.w800,
                        height: 1.4,
                      ),
                    ),
                    const SizedBox(height: 12),
                    Text(
                      'TLStore connects individuals with businesses, app '
                      'developers and organisations looking for people to '
                      'test applications, participate in surveys, complete '
                      'promotional assignments and provide genuine user feedback.',
                      style: theme.textTheme.bodyMedium?.copyWith(height: 1.55),
                    ),
                    const SizedBox(height: 12),
                    Text(
                      'Some of these opportunities come from international '
                      'clients, including companies operating in markets such '
                      'as the United States and the United Kingdom. Consequently, '
                      'certain assignments require reviewers to meet specific '
                      'regional network and technical requirements before they '
                      'can participate.',
                      style: theme.textTheme.bodyMedium?.copyWith(height: 1.55),
                    ),
                    const SizedBox(height: 12),
                    Text(
                      'This is where the TLStore Proxy comes in.',
                      style: theme.textTheme.titleSmall?.copyWith(
                        fontWeight: FontWeight.w800,
                        color: colors.primary,
                      ),
                    ),
                    const SizedBox(height: 8),
                    Text(
                      'A proxy provides an alternative network connection '
                      'by routing your internet traffic through a designated '
                      'server. It helps establish a consistent connection '
                      'environment and supports participation in eligible '
                      'region-specific testing assignments.',
                      style: theme.textTheme.bodyMedium?.copyWith(height: 1.55),
                    ),
                    const SizedBox(height: 22),
                    Text(
                      'Why Is a TLStore Proxy Important?',
                      style: theme.textTheme.titleMedium?.copyWith(
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                    const SizedBox(height: 10),

                    _proxyInfoPoint(
                      sheetContext,
                      number: '1',
                      title: 'Enhanced Network Privacy',
                      body: 'A proxy helps protect your original public IP '
                          'address by routing your connection through a '
                          'designated server, adding an extra layer of privacy '
                          'during your online activities.',
                      icon: Icons.visibility_off_outlined,
                    ),
                    _proxyInfoPoint(
                      sheetContext,
                      number: '2',
                      title: 'Consistent Network Connection',
                      body: 'Maintaining a stable network identity helps '
                          'create a more consistent working environment, '
                          'particularly when participating in assignments '
                          'that require controlled testing conditions.',
                      icon: Icons.wifi_tethering_rounded,
                    ),
                    _proxyInfoPoint(
                      sheetContext,
                      number: '3',
                      title: 'Access to International Assignments',
                      body: 'Some international clients require applications '
                          'to be tested within specific geographical markets. '
                          'Where authorised and applicable, a compatible proxy '
                          'allows reviewers to connect through supported '
                          'locations such as the United States and the '
                          'United Kingdom.',
                      icon: Icons.public_rounded,
                    ),
                    _proxyInfoPoint(
                      sheetContext,
                      number: '4',
                      title: 'Improved Testing Compatibility',
                      body: 'Certain applications and digital services '
                          'operate differently across regions. A proxy helps '
                          'reviewers access the appropriate testing environment '
                          'when an assignment requires regional compatibility '
                          'checks.',
                      icon: Icons.devices_rounded,
                    ),
                    _proxyInfoPoint(
                      sheetContext,
                      number: '5',
                      title: 'Reduced Network Disruptions',
                      body: 'A consistent connection can help minimise '
                          'unexpected changes in network identity that may '
                          'interfere with certain testing activities or trigger '
                          'additional security checks.',
                      icon: Icons.network_check_rounded,
                    ),
                    _proxyInfoPoint(
                      sheetContext,
                      number: '6',
                      title: 'Reviewer Eligibility and Verification',
                      body: 'An active, verified TLStore Proxy is part of '
                          'the technical eligibility requirements for '
                          'participating in designated assignments. It helps '
                          'TLStore maintain a more standardised and accountable '
                          'testing environment.',
                      icon: Icons.verified_user_outlined,
                    ),

                    const SizedBox(height: 18),
                    Card(
                      color: colors.secondaryContainer,
                      child: Padding(
                        padding: const EdgeInsets.all(15),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              'WHY IS IT A REQUIREMENT?',
                              style: theme.textTheme.titleSmall?.copyWith(
                                color: colors.onSecondaryContainer,
                                fontWeight: FontWeight.w800,
                              ),
                            ),
                            const SizedBox(height: 10),
                            Text(
                              'TLStore works with clients across different '
                              'industries and geographical locations. Each '
                              'client may have specific technical requirements '
                              'for the people participating in their assignments.',
                              style: theme.textTheme.bodyMedium?.copyWith(
                                color: colors.onSecondaryContainer,
                                height: 1.5,
                              ),
                            ),
                            const SizedBox(height: 10),
                            Text(
                              'To maintain the quality, reliability and '
                              'integrity of our review operations, TLStore '
                              'requires reviewers to activate a compatible '
                              'proxy before accessing assignments that have '
                              'this requirement.',
                              style: theme.textTheme.bodyMedium?.copyWith(
                                color: colors.onSecondaryContainer,
                                height: 1.5,
                              ),
                            ),
                            const SizedBox(height: 12),
                            Text(
                              'Please note:',
                              style: theme.textTheme.titleSmall?.copyWith(
                                color: colors.onSecondaryContainer,
                                fontWeight: FontWeight.w800,
                              ),
                            ),
                            const SizedBox(height: 5),
                            Text(
                              'Not every assignment requires the same network '
                              'location. Proxy requirements may vary depending '
                              'on the client\'s instructions and the nature '
                              'of the task.',
                              style: theme.textTheme.bodyMedium?.copyWith(
                                color: colors.onSecondaryContainer,
                                height: 1.5,
                              ),
                            ),
                            const SizedBox(height: 10),
                            Text(
                              'Without an active and verified proxy where '
                              'one is required, access to certain assignments '
                              'and submission features may be restricted.',
                              style: theme.textTheme.bodyMedium?.copyWith(
                                color: colors.onSecondaryContainer,
                                height: 1.5,
                                fontWeight: FontWeight.w600,
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),

                    const SizedBox(height: 22),
                    Center(
                      child: Icon(
                        Icons.workspace_premium_rounded,
                        color: colors.primary,
                        size: 32,
                      ),
                    ),
                    const SizedBox(height: 10),
                    Text(
                      'YOUR WORK. YOUR CONNECTION. MORE OPPORTUNITIES.',
                      textAlign: TextAlign.center,
                      style: theme.textTheme.titleMedium?.copyWith(
                        color: colors.primary,
                        fontWeight: FontWeight.w900,
                        height: 1.4,
                      ),
                    ),
                    const SizedBox(height: 12),
                    Text(
                      'At TLStore, we believe that professional assignments '
                      'require a reliable working environment.',
                      textAlign: TextAlign.center,
                      style: theme.textTheme.bodyMedium?.copyWith(height: 1.5),
                    ),
                    const SizedBox(height: 10),
                    Text(
                      'Get your TLStore Proxy activated, meet the necessary '
                      'technical requirements and prepare yourself for eligible '
                      'local and international testing opportunities.',
                      textAlign: TextAlign.center,
                      style: theme.textTheme.bodyMedium?.copyWith(height: 1.5),
                    ),
                    const SizedBox(height: 14),
                    Text(
                      'Activate your proxy. Complete your reviewer setup. '
                      'Get ready to work with TLStore.',
                      textAlign: TextAlign.center,
                      style: theme.textTheme.titleSmall?.copyWith(
                        fontWeight: FontWeight.w800,
                        height: 1.5,
                      ),
                    ),
                  ],
                ),
              ),
              SafeArea(
                top: false,
                child: Padding(
                  padding: const EdgeInsets.fromLTRB(20, 8, 20, 12),
                  child: SizedBox(
                    width: double.infinity,
                    child: FilledButton(
                      onPressed: () => Navigator.pop(sheetContext),
                      child: const Text('Continue to proxy add-ons'),
                    ),
                  ),
                ),
              ),
            ],
          ),
        );
      },
    );


Widget _proxyInfoPoint(
  BuildContext context, {
  required String number,
  required String title,
  required String body,
  required IconData icon,
}) {
  final theme = Theme.of(context);
  final colors = theme.colorScheme;

  return Padding(
    padding: const EdgeInsets.symmetric(vertical: 6),
    child: Card(
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(13),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            CircleAvatar(
              radius: 18,
              backgroundColor: colors.primaryContainer,
              foregroundColor: colors.onPrimaryContainer,
              child: Text(
                number,
                style: const TextStyle(
                  fontWeight: FontWeight.w800,
                ),
              ),
            ),
            const SizedBox(width: 11),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Icon(icon, size: 18, color: colors.primary),
                      const SizedBox(width: 7),
                      Expanded(
                        child: Text(
                          title,
                          style: theme.textTheme.titleSmall?.copyWith(
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 5),
                  Text(
                    body,
                    style: theme.textTheme.bodySmall?.copyWith(
                      height: 1.45,
                      color: colors.onSurfaceVariant,
                    ),
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    ),
  );
}
