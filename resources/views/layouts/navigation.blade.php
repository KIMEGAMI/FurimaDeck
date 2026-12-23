@php
    $user = Auth::user();
    $isAdmin = $user?->isAdmin() ?? false;
    $isFurimaDeckCutover = (bool) config('furimadeck.cutover_enabled');
    $freeBetaEnabled = (bool) config('furimadeck_beta.free_beta_enabled', false);
    $hasPremiumPlan = $user?->hasActiveSubscription() ?? false;
    $brandHref = $isFurimaDeckCutover ? route('furimadeck-dashboard') : ($isAdmin ? route('profile.edit') : route('dashboard'));

    $navigationGroups = [];
    if ($isFurimaDeckCutover) {
        $navigationGroups[] = ['label' => '概要', 'items' => [
            ['label' => 'ダッシュボード', 'route' => 'furimadeck-dashboard', 'match' => ['furimadeck-dashboard'], 'icon' => 'overview'],
        ]];
        $navigationGroups[] = ['label' => '商品管理', 'items' => [
            ['label' => '商品一覧', 'route' => 'products.index', 'match' => ['products.index', 'products.show', 'products.edit'], 'icon' => 'products'],
            ['label' => '商品を登録', 'route' => 'products.create', 'match' => ['products.create'], 'icon' => 'add'],
            ['label' => '出品一覧', 'route' => 'listings.index', 'match' => ['listings.*'], 'icon' => 'listings'],
            ['label' => '仕入先', 'route' => 'suppliers.index', 'match' => ['suppliers.*'], 'icon' => 'suppliers'],
        ]];
            $navigationGroups[] = ['label' => 'データ', 'items' => [
                ['label' => 'CSV管理', 'route' => 'products.imports.create', 'match' => ['products.imports.*'], 'icon' => 'csv'],
            ]];
            $navigationGroups[] = ['label' => '販売・分析', 'items' => [
                ['label' => '発送・取引履歴', 'route' => 'furimadeck-sales.index', 'match' => ['furimadeck-sales.*'], 'icon' => 'sales'],
                ['label' => '売上分析', 'route' => 'furimadeck-analytics.index', 'match' => ['furimadeck-analytics.index'], 'icon' => 'analytics'],
                ['label' => '高度分析', 'route' => 'furimadeck-analytics.advanced', 'match' => ['furimadeck-analytics.advanced'], 'icon' => 'analytics'],
                ['label' => '出品先適性', 'route' => 'furimadeck-analytics.suitability', 'match' => ['furimadeck-analytics.suitability'], 'icon' => 'analytics'],
                ['label' => '販売改善', 'route' => 'furimadeck-improvement.index', 'match' => ['furimadeck-improvement.*'], 'icon' => 'improvement'],
                ['label' => 'ジャンル別分析', 'route' => 'furimadeck-analytics.categories', 'match' => ['furimadeck-analytics.categories'], 'icon' => 'analytics'],
                ['label' => 'クロス分析', 'route' => 'furimadeck-analytics.cross', 'match' => ['furimadeck-analytics.cross'], 'icon' => 'analytics'],
            ]];
        $accountItems = [
            ['label' => 'アカウント設定', 'route' => 'furimadeck-account.edit', 'match' => ['furimadeck-account.*'], 'icon' => 'settings'],
            ['label' => '操作履歴', 'route' => 'furimadeck-activity.index', 'match' => ['furimadeck-activity.*'], 'icon' => 'history'],
        ];
        if (! $freeBetaEnabled || $hasPremiumPlan) {
            array_unshift($accountItems, ['label' => '契約・解約', 'route' => 'furimadeck-billing.index', 'match' => ['furimadeck-billing.*'], 'icon' => 'settings']);
        }
        if (! $freeBetaEnabled) {
            $accountItems[] = ['label' => '確定申告・会計', 'route' => 'furimadeck-accounting.index', 'match' => ['furimadeck-accounting.*'], 'icon' => 'csv'];
        }
        $navigationGroups[] = ['label' => '設定・サポート', 'items' => $accountItems];
        if ($isAdmin) {
            $navigationGroups[] = ['label' => '管理者', 'items' => [
                ['label' => '管理者画面', 'route' => 'admin.maintenance.index', 'match' => ['admin.maintenance.*'], 'icon' => 'settings'],
                ['label' => 'ユーザー一覧', 'route' => 'admin.users.index', 'match' => ['admin.users.*'], 'icon' => 'suppliers'],
                ['label' => '一斉メール送信', 'route' => 'admin.bulk-mail.index', 'match' => ['admin.bulk-mail.*'], 'icon' => 'listings'],
                ['label' => '成長管理', 'route' => 'admin.growth.index', 'match' => ['admin.growth.*'], 'icon' => 'analytics'],
                ['label' => 'お知らせ一覧', 'route' => 'notices.index', 'match' => ['notices.*'], 'icon' => 'history'],
            ]];
        }
    } elseif ($isAdmin) {
        $navigationGroups[] = ['label' => '管理', 'items' => [
            ['label' => 'プロフィール', 'route' => 'profile.edit', 'match' => ['profile.edit'], 'icon' => 'settings'],
            ['label' => '管理者画面', 'route' => 'admin.maintenance.index', 'match' => ['admin.maintenance.*'], 'icon' => 'settings'],
            ['label' => 'ユーザー一覧', 'route' => 'admin.users.index', 'match' => ['admin.users.*'], 'icon' => 'suppliers'],
            ['label' => '一斉メール送信', 'route' => 'admin.bulk-mail.index', 'match' => ['admin.bulk-mail.*'], 'icon' => 'listings'],
            ['label' => '成長管理', 'route' => 'admin.growth.index', 'match' => ['admin.growth.*'], 'icon' => 'analytics'],
            ['label' => 'お知らせ一覧', 'route' => 'notices.index', 'match' => ['notices.*'], 'icon' => 'history'],
            ['label' => '契約・解約', 'route' => 'subscriptions.index', 'match' => ['subscriptions.*'], 'icon' => 'settings'],
        ]];
    } else {
        $navigationGroups[] = ['label' => 'メニュー', 'items' => [
            ['label' => 'HOME', 'route' => 'dashboard', 'match' => ['dashboard'], 'icon' => 'overview'],
            ['label' => '商品一覧', 'route' => 'auction-items.index', 'match' => ['auction-items.index', 'auction-items.show', 'auction-items.edit', 'auction-items.duplicates'], 'icon' => 'products'],
            ['label' => '商品登録', 'route' => 'auction-items.create', 'match' => ['auction-items.create'], 'icon' => 'add'],
            ['label' => 'CSV管理', 'route' => 'auction-items.csv-import', 'match' => ['auction-items.csv-import'], 'icon' => 'csv'],
            ['label' => '売上管理', 'route' => 'sales.index', 'match' => ['sales.*'], 'icon' => 'sales'],
            ['label' => 'ジャンル別売上', 'route' => 'category-sales.index', 'match' => ['category-sales.*'], 'icon' => 'analytics'],
            ['label' => 'プロフィール', 'route' => 'profile.edit', 'match' => ['profile.edit'], 'icon' => 'settings'],
            ['label' => '契約・解約', 'route' => 'subscriptions.index', 'match' => ['subscriptions.*'], 'icon' => 'settings'],
        ]];
    }
