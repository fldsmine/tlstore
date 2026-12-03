/// Short, store-style rendering for large counts (review totals, shares, …).
///
/// Values are truncated rather than rounded, so a card never claims more
/// activity than the account really has:
///
/// ```dart
/// compactCount(999);      // '999'
/// compactCount(1000);     // '1.0k'
/// compactCount(10400);    // '10.4k'
/// compactCount(1090000);  // '1.09m'
/// ```
String compactCount(num value) {
  final number = value.isFinite && value > 0 ? value.floor() : 0;

  if (number < 1000) {
    return '$number';
  }

  if (number < 1000000) {
    final tenths = number ~/ 100; // 10 400 → 104
    return '${tenths ~/ 10}.${tenths % 10}k';
  }

  final hundredths = number ~/ 10000; // 1 090 000 → 109
  final fraction = (hundredths % 100).toString().padLeft(2, '0');

  return '${hundredths ~/ 100}.${fraction}m';
}

/// Reads a count that may arrive as an int, a numeric string or not at all.
int? compactCountValue(dynamic raw) {
  if (raw is int) {
    return raw;
  }
  if (raw is num) {
    return raw.toInt();
  }
  final text = raw?.toString().trim() ?? '';

  return text.isEmpty ? null : int.tryParse(text);
}
