@php
    $user = auth()->user();
    $links = [];
    if ($user?->onboarded) {
        $links = ['keystone.admin.dashboard' => ['Dashboard', 'keystone.admin.dashboard']];
        if ($user->onboardingState()->contentUnlocked()) {
            $links['keystone.admin.content.index'] = ['Content Library', 'keystone.admin.content.index'];
            $links['keystone.admin.content.review'] = ['Review', 'keystone.admin.content.review'];
        }
        $links += [
            'keystone.admin.style-guide.edit' => ['Style Guide', 'keystone.admin.style-guide.*'],
            'keystone.admin.page-suggestions.index' => ['Page Suggestions', 'keystone.admin.page-suggestions.*'],
            'admin.templates.index' => ['Templates', 'admin.templates.*'],
            'keystone.admin.components.index' => ['Components', 'keystone.admin.components.*'],
            'keystone.admin.site-settings.show' => ['Site Settings', 'keystone.admin.site-settings.*'],
            'keystone.admin.site-structure.show' => ['Site Editor', 'keystone.admin.site-structure.*'],
            'admin.site-preview' => ['Preview', 'admin.site-preview'],
        ];
    }
@endphp
@foreach ($links as $route => [$label, $pattern])
    <a href="{{ route($route) }}" @class(['sidebar-navlink', 'is-active' => request()->routeIs($pattern)])
        title="{{ $label }}" @if(request()->routeIs($pattern)) aria-current="page" @endif>
        <span class="sidebar-navlink__icon" aria-hidden="true">{{ mb_substr($label, 0, 1) }}</span>
        <span class="admin-nav__label">{{ $label }}</span>
    </a>
@endforeach
