
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />

<title>
    @yield('title', 'Admin') - {{ config('app.name', 'CineBook') }}
</title>
<link rel="icon" type="image/png" href="{{ asset('images/cinebook/logo.png') }}?v=4">
<link rel="shortcut icon" type="image/png" href="{{ asset('images/cinebook/logo.png') }}?v=4">
<link rel="apple-touch-icon" href="{{ asset('images/cinebook/logo.png') }}?v=4">

@fonts

@vite(['resources/css/app.css', 'resources/js/app.js'])
@fluxAppearance
