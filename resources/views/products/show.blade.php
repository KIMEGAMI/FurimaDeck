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
        @if ($product->sales()->exists())
            <p class="rounded-lg bg-amber-50 p-4 text-amber-900">販売履歴があるため、在庫状態は販売取消または返品で調整してください。</p>
        @else
            <form method="POST" action="{{ route('products.inventory.adjust', $product) }}" class="space-y-3 rounded-xl bg-white p-6 text-slate-950">
                @csrf
                @method('PATCH')
                <h3 class="font-black">在庫状態の調整</h3>
                <p class="text-sm">調整理由は入出庫履歴に残ります。外部サイトの掲載状態は変更しません。</p>
                <input type="hidden" name="adjustment_token" value="{{ old('adjustment_token', (string) \Illuminate\Support\Str::uuid()) }}">
                <label class="block">調整後の在庫
                    <select name="target_quantity" required>
                        <option value="1" @selected((int) old('target_quantity', $product->quantity_available) === 1)>在庫あり</option>
                        <option value="0" @selected((int) old('target_quantity', $product->quantity_available) === 0)>在庫なし</option>
                    </select>
                </label>
                <label class="block">理由
                    <textarea name="reason" required minlength="3" maxlength="500" class="block w-full rounded border-slate-300">{{ old('reason') }}</textarea>
                </label>
                @foreach (['target_quantity', 'reason', 'adjustment_token'] as $field)
                    @error($field)<p class="text-sm text-red-700">{{ $message }}</p>@enderror
                @endforeach
                <button type="submit" class="rounded-lg bg-cyan-700 px-4 py-2 text-sm font-bold text-white">在庫状態を更新</button>
            </form>
        @endif
        <nav class="flex flex-wrap gap-3" aria-label="商品操作">
            <a href="{{ route('products.edit', $product) }}" class="rounded-lg bg-cyan-700 px-4 py-3 text-sm font-bold text-white">商品を編集</a>
            <a href="{{ route('products.index') }}" class="rounded-lg border px-4 py-3 text-sm font-bold">商品一覧に戻る</a>
        </nav>
        @include('products.partials.permanent-deletion')
    </div>
</x-app-layout>
