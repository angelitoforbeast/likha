@extends('layouts.chatblast')

@section('title', 'Pages without a page ID')
@section('heading', 'Pages without a page ID')

@section('actions')
    <a href="{{ route('page-settings.index') }}" class="text-sm text-blue-700 hover:underline">Page Settings</a>
@endsection

@section('content')
<div class="max-w-6xl space-y-4">

    @if (session('status'))
        <p class="text-sm text-green-700">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <p class="text-sm text-red-600">{{ $errors->first() }}</p>
    @endif

    <p class="text-sm text-gray-600">
        Page names used in your orders or ad rows of the last {{ $days }} days that have no active Facebook page ID
        (Botcake page ID in Page Settings). Add the page ID in Page Settings, or mark the name as an order channel if it is
        not a Facebook page. Orders and ad rows are kept either way.
    </p>

    <div class="bg-white rounded shadow overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="text-left text-gray-500">
                <tr>
                    <th class="px-4 py-2">Name</th>
                    <th class="px-2 py-2">Status</th>
                    <th class="px-2 py-2 text-right">Orders</th>
                    <th class="px-2 py-2">Last order</th>
                    <th class="px-2 py-2 text-right">Ad rows</th>
                    <th class="px-2 py-2">Last ad day</th>
                    <th class="px-2 py-2"></th>
                </tr>
            </thead>
            <tbody>
            @forelse ($rows as $row)
                <tr class="border-t align-top">
                    <td class="px-4 py-1">
                        <a class="text-blue-700 hover:underline" href="{{ route('page-settings.index', ['q' => $row['name']]) }}">{{ $row['name'] }}</a>
                        @if ($row['page_id'])<div class="text-xs text-gray-500 font-mono">page id {{ $row['page_id'] }}</div>@endif
                    </td>
                    <td class="px-2 py-1">{{ $row['status'] }}</td>
                    <td class="px-2 py-1 text-right">{{ number_format($row['orders']) }}</td>
                    <td class="px-2 py-1">{{ $row['last_order'] ? substr($row['last_order'], 0, 10) : '' }}</td>
                    <td class="px-2 py-1 text-right">{{ number_format($row['ad_rows']) }}</td>
                    <td class="px-2 py-1">{{ $row['last_ad_day'] ?? '' }}</td>
                    <td class="px-2 py-1">
                        @if ($row['orders'] > 0)
                            <form method="POST" action="{{ route('page-settings.without-page-id.channel') }}" class="flex items-center gap-1">
                                @csrf
                                <input type="hidden" name="name" value="{{ $row['name'] }}">
                                <input name="prefix" value="{{ \Illuminate\Support\Str::before(mb_strtolower(trim($row['name'])), ' ') }}" class="border rounded px-1 py-0.5 w-28" title="The first word, or the whole name">
                                <button class="bg-gray-200 hover:bg-gray-300 px-2 py-0.5 rounded">Mark as order channel (not a Facebook page)</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="px-4 py-3 text-gray-500">None. Every page name of the last {{ $days }} days has an active page ID.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <form method="POST" action="{{ route('page-settings.without-page-id.channels') }}" class="bg-white rounded shadow p-4 text-sm space-y-2">
        @csrf
        <label class="block font-semibold" for="channels">{{ $label }}</label>
        <p class="text-xs text-gray-500">Comma-separated. An order page name that is one of these, or starts with one followed by a space, is an order channel and is not listed here. The same list is on the order import settings.</p>
        <input id="channels" name="channels" value="{{ $channels }}" placeholder="4ro,tele,tcp,rid" class="border rounded px-2 py-1 w-full">
        <button class="bg-gray-200 hover:bg-gray-300 px-3 py-1 rounded">Save</button>
    </form>
</div>
@endsection
