@props(['title' => null, 'admin' => false])

<?php
if (!isset($page)) {
    $page = page() ?? [];
}
?>

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $title ?? config('app.name', 'Client Site') }}</title>

    <meta name="env" content="{{ env('APP_ENV') }}">
    <meta name="storage-bucket" content="{{ env('AWS_PUBLIC_STORAGE_BUCKET') }}">
    <meta name="recapcha-key" content="{{ env('RECAPTCHA_SITE_KEY') }}">
    @if (Auth::user() !== null)
        <meta name="auth-user" content="{{ Auth::user()->id }}">
    @endif

    <!-- Site Favicons -->
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="manifest" href="/site.webmanifest">
    <meta name="msapplication-TileColor" content="#ffc40d">
    <meta name="theme-color" content="#ffffff">
    <!-- END Site Favicons -->

    @if (env('GOOGLE_SITE_VERIFICATION', false))
        <meta name="google-site-verification" content="{{ env('GOOGLE_SITE_VERIFICATION') }}" />
    @endif

    <meta name="viewport"
        content="width=device-width, initial-scale=1.0, minimum-scale=1.0, maximum-scale=1.0, user-scalable=no" />

    <meta name="env" content="{{ env('APP_ENV') }}" />
    <meta name="csrf" content="{{ csrf_token() }}" />

    <script>
        const app = {
            data: {!! page()->dataJson() !!}
        };
        window.app = app;
    </script>

    <!-- Global JS/CSS -->
    @vite([$admin ? 'vendor/keystone/admin/resources/css/system/style-guide-variables.css' : 'resources/css/system/style-guide-variables.css', 'resources/css/system/auto.compiled.css', 'vendor/keystone/admin/resources/scss/site/base.scss', 'resources/js/app.js'])
    @if ($admin)
        @vite('vendor/keystone/admin/resources/scss/admin/keystone.scss')
    @endif

    <?php
    // Render page-specific JS/CSS
    echo page()->render('css');
    echo page()->render('js');
    ?>

    <!-- Fonts -->
    @vite('vendor/keystone/admin/resources/fonts/proxima-nova/fonts.css')

    <!-- Extra slot for per-page head Additions -->
    {{ $slot }}
    @if ($admin)
        @php($adminStyles = app(\Keystone\Admin\Services\SiteStyleGuide::class))
        @if ($fontUrl = $adminStyles->googleFontsStylesheetUrl($adminStyles->defaults()))
            <link rel="stylesheet" href="{{ $fontUrl }}">
        @endif
    @else
        @include('keystone::admin.partials.style-guide-head')
    @endif
</head>

@vite("resources/css/elements.compiled.css")
