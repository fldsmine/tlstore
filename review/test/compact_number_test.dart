import 'package:flutter_test/flutter_test.dart';
import 'package:review/core/utils/compact_number.dart';

void main() {
  group('compactCount', () {
    test('leaves counts below a thousand alone', () {
      expect(compactCount(0), '0');
      expect(compactCount(7), '7');
      expect(compactCount(999), '999');
    });

    test('truncates thousands to one decimal', () {
      expect(compactCount(1000), '1.0k');
      expect(compactCount(1049), '1.0k');
      expect(compactCount(10400), '10.4k');
      expect(compactCount(12345), '12.3k');
      expect(compactCount(999999), '999.9k');
    });

    test('truncates millions to two decimals', () {
      expect(compactCount(1000000), '1.00m');
      expect(compactCount(1090000), '1.09m');
      expect(compactCount(999999999), '999.99m');
    });

    test('treats odd input as zero instead of throwing', () {
      expect(compactCount(-50), '0');
      expect(compactCount(0.9), '0');
    });
  });

  group('compactCountValue', () {
    test('reads ints, numerics and numeric strings', () {
      expect(compactCountValue(42), 42);
      expect(compactCountValue(42.0), 42);
      expect(compactCountValue('10400'), 10400);
      expect(compactCountValue(' 380 '), 380);
    });

    test('returns null when the payload has no count', () {
      expect(compactCountValue(null), isNull);
      expect(compactCountValue(''), isNull);
      expect(compactCountValue('many'), isNull);
      expect(compactCountValue(<String, dynamic>{}), isNull);
    });
  });
}
