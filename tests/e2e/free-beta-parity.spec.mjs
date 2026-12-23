import { expect, test } from '@playwright/test';

test('free beta browser screen parity', async ({ page }) => {
  test.skip(process.env.FURIMADECK_FREE_BETA_ENABLED !== 'true', 'Runs only for the explicitly isolated beta CI step.');

  await page.goto('/');
  await expect(page.locator('body')).toHaveClass(/\bfd-public-shell\b.*\bfd-home\b/);
  await expect(page.getByRole('link', { name: 'できること', exact: true }).first()).toBeVisible();
  await expect(page.getByRole('link', { name: '販売分析', exact: true }).first()).toBeVisible();
  await expect(page.locator('body')).toHaveCSS('background-color', 'rgb(15, 23, 42)');
  await expect(page.locator('a.text-lime-300').first()).toHaveCSS('color', 'rgb(190, 242, 100)');
  await expect(page.getByText(/商品は最大100件、画像は商品ごとに最大10枚、1枚あたり最大1MB/).first()).toBeVisible();
  await expect(page.getByText(/商品登録50件|月額980円/)).toHaveCount(0);

  for (const path of ['/pricing', '/features', '/use-cases', '/faq']) {
    await page.goto(path);
    await expect(page.locator('body')).toHaveClass(/\bbg-slate-950\b/);
    await expect(page.getByText(/商品は最大100件、画像は商品ごとに最大10枚、1枚あたり最大1MB/).first()).toBeVisible();
    await expect(page.getByText(/商品登録50件|月額980円/)).toHaveCount(0);
  }

  await page.goto('/login');
  await page.getByRole('button', { name: 'デモを見る' }).click();
  await page.goto('/furimadeck-dashboard');
  await expect(page.locator('#furimadeck-dashboard')).toBeVisible();
  await expect(page.getByRole('heading', { name: '今日の確認' })).toBeVisible();
  await expect(page.getByText('商品管理', { exact: true }).first()).toBeVisible();
  await expect(page.getByRole('link', { name: '仕入先', exact: true }).first()).toBeVisible();
  await expect(page.getByRole('link', { name: '出品一覧', exact: true }).first()).toBeVisible();
  await expect(page.getByRole('link', { name: '確定申告・会計', exact: true })).toHaveCount(0);
});
