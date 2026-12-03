@extends('admin.layout')
@section('content')
@include('admin.users.partials.styles')

<div id="uwHeader">@include('admin.users._header', ['tab' => $tab])</div>

<div id="uwPanel" class="uw-panel" data-tab="{{ $tab }}" aria-live="polite">{!! $panelHtml !!}</div>

<div class="uw-toast" id="uwToast" role="status" aria-live="polite" hidden></div>

@push('scripts')
<script src="{{ versioned_asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script>
    window.TL_USER = @json($workspace);
</script>
<script src="{{ versioned_asset('js/admin/user-workspace.js') }}"></script>
@endpush
@endsection
