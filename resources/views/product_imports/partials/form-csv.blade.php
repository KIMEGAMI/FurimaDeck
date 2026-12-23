<section class="rounded bg-white p-6 shadow">
    <h3 class="text-lg font-black text-slate-900">FurimaDeck商品CSV取込</h3>
    <p class="mt-2 text-sm text-slate-600">現行の商品・出品・販売画面に合わせた形式です。UTF-8、CP932等に対応しています。復元用・全商品バックアップ・外部売上CSVはそれぞれ専用の形式です。</p>
    <div class="mt-4 rounded border border-cyan-200 bg-cyan-50 p-4 text-sm text-slate-800">
        <p class="font-black">最小構成</p>
        <code class="mt-2 block overflow-x-auto whitespace-nowrap rounded bg-white px-3 py-2 text-xs">internal_sku,product_name</code>
        <code class="mt-2 block overflow-x-auto whitespace-nowrap rounded bg-white px-3 py-2 text-xs">FD-001,黒いジャケット</code>
        <p class="mt-2">商品IDは現物1点を表します。仕入数量と初期在庫は1点で登録し、在庫状態は自動計算します。仕入単価の空欄は未確認です。</p>
    </div>
    <details class="mt-4 rounded border border-slate-200 bg-slate-50 p-4 text-sm text-slate-800">
        <summary class="cursor-pointer font-black">CSVヘッダの説明を開く</summary>
        <code class="mt-3 block overflow-x-auto whitespace-nowrap rounded bg-white p-3 text-xs">{{ implode(',', \App\Services\ProductCsvSchema::FORM_HEADERS) }}</code>
        <div class="mt-4 overflow-x-auto">
            <table class="min-w-full border-collapse text-left">
                <thead class="bg-slate-200"><tr><th class="p-2">列</th><th class="p-2">画面上の項目・入力方法</th></tr></thead>
                <tbody>
                    @foreach ([
                        'internal_sku' => '商品ID（必須。ユーザー内で重複不可）',
                        'product_name' => '商品名（必須）',
                        'condition' => '商品の状態。new / unused / like_new / used_good / used / damaged / junk。省略時 used。',
                        'category_path' => 'カテゴリの階層。例「衣類 > メンズ > ジャケット」。同名で特定できない場合はエラー。',
                        'description_base' => '商品説明',
                        'purchase_date' => '仕入日。YYYY-MM-DD',
                        'purchase_unit_cost' => '仕入単価（円）。売却済みは必須。空欄は未確認。',
                        'purchase_shipping_cost' => '仕入送料（円）',
                        'supplier_id' => '自分の仕入先ID',
                        'marketplace_code' => '販売先コード。mercari / yahoo_flea_market / yahoo_auctions / rakuma / other など有効な販売先。売却済みは必須。',
                        'listed_at' => '出品日（任意）。YYYY-MM-DD。指定時は販売先と出品価格も必要。',
                        'listing_price' => '出品価格（円）。在庫商品で販売先を指定する場合は必須。',
                        'sale_state' => 'stock（在庫、既定）または sold（売却済み）',
                        'sold_price' => '売却価格（円）。sold時必須。',
                        'sold_at' => '販売日。YYYY-MM-DD。sold時必須。',
                        'shipping_fee' => '販売時の送料（円）。sold時のみ。',
                    ] as $header => $description)
                        <tr><td class="border border-slate-300 p-2 font-mono">{{ $header }}</td><td class="border border-slate-300 p-2">{{ $description }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="mt-3">出品価格を指定すると出品中として登録します。販売手数料は販売先の現在の設定から計算します。売却済みの販売数量は1点、在庫は0点になります。</p>
        <p class="mt-3 font-bold">売却済み商品の例</p>
        <pre class="mt-2 overflow-x-auto rounded bg-slate-900 p-3 text-xs text-white">internal_sku,product_name,purchase_unit_cost,marketplace_code,sale_state,sold_price,sold_at,shipping_fee
FD-SOLD-001,黒いジャケット,1200,mercari,sold,3500,2026-09-20,210</pre>
    </details>
    <form method="POST" action="{{ route('products.imports.preview') }}" enctype="multipart/form-data" class="mt-5 space-y-5">
        @csrf
        <input type="hidden" name="csv_format" value="form">
        <label class="block text-sm font-bold text-slate-800">商品CSV
            <input required type="file" name="csv_file" accept=".csv,text/csv" class="mt-2 block w-full rounded border-slate-300 text-slate-900">
        </label>
        @error('csv_file')<p class="text-sm font-bold text-red-700">{{ $message }}</p>@enderror
        <button class="rounded bg-cyan-500 px-4 py-2 text-sm font-black text-slate-950 hover:bg-cyan-400">CSVを検証して登録確認へ</button>
    </form>
</section>
