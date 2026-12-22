<?php

namespace App\Http\Controllers;

use App\Models\Listing;
use App\Models\Marketplace;
use App\Models\Product;
use App\Services\AuditLogger;
use App\Services\ListingLifecycleService;
use App\Services\ListingProfitEstimator;
use App\Services\MarketplaceFeeService;
use App\Services\MarketplaceListingReadinessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ListingController extends Controller
{
    private const JAPANESE_PREFECTURES = [
        '北海道', '青森県', '岩手県', '宮城県', '秋田県', '山形県', '福島県',
        '茨城県', '栃木県', '群馬県', '埼玉県', '千葉県', '東京都', '神奈川県',
        '新潟県', '富山県', '石川県', '福井県', '山梨県', '長野県', '岐阜県',
        '静岡県', '愛知県', '三重県', '滋賀県', '京都府', '大阪府', '兵庫県',
        '奈良県', '和歌山県', '鳥取県', '島根県', '岡山県', '広島県', '山口県',
        '徳島県', '香川県', '愛媛県', '高知県', '福岡県', '佐賀県', '長崎県',
        '熊本県', '大分県', '宮崎県', '鹿児島県', '沖縄県',
    ];

    public function index(Request $request): View
    {
        return view('listings.index', [
            'listings' => $request->user()->listings()->with(['product', 'marketplace'])->latest()->paginate(50),
        ]);
    }

    public function create(Request $request): View
    {
        return view('listings.create', $this->formData($request) + ['selectedProductId' => $request->integer('product_id') ?: null]);
    }

    public function store(Request $request, ListingLifecycleService $lifecycle, ListingProfitEstimator $profitEstimator, AuditLogger $auditLogger): RedirectResponse
    {
        try {
            $listing = $lifecycle->create($request->user(), (config('furimadeck_beta.free_beta_enabled', false) ? $this->freeBetaListingValuesWithEstimate($request, $profitEstimator, app(MarketplaceFeeService::class)) : $this->listingValuesWithEstimate($request, $profitEstimator)));
        } catch (\RuntimeException $exception) {
            return back()->withInput()->withErrors(['status' => $exception->getMessage()]);
        }
        $auditLogger->log($request->user(), Listing::class, $listing->id, 'listing.created', null, $listing->getAttributes(), $request->ip());

        return redirect()->route('listings.edit', $listing)->with('success', '出品情報を登録しました。');
    }

    public function edit(Request $request, Listing $listing): View
    {
        $this->ensureOwner($request, $listing);

        return view('listings.edit', $this->formData($request, $listing) + ['listing' => $listing]);
    }

    public function update(Request $request, Listing $listing, ListingLifecycleService $lifecycle, ListingProfitEstimator $profitEstimator, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureOwner($request, $listing);
        $before = $listing->getAttributes();
        try {
            $listing = $lifecycle->update($request->user(), $listing, (config('furimadeck_beta.free_beta_enabled', false) ? $this->freeBetaListingValuesWithEstimate($request, $profitEstimator, app(MarketplaceFeeService::class)) : $this->listingValuesWithEstimate($request, $profitEstimator)));
        } catch (\RuntimeException $exception) {
            return back()->withInput()->withErrors(['status' => $exception->getMessage()]);
        }
        $auditLogger->log($request->user(), Listing::class, $listing->id, 'listing.updated', $before, $listing->fresh()->getAttributes(), $request->ip());

        return back()->with('success', '出品情報を更新しました。');
    }

    public function destroy(Request $request, Listing $listing, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureOwner($request, $listing);
        $request->validate(['confirm_deletion' => ['accepted']]);
        if ($listing->status !== 'draft' || $listing->sales()->exists()) {
            return back()->with('error', '下書き以外、または販売履歴のある出品は削除できません。');
        }

        $before = $listing->getAttributes();
        $listing->delete();
        $auditLogger->log($request->user(), Listing::class, $listing->id, 'listing.deleted', $before, null, $request->ip());

        return redirect()->route('listings.index')->with('success', '出品下書きを削除しました。');
    }

    /** @return array<string, mixed> */
    private function formData(Request $request, ?Listing $listing = null): array
    {
        if (config('furimadeck_beta.free_beta_enabled', false)) {
            return $this->freeBetaFormData($request, $listing);
        }
        $marketplaces = Marketplace::query()->where('is_active', true)->orderBy('name')->get();

        return [
            'products' => $request->user()->products()->with('images')->orderBy('product_name')->get(),
            'marketplaces' => $marketplaces,
            'marketplaceFeeRates' => app(MarketplaceFeeService::class)->rates($marketplaces),
            'marketplaceRequirements' => app(MarketplaceListingReadinessService::class)->requirementsForMarketplaces($marketplaces),
            'statuses' => Listing::USER_SETTABLE_STATUSES,
        ];
    }

    /** @return array<string, mixed> */
    private function validatedListing(Request $request): array
    {
        return $request->validate([
            'product_id' => ['required', Rule::exists('products', 'id')->where('user_id', $request->user()->id)],
            'marketplace_id' => ['required', Rule::exists('marketplaces', 'id')->where('is_active', true)],
            'marketplace_other_name' => [
                'nullable',
                'string',
                'max:255',
            ],
            'listing_title' => ['required', 'string', 'max:255'],
            'listing_description' => ['nullable', 'string', 'max:10000'],
            'listing_price' => ['nullable', 'integer', 'min:0'],
            'expected_fee_rate' => ['required', 'decimal:0,2', 'min:0', 'max:100'],
            'marketplace_category' => ['nullable', 'string', 'max:255'],
            'marketplace_condition' => ['nullable', 'string', 'max:255'],
            'shipping_method' => ['nullable', 'string', 'max:255'],
            'shipping_payer' => ['nullable', Rule::in(Listing::SHIPPING_PAYERS)],
            'sender_region' => ['nullable', 'string', 'max:255'],
            'dispatch_days' => ['nullable', 'integer', 'min:0', 'max:30'],
            'shipping_size' => ['nullable', 'string', 'max:255'],
            'shipping_weight_grams' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'sale_format' => ['nullable', Rule::in(Listing::SALE_FORMATS)],
            'listing_period_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'return_policy' => ['nullable', 'string', 'max:1000'],
            'purchase_application' => ['nullable', Rule::in(Listing::PURCHASE_APPLICATIONS)],
            'shipping_fee' => ['nullable', 'integer', 'min:0'],
            'external_listing_url' => ['nullable', 'url:https', 'max:2048'],
            'external_listing_id' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::in(Listing::USER_SETTABLE_STATUSES)],
        ]);
    }

    /** @return array<string, mixed> */
    private function listingValuesWithEstimate(Request $request, ListingProfitEstimator $profitEstimator): array
    {
        $values = $this->validatedListing($request);
        $values['listing_quantity'] = 1;
        $marketplaceCode = Marketplace::query()->whereKey($values['marketplace_id'])->value('code');
        if ($marketplaceCode === 'other' && blank($values['marketplace_other_name'] ?? null)) {
            throw ValidationException::withMessages([
                'marketplace_other_name' => 'その他の販売先名を入力してください。',
            ]);
        }

        if (($values['listing_price'] ?? null) === null) {
            $values['expected_profit'] = null;
            $values['expected_margin'] = null;

            return $values;
        }

        $product = $request->user()->products()->findOrFail($values['product_id']);
        $estimate = $profitEstimator->estimate(
            $product,
            1,
            $values['listing_price'],
            (string) $values['expected_fee_rate'],
            $values['shipping_fee'] ?? 0,
        );

        return [...$values, ...$estimate];
    }

    private function ensureOwner(Request $request, Listing $listing): void
    {
        abort_unless($listing->user_id === $request->user()->id, 404);
    }

    private function freeBetaFormData(Request $request, ?Listing $listing = null): array
    {
        $marketplaces = Marketplace::query()->where('is_active', true)->orderBy('name')->get();

        $listingChoicesByMarketplace = [];
        foreach ($marketplaces as $marketplace) {
            $legacyListing = $listing !== null
                && $listing->user_id === $request->user()->id
                && (int) $listing->marketplace_id === (int) $marketplace->id
                    ? $listing
                    : null;
            $listingChoicesByMarketplace[(string) $marketplace->id] = $this->freeBetaListingChoicesForMarketplace((string) $marketplace->code, $legacyListing);
        }

        return [
            'products' => $request->user()->products()->with(['images', 'category'])->whereNotNull('category_id')->orderBy('product_name')->get(),
            'marketplaces' => $marketplaces,
            'marketplaceFeeRates' => app(MarketplaceFeeService::class)->rates($marketplaces),
            'marketplaceRequirements' => app(MarketplaceListingReadinessService::class)->requirementsForMarketplaces($marketplaces),
            'listingChoicesByMarketplace' => $listingChoicesByMarketplace,
            'legacySenderRegion' => $listing !== null
                && is_string($listing->sender_region)
                && ! in_array($listing->sender_region, self::JAPANESE_PREFECTURES, true)
                    ? $listing->sender_region
                    : null,
            'legacySenderMarketplaceId' => $listing?->marketplace_id,
            'statuses' => Listing::USER_SETTABLE_STATUSES,
        ];
    }

    /** @return array<string, mixed> */
    private function validatedFreeBetaListing(Request $request, ?Listing $listing = null): array
    {
        $marketplace = Marketplace::query()
            ->whereKey($request->input('marketplace_id'))
            ->where('is_active', true)
            ->first();
        $legacyListing = $listing !== null
            && $listing->user_id === $request->user()->id
            && (int) $listing->marketplace_id === (int) $marketplace?->id
                ? $listing
                : null;
        $choices = $marketplace === null ? [] : $this->freeBetaListingChoicesForMarketplace((string) $marketplace->code, $legacyListing);
        $senderRegions = self::JAPANESE_PREFECTURES;
        if ($listing !== null
            && $listing->user_id === $request->user()->id
            && (int) $listing->marketplace_id === (int) $request->input('marketplace_id')
            && is_string($listing->sender_region)
            && ! in_array($listing->sender_region, self::JAPANESE_PREFECTURES, true)) {
            $senderRegions[] = $listing->sender_region;
        }
        [$minimumListingPrice, $maximumListingPrice] = Listing::listingPriceBoundsForMarketplace($marketplace?->code);
        $priceRules = ['required', 'integer', 'min:'.$minimumListingPrice, 'max:'.$maximumListingPrice];

        return $request->validate([
            'product_id' => ['required', Rule::exists('products', 'id')->where('user_id', $request->user()->id)],
            'marketplace_id' => ['required', Rule::exists('marketplaces', 'id')->where('is_active', true)],
            'marketplace_other_name' => [
                'nullable',
                'string',
                'max:255',
            ],
            'listing_price' => $priceRules,
            'shipping_method' => ['required', 'string', 'max:255', Rule::in(array_keys($choices['shipping_methods'] ?? []))],
            'sender_region' => ['required', 'string', 'max:255', Rule::in($senderRegions)],
            'dispatch_days' => ['required', 'integer', 'min:0', 'max:'.Listing::MAX_DATABASE_UNSIGNED_INTEGER, Rule::in(array_keys($choices['dispatch_days'] ?? []))],
            'status' => ['required', Rule::in(Listing::USER_SETTABLE_STATUSES)],
        ]);
    }

    /** @return array<string, mixed> */
    private function freeBetaListingValuesWithEstimate(Request $request, ListingProfitEstimator $profitEstimator, MarketplaceFeeService $feeService, ?Listing $listing = null): array
    {
        $values = $this->validatedFreeBetaListing($request, $listing);
        $marketplace = Marketplace::query()->whereKey($values['marketplace_id'])->where('is_active', true)->firstOrFail();
        $product = $request->user()->products()->with('category')->findOrFail($values['product_id']);
        if ($product->category === null || ! $product->category->is_active) {
            throw ValidationException::withMessages([
                'product_id' => '既存の有効カテゴリが設定された商品を選択してください。',
            ]);
        }

        if ($marketplace->code === 'other' && blank($values['marketplace_other_name'] ?? null)) {
            throw ValidationException::withMessages([
                'marketplace_other_name' => 'その他の販売先名を入力してください。',
            ]);
        }

        $feeRate = $feeService->rate($marketplace);
        $values['listing_title'] = $product->product_name;
        $values['listing_description'] = $product->description_base;
        $values['marketplace_category'] = $product->category->name;
        $values['marketplace_condition'] = $product->condition;
        $values['listing_quantity'] = Product::UNITS_PER_PRODUCT_ID;
        $values['expected_fee_rate'] = number_format($feeRate, 2, '.', '');

        return [...$values, ...$profitEstimator->estimateForFreeBeta((int) $values['listing_price'], $values['expected_fee_rate'])];
    }

    /** @return array{shipping_methods: array<string, string>, sender_regions: array<int, string>, dispatch_days: array<int, string>} */
    private function freeBetaListingChoicesForMarketplace(string $marketplaceCode, ?Listing $legacyListing = null): array
    {
        $shippingMethods = [];
        $configuredShippingMethods = config('furimadeck.listing_choices.shipping_methods.'.$marketplaceCode, []);
        if (! is_array($configuredShippingMethods)) {
            $configuredShippingMethods = [];
        }
        foreach ($configuredShippingMethods as $method) {
            if (is_string($method) && trim($method) !== '') {
                $shippingMethods[$method] = $method;
            }
        }

        $dispatchDays = config('furimadeck.listing_choices.dispatch_days', []);
        if (! is_array($dispatchDays)) {
            $dispatchDays = [];
        }

        if ($legacyListing !== null) {
            if (is_string($legacyListing->shipping_method)
                && trim($legacyListing->shipping_method) !== ''
                && ! array_key_exists($legacyListing->shipping_method, $shippingMethods)) {
                $shippingMethods[$legacyListing->shipping_method] = $legacyListing->shipping_method.'（保存済み）';
            }

            if ($legacyListing->dispatch_days !== null) {
                $legacyDispatchDays = (string) $legacyListing->dispatch_days;
                if (! array_key_exists($legacyDispatchDays, $dispatchDays)) {
                    $dispatchDays[$legacyDispatchDays] = $legacyDispatchDays.'日（保存済み）';
                }
            }
        }

        return [
            'shipping_methods' => $shippingMethods,
            'sender_regions' => self::JAPANESE_PREFECTURES,
            'dispatch_days' => $dispatchDays,
        ];
    }
}
