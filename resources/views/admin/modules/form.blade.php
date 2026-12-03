@extends('admin.layout')
@push('head')
<style>
    .sections-editor{display:grid;gap:12px}
    .sections-list{display:grid;gap:12px}
    .section-row{border:1px solid var(--line);border-radius:14px;background:#fbfdfb;padding:14px}
    .section-row-head{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:11px}
    .section-row-title{font-size:10.5px;font-weight:800;letter-spacing:.09em;text-transform:uppercase;color:var(--green)}
    .section-row-actions{display:flex;align-items:center;gap:6px}
    .section-row-actions .button[disabled]{opacity:.38;cursor:not-allowed}
    .section-row-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;align-items:start}
    .section-field{display:grid;gap:5px;font-size:12px;font-weight:800}
    .section-row-grid .section-field:nth-child(1){grid-column:1/-1}
    .section-field .input,.section-field .textarea{background:#fff;font-weight:400}
    .section-field .textarea{min-height:112px}
    .section-optional{font-size:10px;font-style:normal;font-weight:700;letter-spacing:0;text-transform:none;color:var(--muted)}
    .sections-empty{margin:0;padding:16px;border:1px dashed #cfe0d6;border-radius:13px;background:var(--wash);color:var(--muted);font-size:12.5px}
    .sections-toolbar{display:flex;align-items:center;gap:11px;flex-wrap:wrap}
    .sections-hint{font-size:11px;font-weight:700;color:var(--muted)}
    @media(max-width:760px){
        .section-row-grid{grid-template-columns:1fr}
        .section-row-grid .section-field{grid-column:auto}
        .section-row{padding:12px}
    }
</style>
@endpush
@section('content')
<div class="eyebrow">{{ $record ? 'Edit record' : 'New record' }}</div><h2 class="page-title">{{ $title }}</h2><p class="page-subtitle">Values are validated before saving. Sections are edited as cards and saved in the order shown.</p>
@if($module === 'legal-documents')
<section class="card" style="margin-bottom:16px">
    <div class="section-head">
        <div>
            <h2>What this document publishes</h2>
            <p class="muted" style="margin:4px 0 0">Sections are saved in the order below and appear numbered, with a table of contents, on the public page and in the mobile app's legal endpoint. A section with no heading, no body and no bullets is dropped on save.</p>
        </div>
        @if($record && in_array($record->slug, ['privacy', 'terms'], true))
            <a class="button secondary" target="_blank" rel="noopener" href="{{ $record->slug === 'privacy' ? route('legal.privacy') : route('legal.terms') }}">View published page</a>
        @endif
    </div>
</section>
@endif
@if($module === 'system-settings')
<section class="card" style="margin-bottom:16px">
    <div class="section-head"><div><h2>Editing raw JSON</h2><p class="muted" style="margin:4px 0 0">A system setting is stored as JSON. The settings console edits the same value with a typed control and keeps the format the app expects.</p></div><a class="button" href="{{ route('admin.settings.index') }}">Open settings console</a></div>
</section>
@endif
<form class="card" method="POST" enctype="multipart/form-data" action="{{ $record ? route('admin.modules.update',[$module,$record->getKey()]) : route('admin.modules.store',$module) }}">@csrf @if($record)@method('PATCH')@endif
<div class="form-grid">@foreach($definition['fields'] as $field)@php($name=$field['name'])@php($value=old($name,data_get($record,$name)))@php($value=$value instanceof \BackedEnum?$value->value:$value)@php($value=$value instanceof \Carbon\CarbonInterface?($field['type']==='datetime'?$value->format('Y-m-d\\TH:i'):($field['type']==='date'?$value->format('Y-m-d'):$value->toDateTimeString())):$value)@php($value=is_array($value)||is_object($value)?json_encode($value,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES):$value)
@php($sectionRows=$field['type']==='sections'?collect(old($name,data_get($record,$name)??[]))->filter(fn($row)=>is_array($row))->values()->all():[])
<div class="field {{ in_array($field['type'],['textarea','json','images','sections'],true)?'full':'' }}">@if($field['type']==='boolean')<label class="checkline"><input type="checkbox" name="{{ $name }}" value="1" @checked((bool)$value)> {{ $field['label'] }}</label>
@elseif($field['type']==='select')<label for="field-{{ $name }}">{{ $field['label'] }} @if($field['required'])<span>*</span>@endif</label><select class="select" id="field-{{ $name }}" name="{{ $name }}" @required($field['required'])><option value="">Choose…</option>@foreach($field['options'] as $key=>$label)<option value="{{ $key }}" @selected((string)$value===(string)$key)>{{ $label }}</option>@endforeach</select>
@elseif($field['type']==='textarea'||$field['type']==='json')<label for="field-{{ $name }}">{{ $field['label'] }} @if($field['required'])<span>*</span>@endif</label><textarea class="textarea {{ $field['type']==='json'?'mono':'' }}" id="field-{{ $name }}" name="{{ $name }}" @required($field['required'])>{{ $value }}</textarea>@if($field['type']==='json')<small class="field-help">Enter valid JSON, for example: ["one", "two"] or {"key":"value"}</small>@endif
@elseif($field['type']==='sections')<label>{{ $field['label'] }} @if($field['required'])<span>*</span>@endif</label>@include('admin.modules.partials.sections',['name'=>$name,'rows'=>$sectionRows])<small class="field-help">Rendered in this order on the published page. Bullets are one per line; a completely empty row is not saved.</small>
@elseif($field['type']==='file'||$field['type']==='images')<label for="field-{{ $name }}">{{ $field['label'] }}</label><input class="input" id="field-{{ $name }}" type="file" name="{{ $name }}{{ $field['type']==='images'?'[]':'' }}" @if($field['type']==='images')multiple accept="image/*"@else accept="image/*"@endif>@if($field['type']==='images'&&$record?->screenshots)<small class="field-help">Existing screenshots are retained. New images are appended.</small>@endif
@else<label for="field-{{ $name }}">{{ $field['label'] }} @if($field['required']||($field['type']==='password'&&!$record))<span>*</span>@endif</label><input class="input" id="field-{{ $name }}" name="{{ $name }}" type="{{ in_array($field['type'],['email','url','date','datetime','integer','decimal','password'],true)?match($field['type']){'integer','decimal'=>'number','datetime'=>'datetime-local',default=>$field['type']}:'text' }}" @if(in_array($field['type'],['integer','decimal'],true))step="{{ $field['type']==='integer'?'1':'any' }}"@endif value="{{ $field['type']==='password'?'':$value }}" @if($field['readonly']??false) @disabled($record) @endif @required($field['required']||($field['type']==='password'&&!$record))>@endif
@error($name)<small class="errors">{{ $message }}</small>@enderror</div>@endforeach</div>
<div class="row-actions" style="margin-top:22px"><button class="button">{{ $record?'Save changes':'Create record' }}</button><a class="button secondary" href="{{ route('admin.modules.index',$module) }}">Cancel</a></div></form>
@if($module==='apps'&&$record)<section class="card" style="margin-top:18px"><h3 style="margin-top:0">Current store screenshots</h3><div class="grid quick-grid">@foreach($record->screenshots as $image)<img src="{{ $image->image_url }}" alt="App screenshot" style="width:100%;height:190px;object-fit:cover;border-radius:12px;border:1px solid var(--line)">@endforeach</div></section>@endif
@endsection
@push('scripts')
<script src="{{ versioned_asset('js/admin/module-form.js') }}"></script>
@endpush
