@extends('layouts.chatblast')

{{-- Spec 421: the list of pages (one small row per page); each page opens in its own editor (/chatbot/pages/{page}).
     The old wide grid is Tools → Table view (/chatbot/pages/table). --}}
@section('title', 'Chatbot · Page settings')
@section('bare', '1')
@section('no_problems_banner', '1')

@push('styles')
@include('chatbot.partials.pages-styles')
@endpush

@section('content')
{{-- Spec 421b: the list fills the window (no max width), toolbar too. --}}
<div class="w-full px-4 lg:px-6 pt-5 lg:pt-7 pb-28">
    @unless($repliesOn)
        @include('chatbot.partials.switch', ['repliesOn' => $repliesOn])
    @endunless
    @include('chatbot.partials.send-lag-alarm', ['sendLagAlarm' => $sendLagAlarm ?? null])
    <div id="cbp-list"
         data-api="{{ url('/chatbot/pages-api') }}" data-base="{{ url('/chatbot/pages') }}" data-table-url="{{ route('chatbot.pages.table') }}" data-generate="{{ config('services.chatbot.generate', true) ? '1' : '0' }}"
         data-team-scoped="{{ \App\Support\OrgChart\TeamScope::byChart() !== null ? '1' : '0' }}"
         @if($ceoTools) data-ai-keys-url="{{ route('chatbot.ai-keys') }}" data-promos="1" @endif
         @if($webhooksAllowed) data-webhooks-url="{{ route('chatbot.webhooks') }}" @endif
         @if($tableStepsAllowed) data-table-steps-url="{{ route('chatbot.table-steps') }}" @endif>
        <h1 class="text-[26px] font-semibold tracking-tight">Page settings</h1>
        <noscript><p class="mt-4 text-sm">This page needs JavaScript. <a class="underline" href="{{ route('chatbot.pages.table') }}">Open the table view</a>.</p></noscript>
    </div>
</div>
<script src="{{ asset('js/chatbot-paste.js') }}?v={{ substr(md5_file(public_path('js/chatbot-paste.js')), 0, 10) }}"></script>
<script src="{{ asset('js/chatbot-pages-ui.js') }}?v={{ substr(md5_file(public_path('js/chatbot-pages-ui.js')), 0, 10) }}"></script>
<script src="{{ asset('js/chatbot-page-generate.js') }}?v={{ substr(md5_file(public_path('js/chatbot-page-generate.js')), 0, 10) }}"></script>
<script src="{{ asset('js/chatbot-pages-list.js') }}?v={{ substr(md5_file(public_path('js/chatbot-pages-list.js')), 0, 10) }}"></script>
@endsection
