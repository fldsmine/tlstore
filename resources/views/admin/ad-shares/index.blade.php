@extends('admin.layout', ['title' => 'Ad share moderation'])

@include('admin.partials.moderation-queue-styles')

@section('content')
    @include('admin.partials.moderation-queue-shell', ['queue' => $queue, 'heroLinks' => []])
@endsection

@push('scripts')
<script src="{{ versioned_asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script src="{{ versioned_asset('js/admin/moderation-queues.js') }}"></script>
@endpush
