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

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>

    @vite(['resources/css/app.css', 'resources/js/app.js'])

    </head>
<body class="fd-app-body antialiased">
    <a class="fd-skip-link" href="#fd-main">本文へ移動</a>
    <div class="furimadeck-app-shell fd-app-frame">
        @include('layouts.navigation')

        <div class="fd-workspace">
        @isset($header)
            <header class="fd-page-heading">
                <div class="fd-page-heading-inner">
                    {{ $header }}
                </div>
            </header>
        @endisset

        <main id="fd-main" class="fd-main">
            {{ $slot }}
        </main>
        </div>
    </div>
</body>
</html>
