<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">

        <meta name="viewport" content="width=device-width, initial-scale=1">

        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', 'FurimaDeck') }}</title>

        <x-pwa-head />
        <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}?v=2">
        <link rel="shortcut icon" type="image/x-icon" href="{{ asset('favicon.ico') }}?v=2">

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>

    <body class="fd-guest-body antialiased">
        <div class="fd-guest-layout">
            <aside class="fd-guest-brand">
                <a href="/" class="fd-brand"><x-fd-brand-mark /> <span>FurimaDeck</span></a>
                <p>商品・出品・売上・利益を、ひとつの場所で管理。</p>
            </aside>
            <main class="fd-guest-panel">{{ $slot }}</main>
        </div>
    </body>
</html>
