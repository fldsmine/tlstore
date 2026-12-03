{{--
    One row of the section editor. Also used as the add-row template, where
    $index is the literal placeholder "__INDEX__" that module-form.js replaces
    with the next free index.

    Included with:
        $name  — the module field name
        $index — row index (integer, or the "__INDEX__" placeholder)
        $row   — array<string, mixed>, the stored/old() section (may be empty)
--}}
@php
    $itemsText = is_array($row['items'] ?? null)
        ? implode("\n", array_filter(array_map(
            static fn ($item): string => is_scalar($item) ? trim((string) $item) : '',
            $row['items'],
        ), static fn (string $item): bool => $item !== ''))
        : (string) ($row['items'] ?? '');
    $extras = array_diff_key($row, array_flip(['heading', 'body', 'items']));
@endphp
<article class="section-row" data-section-row>
    <header class="section-row-head">
        <span class="section-row-title" data-section-title>Section</span>
        <span class="section-row-actions">
            <button type="button" class="button secondary small" data-section-move="up" aria-label="Move section up" title="Move up">↑</button>
            <button type="button" class="button secondary small" data-section-move="down" aria-label="Move section down" title="Move down">↓</button>
            <button type="button" class="button danger small" data-section-remove>Remove</button>
        </span>
    </header>
    <div class="section-row-grid">
        <label class="section-field">
            <span>Heading</span>
            <input class="input" type="text" maxlength="200" placeholder="Information you provide"
                   name="{{ $name }}[{{ $index }}][heading]" value="{{ $row['heading'] ?? '' }}" data-section-input="heading">
            @error($name.'.'.$index.'.heading')<small class="errors">{{ $message }}</small>@enderror
        </label>
        <label class="section-field">
            <span>Body</span>
            <textarea class="textarea" rows="4" placeholder="The paragraph that explains this section."
                      name="{{ $name }}[{{ $index }}][body]" data-section-input="body">{{ $row['body'] ?? '' }}</textarea>
            @error($name.'.'.$index.'.body')<small class="errors">{{ $message }}</small>@enderror
        </label>
        <label class="section-field">
            <span>Bullets <em class="section-optional">optional</em></span>
            <textarea class="textarea section-bullets" rows="3" placeholder="One bullet per line"
                      name="{{ $name }}[{{ $index }}][items]" data-section-input="items">{{ $itemsText }}</textarea>
            @error($name.'.'.$index.'.items')<small class="errors">{{ $message }}</small>@enderror
        </label>
    </div>
    @if ($extras !== [])
        <input type="hidden" name="{{ $name }}[{{ $index }}][extra]" data-section-input="extra"
               value="{{ json_encode($extras, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}">
    @endif
</article>
