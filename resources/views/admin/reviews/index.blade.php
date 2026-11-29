@extends('admin.layout', ['title' => 'App review moderation'])

@include('admin.partials.moderation-queue-styles')

@section('content')
    @include('admin.partials.moderation-queue-shell', ['queue' => $queue, 'heroLinks' => []])
@endsection

@push('scripts')
<script src="{{ asset('vendor/jquery/jquery-3.7.1.min.js') }}"></script>
<script src="{{ asset('js/admin/moderation-queues.js') }}"></script>
@endpush
