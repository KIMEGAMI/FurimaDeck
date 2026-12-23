<x-app-layout>
    <x-slot name="header">
        <h2 class="text-2xl font-black">商品詳細</h2>
    </x-slot>
    <div class="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6">
        <article class="rounded-xl bg-white p-6 text-slate-900 shadow">
            <h3 class="break-words text-xl font-black">{{ $product->product_name }}</h3>
            <dl class="mt-5 grid gap-4 sm:grid-cols-2">
                <div><dt class="text-sm font-bold text-slate-600">商品ID</dt><dd>{{ $product->internal_sku }}</dd></div>
                <div><dt class="text-sm font-bold text-slate-600">カテゴリ</dt><dd>{{ $product->category?->name ?? '未設定' }}</dd></div>
                <div><dt class="text-sm font-bold text-slate-600">仕入先</dt><dd>{{ $product->supplier?->name ?? '未設定' }}</dd></div>
                <div><dt class="text-sm font-bold text-slate-600">仕入日</dt><dd>{{ $product->purchase_date?->format('Y/m/d') ?? '未設定' }}</dd></div>
                <div><dt class="text-sm font-bold text-slate-600">仕入原価</dt><dd>{{ number_format((int) $product->purchase_unit_cost) }}円</dd></div>
                <div><dt class="text-sm font-bold text-slate-600">現在庫</dt><dd>{{ (int) $product->quantity_available }}点</dd></div>
            </dl>
        </article>
        <nav class="flex flex-wrap gap-3" aria-label="商品操作">
            <a href="{{ route('products.edit', $product) }}" class="rounded-lg bg-cyan-700 px-4 py-3 text-sm font-bold text-white">商品を編集</a>
            <a href="{{ route('products.index') }}" class="rounded-lg border px-4 py-3 text-sm font-bold">商品一覧に戻る</a>
        </nav>
    </div>
</x-app-layout>
