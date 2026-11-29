<?php

namespace App\Features\Admin\Support;

use App\Models\ReviewAnswer;
use App\Models\ReviewQuestion;
use Illuminate\Support\Str;

/**
 * Turns one stored answer into what the console shows: the display string, the
 * flagged-option marker and the attention-check verdict. Shared by the review
 * campaign report and the review moderation queue so both agree with the
 * auto-approval command.
 */
final class ReviewAnswerPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function payload(ReviewQuestion $question, ?ReviewAnswer $answer): array
    {
        $raw = $answer?->answer_value;
        $value = is_array($raw) && array_key_exists('value', $raw) ? $raw['value'] : $raw;

        $options = array_values(array_map(
            static fn ($option): string => is_array($option) ? (string) ($option['label'] ?? $option['value'] ?? '') : (string) $option,
            (array) ($question->options ?? []),
        ));

        $display = self::display($question, $value, $options);

        $risk = false;
        $riskIndexes = array_map('intval', (array) data_get($question->settings, 'risk_option_indexes', []));
        if ($riskIndexes !== []) {
            $chosen = self::chosenIndexes($value, $options);
            $risk = array_intersect($chosen, $riskIndexes) !== [];
        }

        $attention = null;
        if ((bool) $question->is_attention_check) {
            $expected = $question->attention_check_answer;
            $expectedArray = is_array($expected) ? $expected : json_decode((string) $expected, true);
            $attention = [
                'passed' => self::attentionPassed($value, $expectedArray),
                'expected' => is_array($expectedArray)
                    ? (string) ($expectedArray['phrase'] ?? json_encode($expectedArray, JSON_UNESCAPED_UNICODE))
                    : (string) ($expected ?? ''),
            ];
        }

        return [
            'prompt' => (string) $question->prompt,
            'hint' => (string) ($question->hint ?? ''),
            'type' => (string) ($question->type?->value ?? $question->type ?? ''),
            'type_label' => Str::headline((string) ($question->type?->value ?? $question->type ?? 'question')),
            'key' => (string) $question->question_key,
            'display' => $display,
            'empty' => $answer === null,
            'risk' => $risk,
            'attention' => $attention,
        ];
    }

    /**
     * @param  array<int, string>  $options
     */
    public static function display(ReviewQuestion $question, mixed $value, array $options): string
    {
        if ($value === null) {
            return 'No answer recorded';
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if (is_array($value)) {
            if ($value === []) {
                return 'No answer recorded';
            }
            $parts = [];
            foreach ($value as $item) {
                $parts[] = is_scalar($item) ? (string) $item : json_encode($item, JSON_UNESCAPED_UNICODE);
            }

            return implode(', ', $parts);
        }

        if (is_numeric($value) && $options !== []) {
            // Some questionnaires store the option index instead of its label.
            $index = (int) $value;
            if ((string) $index === (string) $value && $index >= 0 && $index < count($options) && ! in_array((string) $value, $options, true)) {
                return $options[$index].' (option '.$index.')';
            }
        }

        $type = $question->type?->value ?? '';
        if ($type === 'rating') {
            $scale = (int) data_get($question->settings, 'scale', 5);

            return $value.' / '.$scale;
        }

        return trim((string) $value) !== '' ? (string) $value : 'No answer recorded';
    }

    /**
     * @param  array<int, string>  $options
     * @return array<int, int>
     */
    public static function chosenIndexes(mixed $value, array $options): array
    {
        $values = is_array($value) ? $value : [$value];
        $indexes = [];

        foreach ($values as $item) {
            if (is_numeric($item)) {
                $indexes[] = (int) $item;
                continue;
            }
            $position = array_search((string) $item, $options, true);
            if ($position !== false) {
                $indexes[] = (int) $position;
            }
        }

        return $indexes;
    }

    public static function attentionPassed(mixed $value, mixed $expected): bool
    {
        if (is_array($expected) && ($expected['mode'] ?? null) === 'contains') {
            $phrase = (string) ($expected['phrase'] ?? '');
            $haystack = is_array($value) ? implode(' ', array_map('strval', $value)) : (string) $value;

            return $phrase !== '' && (($expected['case_sensitive'] ?? false) === true
                ? str_contains($haystack, $phrase)
                : str_contains(Str::lower($haystack), Str::lower($phrase)));
        }

        $normalise = static fn (mixed $input): string => Str::lower(trim(is_bool($input) ? ($input ? 'yes' : 'no') : (string) (is_array($input) ? json_encode($input) : $input)));

        return $normalise($value) === $normalise($expected);
    }
}
