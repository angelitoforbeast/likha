@extends('layouts.chatblast')

{{-- Spec 421: one page's editor. It shows this page only (note 421-1); the switcher in the breadcrumb opens another. --}}
@section('title', 'Chatbot · ' . $page)
@section('bare', '1')
@section('no_problems_banner', '1')

@push('styles')
@include('chatbot.partials.pages-styles')
@endpush

@section('content')
@if($sendLagAlarm ?? null)<div class="max-w-[1200px] mx-auto px-4 lg:px-8 pt-4">@include('chatbot.partials.send-lag-alarm', ['sendLagAlarm' => $sendLagAlarm])</div>@endif
<div id="cbp-editor" data-page="{{ $pageRef }}" data-page-name="{{ $page }}"
     data-api="{{ url('/chatbot/pages-api') }}" data-base="{{ url('/chatbot/pages') }}" data-list-url="{{ route('chatbot.pages.index') }}"
     data-table-url="{{ route('chatbot.pages.table') }}" data-generate="{{ $generate ?? '0' }}">
    <div class="max-w-[1200px] mx-auto px-4 lg:px-8 py-8"><h1 class="text-[22px] font-semibold tracking-tight">{{ $page }}</h1>
        <p class="mt-2 text-sm text-gray-500">Loading…</p></div>
</div>
<script src="{{ asset('js/chatbot-paste.js') }}?v={{ substr(md5_file(public_path('js/chatbot-paste.js')), 0, 10) }}"></script>
<script src="{{ asset('js/chatbot-pages-ui.js') }}?v={{ substr(md5_file(public_path('js/chatbot-pages-ui.js')), 0, 10) }}"></script>
<script src="{{ asset('js/chatbot-page-generate.js') }}?v={{ substr(md5_file(public_path('js/chatbot-page-generate.js')), 0, 10) }}"></script>
<script src="{{ asset('js/chatbot-page-editor.js') }}?v={{ substr(md5_file(public_path('js/chatbot-page-editor.js')), 0, 10) }}"></script>
@endsection
