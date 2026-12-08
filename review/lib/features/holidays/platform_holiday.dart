import 'package:flutter/material.dart';

/// The platform's holiday break, as `/api/v1/platform-holiday` reports it.
///
/// The wording is composed on the server (holiday name, what the day stands
/// for, and the time tasks resume), so the app only renders it — the message a
/// member reads is the message the admin console previews.
class PlatformHoliday {
  const PlatformHoliday({
    required this.title,
    required this.name,
    required this.message,
    this.note,
    this.resumeDay,
    this.resumeTime,
  });

  /// The headline, e.g. "Public holiday" (from system settings).
  final String title;

  /// The day's name, e.g. "Independence Day".
  final String name;

  /// What the day stands for, when the admin wrote it.
  final String? note;

  /// The composed message: no tasks today, and when to come back.
  final String message;

  final String? resumeDay;
  final String? resumeTime;

  String get resumeLabel =>
      resumeDay == null || resumeTime == null ? '' : '$resumeDay at $resumeTime';

  /// Null unless the payload says the boards are closed today.
  static PlatformHoliday? fromPayload(Object? payload) {
    if (payload is! Map || payload['active'] != true) return null;

    final detail = payload['holiday'];
    final name = detail is Map ? detail['name']?.toString() : null;
    final message = payload['message']?.toString();

    if (name == null || name.trim().isEmpty || message == null) return null;

    final note = detail is Map ? detail['note']?.toString() : null;

    return PlatformHoliday(
      title: payload['title']?.toString() ?? 'Public holiday',
      name: name,
      note: note == null || note.trim().isEmpty ? null : note.trim(),
      message: message,
      resumeDay: payload['resume_day']?.toString(),
      resumeTime: payload['resume_time']?.toString(),
    );
  }
}

/// The dialog a member sees instead of a task on a public holiday.
///
/// Used by the listings screen when they tap Start, and anywhere else a task
/// can be opened from outside the daily board.
Future<void> showPlatformHolidayDialog(
  BuildContext context,
  PlatformHoliday holiday,
) => showDialog<void>(
  context: context,
  builder: (dialogContext) {
    final theme = Theme.of(dialogContext);
    final colors = theme.colorScheme;

    return AlertDialog(
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
      title: Row(
        children: [
          Container(
            width: 40,
            height: 40,
            decoration: BoxDecoration(
              color: colors.primaryContainer.withValues(alpha: 0.6),
              borderRadius: BorderRadius.circular(13),
            ),
            child: Icon(
              Icons.celebration_rounded,
              color: colors.primary,
              size: 21,
            ),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Text(
              holiday.title,
              style: theme.textTheme.titleMedium?.copyWith(
                fontWeight: FontWeight.w900,
              ),
            ),
          ),
        ],
      ),
      content: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              holiday.name,
              style: theme.textTheme.titleSmall?.copyWith(
                color: colors.primary,
                fontWeight: FontWeight.w800,
              ),
            ),
            if (holiday.note != null) ...[
              const SizedBox(height: 4),
              Text(
                holiday.note!,
                style: theme.textTheme.bodySmall?.copyWith(
                  color: colors.onSurfaceVariant,
                  height: 1.45,
                ),
              ),
            ],
            const SizedBox(height: 12),
            Container(
              width: double.infinity,
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: colors.surfaceContainerHighest.withValues(alpha: 0.5),
                borderRadius: BorderRadius.circular(14),
              ),
              child: Text(
                holiday.message,
                style: theme.textTheme.bodyMedium?.copyWith(height: 1.55),
              ),
            ),
            if (holiday.resumeLabel.isNotEmpty) ...[
              const SizedBox(height: 12),
              Row(
                children: [
                  Icon(
                    Icons.schedule_rounded,
                    size: 16,
                    color: colors.onSurfaceVariant,
                  ),
                  const SizedBox(width: 6),
                  Expanded(
                    child: Text(
                      'Tasks resume ${holiday.resumeLabel}.',
                      style: theme.textTheme.labelMedium?.copyWith(
                        color: colors.onSurfaceVariant,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                  ),
                ],
              ),
            ],
          ],
        ),
      ),
      actions: [
        FilledButton(
          onPressed: () => Navigator.pop(dialogContext),
          child: const Text('Got it'),
        ),
      ],
    );
  },
);
