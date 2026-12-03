{{--
    Repeatable section editor for a `sections` module field.

    The JSON column used to be a raw textarea. Each section is now a row of
    heading + body + optional bullets, with add / remove / move controls wired
    up by public/js/admin/module-form.js. Without JavaScript the rows (and their
    current contents) are still editable and saveable — only adding, removing
    and reordering need the script — because every row is plain form markup
    named sections[i][heading|body|items].

    Included with:
        $name  — the module field name, e.g. "sections"
        $rows  — the stored (or old()) list; non-arrays are ignored
--}}
@php
    $sectionRows = [];
    foreach (is_array($rows ?? null) ? $rows : [] as $row) {
        if (is_array($row)) {
            $sectionRows[] = $row;
        }
    }
@endphp
<div class="sections-editor" data-sections-editor data-field-name="{{ $name }}">
    <div class="sections-list" data-sections-list>
        @foreach ($sectionRows as $sectionIndex => $sectionRow)
            @include('admin.modules.partials.sections-row', [
                'name' => $name,
                'index' => $sectionIndex,
                'row' => $sectionRow,
            ])
        @endforeach
    </div>
    <p class="sections-empty" data-sections-empty @if ($sectionRows !== []) hidden @endif>
        No sections yet. Add the first one — the page renders them in this order.
    </p>
    <div class="sections-toolbar">
        <button type="button" class="button secondary small" data-sections-add>+ Add section</button>
        <span class="sections-hint" data-sections-count>
            {{ count($sectionRows) }} {{ count($sectionRows) === 1 ? 'section' : 'sections' }}
        </span>
    </div>
    <template data-sections-template>
        @include('admin.modules.partials.sections-row', [
            'name' => $name,
            'index' => '__INDEX__',
            'row' => [],
        ])
    </template>
</div>
