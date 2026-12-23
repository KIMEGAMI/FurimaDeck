<x-app-layout>
    <x-slot name="header"><h2 class="text-2xl font-black text-cyan-200">CSV管理</h2></x-slot>
    <div class="furimadeck-management-background furimadeck-light-panels min-h-screen bg-slate-950/70 text-white py-8"><div class="mx-auto max-w-5xl space-y-6 px-4 sm:px-6 lg:px-8">
        <section class="rounded bg-white p-6 shadow">
            <h3 class="text-lg font-black text-slate-900">完全バックアップCSVを復元</h3>
            <p class="mt-2 text-sm text-slate-600">sellingは出品中、soldは売却済みとして復元します。既存の管理IDは上書きせずスキップします。</p>
            <form method="POST" action="{{ route('products.imports.restore-preview') }}" enctype="multipart/form-data" class="mt-5 space-y-5">
                @csrf
                <label class="block text-sm font-bold text-slate-800">復元CSV
                    <input required type="file" name="csv_file" accept=".csv,text/csv" class="mt-2 block w-full rounded border-slate-300 text-slate-900">
                </label>
                <button class="rounded bg-amber-400 px-4 py-2 text-sm font-black text-slate-950 hover:bg-amber-300">復元内容を検証</button>
            </form>
        </section>
        @include('product_imports.partials.form-csv')


        <section class="rounded bg-white p-6 shadow">
            <h3 class="text-lg font-black text-slate-900">FurimaDeck CSV出力</h3>
            <p class="mt-2 text-sm text-slate-600">会計用CSVとは別の、商品・販売管理用バックアップです。出力はUTF-8 BOM付きです。</p>
            <div class="mt-4 flex flex-wrap gap-3">
                <a href="{{ route('furimadeck-export.sales-spec') }}" class="rounded border border-slate-300 bg-white px-4 py-2 text-sm font-bold text-slate-800 hover:bg-slate-50">販売CSV</a>
                <a href="{{ route('furimadeck-export.backup-spec') }}" class="rounded border border-slate-300 bg-white px-4 py-2 text-sm font-bold text-slate-800 hover:bg-slate-50">完全バックアップCSV</a>
                <a href="{{ route('furimadeck-export.restore-spec') }}" class="rounded border border-slate-300 bg-white px-4 py-2 text-sm font-bold text-slate-800 hover:bg-slate-50">復元用CSV</a>
                <a href="{{ route('furimadeck-export.active-listings') }}" class="rounded border border-slate-300 bg-white px-4 py-2 text-sm font-bold text-slate-800 hover:bg-slate-50">出品中のみCSV</a>
            </div>
        </section>


        <section class="rounded bg-white p-6 shadow">
            <h3 class="text-lg font-black text-slate-900">外部サービス売上CSV取込</h3>
            <p class="mt-2 text-sm text-slate-600">ヤフオクとメルカリShopsの売上CSVを取り込みます。取込前に元ファイルを保存してください。</p>
            <div class="mt-5 grid gap-6 md:grid-cols-2">
                <form method="POST" action="{{ route('furimadeck-sales.import.yahoo-auctions-preview') }}" enctype="multipart/form-data" class="space-y-3 rounded border border-slate-200 p-4">
                    @csrf
                    <h4 class="font-black text-slate-900">ヤフオク売上CSV</h4>
                    <input required type="file" name="yahoo_csv_file" accept=".csv,text/csv" class="block w-full text-sm text-slate-900">
                    <button class="rounded bg-slate-900 px-4 py-2 text-sm font-bold text-white hover:bg-slate-700">ヤフオクCSVを取込</button>
                </form>
                <form method="POST" action="{{ route('furimadeck-sales.import.mercari-shops-preview') }}" enctype="multipart/form-data" class="space-y-3 rounded border border-slate-200 p-4">
                    @csrf
                    <h4 class="font-black text-slate-900">メルカリShops売上CSV</h4>
                    <input required type="file" name="mercari_shops_csv_file" accept=".csv,text/csv" class="block w-full text-sm text-slate-900">
                    <button class="rounded bg-slate-900 px-4 py-2 text-sm font-bold text-white hover:bg-slate-700">メルカリShops CSVを取込</button>
                </form>
            </div>
        </section>


    </div></div>
</x-app-layout>
