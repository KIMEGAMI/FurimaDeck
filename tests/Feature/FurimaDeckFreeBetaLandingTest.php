<?php

namespace Tests\Feature;

use Tests\TestCase;

class FurimaDeckFreeBetaLandingTest extends TestCase
{
    public function test_free_beta_landing_shows_development_design_and_current_limits(): void
    {
        config()->set('furimadeck_beta.free_beta_enabled', true);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('bg-slate-950', false)
            ->assertSee('text-lime-300', false)
            ->assertSee('できること')
            ->assertSee('販売分析')
            ->assertSee('商品は最大100件、画像は商品ごとに最大10枚、1枚あたり最大1MB')
            ->assertDontSee('商品登録50件')
            ->assertDontSee('月額980円')
            ->assertDontSee('Premium');
    }

    public function test_non_beta_preserves_public_pricing_information(): void
    {
        config()->set('furimadeck_beta.free_beta_enabled', false);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('FreeプランとPremiumプランがあります。')
            ->assertSee('商品登録50件')
            ->assertDontSee('無料β版を利用できます');
    }

    public function test_public_beta_information_pages_do_not_offer_paid_features(): void
    {
        config()->set('furimadeck_beta.free_beta_enabled', true);

        foreach (['marketing.pricing', 'marketing.features', 'marketing.use-cases', 'legal.faq'] as $routeName) {
            $this->get(route($routeName))
                ->assertOk()
                ->assertSee('無料β版')
                ->assertSee('商品は最大100件、画像は商品ごとに最大10枚、1枚あたり最大1MB')
                ->assertDontSee('商品登録50件')
                ->assertDontSee('月額980円')
                ->assertDontSee('Premium');
        }
    }
}
