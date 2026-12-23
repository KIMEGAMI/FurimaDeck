<section class="mt-6 rounded-xl border border-red-300 bg-white p-6 shadow" aria-labelledby="delete-product-heading">
    <h3 id="delete-product-heading" class="text-lg font-black text-red-900">商品を完全削除</h3>
    <p class="mt-2 text-sm font-semibold leading-6 text-slate-800">商品、FurimaDeck内の出品情報、画像、在庫履歴、紐づく販売履歴を完全削除します。売上・利益集計からも消え、復元できません。外部フリマサイトの掲載は残るため、各サイトで取り下げてください。</p>
    @if ($deletionProtectionReason)
        <p class="mt-4 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm font-bold text-amber-950">{{ $deletionProtectionReason }}</p>
    @else
        <form method="POST" action="{{ route('products.destroy', $product) }}" class="mt-4 space-y-3 border-t border-red-200 pt-4">
            @csrf
            @method('DELETE')
            <label class="flex items-start gap-2 text-sm font-bold text-red-900"><input name="confirm_deletion" value="1" type="checkbox" required class="mt-1">商品・出品・画像・在庫履歴を復元できないことを確認しました。</label>
            @if ($hasSalesToDelete)
                <label class="flex items-start gap-2 text-sm font-bold text-red-900"><input name="confirm_sales_deletion" value="1" type="checkbox" required class="mt-1">販売履歴も削除され、売上・利益集計から消えることを確認しました。</label>
            @endif
            <button type="submit" class="rounded-lg bg-red-700 px-4 py-2.5 font-bold text-white hover:bg-red-800">商品を完全削除</button>
        </form>
    @endif
</section>
