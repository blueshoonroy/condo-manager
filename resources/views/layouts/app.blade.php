<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex,nofollow">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <title>@yield('title', 'Welcome') · 1262 Bryn Mawr</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
<a class="skip" href="#main">Skip to content</a>
@auth
<aside class="sidebar">
    <a class="brand" href="{{ route('dashboard') }}"><span class="brand-mark">1262</span><span>Bryn Mawr<small>ASSOCIATION</small></span></a>
    <div class="nav-label">YOUR COMMUNITY</div>
    <nav aria-label="Main navigation">
        @foreach(['dashboard' => ['◫', 'Overview'], 'invoices' => ['▤', 'Invoices'], 'reimbursements' => ['↩', 'Reimbursements'], 'finances' => ['↗', 'Association finances'], 'budget' => ['▦', 'Budget'], 'directory' => ['◎', 'Resident directory'], 'services' => ['⚒', 'Building services'], 'documents' => ['▱', 'Documents']] as $route => [$icon, $label])
        <a href="{{ route($route) }}" class="{{ request()->routeIs($route, $route === 'invoices' ? 'invoice' : ($route === 'budget' ? 'budget.*' : $route)) ? 'selected' : '' }}"><span aria-hidden="true">{{ $icon }}</span>{{ $label }}</a>
        @endforeach
        @if(auth()->user()->is_admin)<div class="nav-label">MANAGEMENT</div><a class="{{ request()->routeIs('admin*') ? 'selected' : '' }}" href="{{ route('admin') }}"><span aria-hidden="true">⚙</span>Administration</a>@endif
    </nav>
    <div class="sidebar-bottom"><span class="eyebrow">THE BUILDING WE SHARE</span><p>1262 W. Bryn Mawr Ave<br>Chicago, IL 60660</p><span class="small">Five units. Several opinions.</span></div>
</aside>
<div class="shell">
    <header class="topbar"><span class="small">1262 Bryn Mawr Association <span class="muted">/ Resident portal</span></span><div class="account"><span class="avatar">{{ mb_substr(auth()->user()->name, 0, 1) }}</span><span>{{ auth()->user()->name }}<small>Unit {{ auth()->user()->household?->unit_id }}{{ auth()->user()->is_admin ? ' · Administrator' : '' }}</small></span>@if(!session('impersonated_user_id') && config('services.google.client_id') && !auth()->user()->google_id)<a class="small" href="{{ route('google.link') }}">Link Google</a>@endif<form method="post" action="{{ route('logout') }}">@csrf<button class="text-button">Sign out</button></form></div></header>
@else
<div class="guest-shell">
@endauth
<main id="main">
    @if(session('impersonated_user_id'))
    <div class="notice impersonation-banner" role="status"><div><strong>Viewing as {{ auth()->user()->name }} &middot; Unit {{ auth()->user()->household?->unit_id }}</strong><br><span class="small">Read-only resident preview. Your administrator account is still signed in.</span></div><form method="post" action="{{ route('impersonation.stop') }}">@csrf<button class="button secondary">Return to my account</button></form></div>
    @endif
    @if(session('status'))<div class="notice" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="notice error" role="alert"><strong>Please check the following:</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @yield('content')
</main>
@auth<footer>1262 Bryn Mawr Association <span>Chicago, Illinois</span></footer>@endauth
</div>
@auth
@if(!session('impersonated_user_id'))
<section class="assistant no-print" id="assistant" data-url="{{ route('assistant') }}">
    <button type="button" class="assistant-toggle" aria-expanded="false" aria-controls="assistant-panel"><span aria-hidden="true">✦</span>Ask about the building</button>
    <div class="assistant-panel" id="assistant-panel" role="dialog" aria-label="Building assistant" hidden>
        <header><div><strong>Building assistant</strong><small>Answers from the portal's records. It can't make changes.</small></div><button type="button" class="text-button" data-assistant-reset>New chat</button><button type="button" class="assistant-close" aria-label="Close assistant">×</button></header>
        <div class="assistant-log" aria-live="polite"><p class="assistant-hint">Try “Who owes money right now?”, “What did we spend on ComEd this year?” or “Is unit 3 paid up?”</p></div>
        <form class="assistant-form"><label class="sr-only" for="assistant-question">Your question</label><textarea id="assistant-question" rows="2" maxlength="2000" placeholder="Ask a question…" required></textarea><button class="button">Ask</button></form>
    </div>
</section>
@endif
@endauth
</body>
</html>
