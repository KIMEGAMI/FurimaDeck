<svg class="fd-nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    @switch($name)
        @case('overview')
            <rect x="3" y="3" width="8" height="8" rx="2"/><rect x="13" y="3" width="8" height="5" rx="2"/><rect x="3" y="13" width="8" height="8" rx="2"/><rect x="13" y="10" width="8" height="11" rx="2"/>
            @break
        @case('products')
            <path d="m12 3 9 5-9 5-9-5 9-5Zm-9 5v9l9 5 9-5V8M12 13v9"/>
            @break
        @case('add')
            <rect x="3" y="3" width="18" height="18" rx="4"/><path d="M12 8v8M8 12h8"/>
            @break
        @case('listings')
            <path d="M6 4h12a2 2 0 0 1 2 2v14H4V6a2 2 0 0 1 2-2ZM8 8h8M8 12h8M8 16h5"/>
            @break
        @case('suppliers')
            <circle cx="9" cy="8" r="3"/><path d="M3 20v-2a6 6 0 0 1 12 0v2M16 5a3 3 0 0 1 0 6M18 14a5 5 0 0 1 3 5v1"/>
            @break
        @case('sales')
            <path d="M3 7h12v11H3V7Zm12 4h4l3 4v3h-7M6 18a2 2 0 1 0 4 0M17 18a2 2 0 1 0 4 0"/>
            @break
        @case('analytics')
            <path d="M4 20V5M4 20h17M8 16v-4M13 16V8M18 16V4"/>
            @break
        @case('improvement')
            <path d="m3 17 6-6 4 4 8-9M15 6h6v6"/>
            @break
        @case('csv')
            <path d="M6 3h8l5 5v13H6V3Zm8 0v5h5M9 13h7M9 17h7"/>
            @break
        @case('accounting')
            <rect x="4" y="3" width="16" height="18" rx="3"/><path d="M8 8h8M8 12h2m4 0h2m-8 4h2m4 0h2"/>
            @break
        @case('settings')
            <circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/>
            @break
        @case('history')
            <path d="M3 12a9 9 0 1 0 3-6.7L3 8M3 3v5h5M12 7v5l3 2"/>
            @break
        @case('help')
            <circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.7 2.7 0 0 1 5.2 1c0 2-2.7 2.6-2.7 4M12 17h.01"/>
            @break
    @endswitch
</svg>
