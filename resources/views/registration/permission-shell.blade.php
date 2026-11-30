<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') — Норхнейм</title>
    <link rel="stylesheet" href="{{ asset('css/registration-permission-shell.css') }}">
    @stack('styles')
</head>
<body class="access-page">
    <a class="access-skip" href="#access-content">Перейти к содержимому</a>
    <header class="access-topbar">
        <div class="access-width access-topbar-inner">
            <a class="access-brand" href="{{ route('main.index') }}">
                <img src="{{ asset('images/access-workspace-brand.png') }}" alt="" width="42" height="42">
                <span><strong>Норхнейм</strong><small>Клиническая система</small></span>
            </a>
            <a class="access-return" href="{{ route('registration.review.index') }}">
                <span aria-hidden="true">←</span> К заявкам на регистрацию
            </a>
        </div>
    </header>
    <main class="access-width access-main" id="access-content">
        <header class="access-hero access-hero--@yield('symbol', 'telemedicine')">
            <div class="access-heading">
                <p class="access-context">@yield('context')</p>
                <h1>@yield('title')</h1>
                <p class="access-intro">@yield('intro')</p>
            </div>
            <div class="access-illustration" aria-hidden="true">
                <span class="access-plate">
                    <i class="access-art-inner"></i>
                    <i class="access-art-lines"></i>
                    <i class="access-art-indicator"></i>
                </span>
            </div>
        </header>
        @if(session('success'))
            <div class="access-feedback access-ok" role="status">{{ session('success') }}</div>
        @endif
        @if($errors->any())
            <div class="access-feedback access-error" role="alert">
                <strong>Проверьте заполнение формы.</strong>
                @sectionMissing('generic-errors')
                    <ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                @endif
            </div>
        @endif
        @yield('content')
    </main>
</body>
</html>