@endphp
<nav class="furimadeck-app-navigation fd-navigation" x-data="{ open: false }" @keydown.escape="open = false" :class="{ 'fd-nav-open': open }" aria-label="メインナビゲーション">
    <div class="fd-nav-brand-row">
        <a class="fd-brand" href="{{ $brandHref }}">
            <x-fd-brand-mark />
            <span>FurimaDeck</span>
        </a>
        <button type="button" class="fd-menu-toggle" @click="open = ! open" aria-expanded="false" :aria-expanded="open.toString()" aria-controls="fd-nav-content">
            <span x-text="open ? '閉じる' : 'メニュー'">メニュー</span>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16" stroke-linecap="round"/></svg>
        </button>
    </div>
    <div id="fd-nav-content" class="fd-nav-content">
        <div class="fd-nav-groups">
            @foreach ($navigationGroups as $group)
                <section class="fd-nav-group" aria-label="{{ $group['label'] }}">
                    <p class="fd-nav-group-label">{{ $group['label'] }}</p>
                    @foreach ($group['items'] as $item)
                        @php
                            $active = request()->routeIs(...$item['match']);
                            $destination = route($item['route']);
                        @endphp
                        <a href="{{ $destination }}" class="fd-nav-link {{ $active ? 'is-active' : '' }}" @if ($active) aria-current="page" @endif>
                            @include('components.fd-nav-icon', ['name' => $item['icon']])
                            <span>{{ $item['label'] }}</span>
                        </a>
                    @endforeach
                </section>
            @endforeach
        </div>
        <div class="fd-nav-bottom">
            <div class="fd-nav-pwa"><x-pwa-install-options /></div>
            <div class="fd-nav-user">
                <span class="fd-user-indicator" aria-hidden="true"></span>
                <span class="fd-user-name">{{ $user?->name }}</span>
            </div>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="fd-logout">ログアウト</button>
            </form>
        </div>
    </div>
</nav>
