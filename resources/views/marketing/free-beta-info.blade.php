@php
    $pages = [
        'pricing' => ['無料β版の利用案内', [
            ['料金', '無料β版の利用料はかかりません。'],
            ['登録の上限', '商品と画像には下記の上限があります。'],
        ]],
        'features' => ['無料β版でできること', [
            ['商品・仕入・出品を管理', '商品と画像を登録し、仕入先や出品先をまとめて確認できます。'],
            ['売上と利益の分析', '販売を記録し、売上と利益を見直せます。対応するCSVの入出力も利用できます。'],
        ]],
        'use-cases' => ['無料β版の活用例', [
            ['仕入れから販売まで', '仕入れた商品を登録し、出品先と販売結果をひとつの画面で確認します。'],
            ['在庫を振り返る', '販売履歴や長期在庫を見て、次の仕入れや出品先を決める参考にできます。'],
        ]],
        'faq' => ['無料β版のよくある質問', [
            ['料金はかかりますか？', '無料β版の利用料はかかりません。'],
            ['会計サービスへの連携はできますか？', '無料β版では提供していません。'],
            ['問い合わせ先は？', 'ご不明点は下の「お問い合わせ」からお送りください。'],
        ]],
    ];
    [$title, $cards] = $pages[$section];
@endphp
<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} | FurimaDeck</title>
    <meta name="description" content="{{ $title }}。FurimaDeckの無料β版についてご案内します。">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-slate-950 text-slate-100">
    <header class="border-b border-white/10">
        <nav class="mx-auto flex max-w-5xl flex-wrap items-center gap-5 px-5 py-4" aria-label="メインナビゲーション">
            <a class="font-black text-lime-300" href="{{ route('home') }}">FurimaDeck</a>
            <a href="{{ route('marketing.features') }}">できること</a>
            <a href="{{ route('home') }}#analysis">販売分析</a>
            <a href="{{ route('marketing.use-cases') }}">活用例</a>
            <a href="{{ route('marketing.pricing') }}">利用案内</a>
            <a href="{{ route('legal.faq') }}">FAQ</a>
        </nav>
    </header>
    <main class="mx-auto max-w-5xl px-5 py-12">
        <p class="font-bold text-lime-300">FurimaDeck 無料β版</p>
        <h1 class="mt-3 text-3xl font-black text-white sm:text-4xl">{{ $title }}</h1>
        <p class="mt-5 text-slate-200">商品は最大{{ number_format((int) config('furimadeck_beta.product_limit')) }}件、画像は商品ごとに最大{{ (int) config('furimadeck_beta.product_image_max_count') }}枚、1枚あたり最大{{ number_format(((int) config('furimadeck_beta.product_image_max_size_bytes')) / 1_000_000, 0) }}MBです。</p>
        <div class="mt-8 grid gap-4 sm:grid-cols-2">
            @foreach ($cards as [$heading, $description])
                <section class="rounded-xl border border-white/15 bg-slate-900 p-5">
                    <h2 class="font-black text-lime-300">{{ $heading }}</h2>
                    <p class="mt-2 text-slate-200">{{ $description }}</p>
                </section>
            @endforeach
        </div>
        <div class="mt-8 flex flex-wrap gap-4">
            <a href="{{ route('register') }}" class="rounded-lg bg-lime-300 px-5 py-3 font-black text-slate-950">無料で始める</a>
            <a href="{{ route('legal.contact') }}" class="rounded-lg border border-white/20 px-5 py-3">お問い合わせ</a>
        </div>
    </main>
</body>
</html>
