@php
    $returnedSales = $sales->getCollection()->filter(fn ($sale): bool => $sale->status === 'returned');
@endphp

@if($returnedSales->isNotEmpty())
    <section class="mt-6 rounded border border-amber-300 bg-amber-50 p-5 text-slate-900">
        <h3 class="text-lg font-black">返品損益の確認</h3>
        <p class="mt-1 text-sm text-slate-700">費用・返還額・商品の状態が不明な返品は、0円とみなさず未確定で表示します。返品確定月に調整し、元の販売記録と関連付けます。</p>
        <div class="mt-4 space-y-4">
            @foreach($returnedSales as $sale)
                @php($adjustment = $sale->returnAdjustment)
                <article class="rounded border border-amber-200 bg-white p-4">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h4 class="font-bold">{{ $sale->product_name_snapshot }} <span class="text-sm font-normal text-slate-600">（取引 #{{ $sale->id }}）</span></h4>
                            <p class="text-sm text-slate-700">返品確定日: {{ $sale->returned_at?->format('Y/m/d') ?? '未記録' }} ／ 返金額: ¥{{ number_format($sale->refund_amount) }}</p>
                        </div>
                        @if($adjustment?->isConfirmed())
                            <p class="rounded bg-emerald-100 px-3 py-2 font-black text-emerald-900">返品損益確定: ¥{{ number_format($adjustment->profit_amount) }}</p>
                        @else
                            <p class="rounded bg-amber-100 px-3 py-2 font-black text-amber-900">返品損益未確定</p>
                        @endif
                    </div>

                    @if(! $adjustment?->isConfirmed())
                        <form method="POST" action="{{ route('furimadeck-sales.return-profit', $sale) }}" class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            @csrf
                            @method('PATCH')
                            <label class="text-sm font-bold text-slate-800">実負担の返品送料（不明なら空欄）
                                <input min="0" type="number" name="actual_return_shipping_fee" value="{{ old('actual_return_shipping_fee', $adjustment?->actual_return_shipping_fee) }}" class="mt-1 w-full rounded border-slate-300 text-slate-900">
                            </label>
                            <label class="text-sm font-bold text-slate-800">返還された販売手数料（不明なら空欄）
                                <input min="0" type="number" name="sales_fee_refund_amount" value="{{ old('sales_fee_refund_amount', $adjustment?->sales_fee_refund_amount) }}" class="mt-1 w-full rounded border-slate-300 text-slate-900">
                            </label>
                            <label class="text-sm font-bold text-slate-800">返還された発送送料（不明なら空欄）
                                <input min="0" type="number" name="shipping_fee_refund_amount" value="{{ old('shipping_fee_refund_amount', $adjustment?->shipping_fee_refund_amount) }}" class="mt-1 w-full rounded border-slate-300 text-slate-900">
                            </label>
                            <label class="text-sm font-bold text-slate-800">返還されたその他費用（不明なら空欄）
                                <input min="0" type="number" name="other_expense_refund_amount" value="{{ old('other_expense_refund_amount', $adjustment?->other_expense_refund_amount) }}" class="mt-1 w-full rounded border-slate-300 text-slate-900">
                            </label>
                            <label class="text-sm font-bold text-slate-800">返品商品の状態
                                <select required name="item_disposition" class="mt-1 w-full rounded border-slate-300 text-slate-900">
                                    @foreach([
                                        \App\Models\SaleReturnAdjustment::DISPOSITION_PENDING => '確認中・状態未確定',
                                        \App\Models\SaleReturnAdjustment::DISPOSITION_RESALEABLE => '返却済み・再販売可能',
                                        \App\Models\SaleReturnAdjustment::DISPOSITION_UNRECOVERABLE => '破損等・再販売不能',
                                        \App\Models\SaleReturnAdjustment::DISPOSITION_BUYER_KEPT => '商品返却なし・購入者が保有',
                                    ] as $value => $label)
                                        <option value="{{ $value }}" @selected(old('item_disposition', $adjustment?->item_disposition ?? \App\Models\SaleReturnAdjustment::DISPOSITION_PENDING) === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <div class="flex items-end">
                                <button class="rounded bg-amber-600 px-4 py-2 font-bold text-white">損益を確認・保存</button>
                            </div>
                        </form>
                        <p class="mt-2 text-xs text-slate-700">確定には、返品送料・手数料と送料の返還額・その他費用の返還額をそれぞれ確認して入力してください。費用が発生しなかった場合は0を入力します。</p>
                    @endif
                </article>
            @endforeach
        </div>
    </section>
@endif
