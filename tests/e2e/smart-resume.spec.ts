import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { resolve } from 'node:path';

const base = process.env.BBAI_QA_BASE_URL;
const wpPath = process.env.BBAI_QA_WP_PATH;
test.skip(!base || !wpPath, 'Run only in the isolated Smart Resume WordPress QA workflow.');

function seed(missing: number, remaining: number, source = 'remote_usage') {
  execFileSync('wp', [
    '--path=' + wpPath, 'eval-file', resolve('tests/e2e/smart-resume-fixture.php'),
    String(missing), String(remaining), source,
  ], { stdio: 'pipe' });
}

async function login(page: Page) {
  // Never let this synthetic browser contact an external backend.
  await page.route('**/*', async route => {
    const url = new URL(route.request().url());
    return url.origin === base ? route.continue() : route.abort();
  });
  await page.goto(base + '/wp-login.php');
  await page.locator('#user_login').fill(process.env.BBAI_QA_ADMIN_USER!);
  await page.locator('#user_pass').fill(process.env.BBAI_QA_ADMIN_PASSWORD!);
  await page.locator('#wp-submit').click();
  await expect(page).toHaveURL(/wp-admin/);
}

async function dashboard(page: Page, missing: number) {
  await page.goto(base + '/wp-admin/admin.php?page=bbai', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('[data-bbai-logged-in-dashboard]')).toBeVisible({ timeout: 30_000 });
  await expect(page.locator('[data-bbai-daily-queue-missing]')).toHaveText(String(missing));
}

const primary = (page: Page) => page.locator('[data-bbai-daily-primary-cta]');
const secondary = (page: Page) => page.locator('[data-bbai-daily-secondary-cta]');

async function visibleWithoutClipping(page: Page) {
  for (const button of [primary(page), secondary(page)]) {
    await expect(button).toBeVisible();
    const check = await button.evaluate(el => {
      const r = el.getBoundingClientRect();
      return {
        width: r.width, height: r.height, left: r.left, right: r.right,
        viewport: document.documentElement.clientWidth,
        scrollWidth: (el as HTMLElement).scrollWidth,
        clientWidth: (el as HTMLElement).clientWidth,
      };
    });
    expect(check.width).toBeGreaterThan(0);
    expect(check.height).toBeGreaterThanOrEqual(36);
    expect(check.left).toBeGreaterThanOrEqual(-1);
    expect(check.right).toBeLessThanOrEqual(check.viewport + 1);
    expect(check.scrollWidth).toBeLessThanOrEqual(check.clientWidth + 2);
  }
}

test.describe.configure({ mode: 'serial' });
test.setTimeout(120_000);

test('partial credits: bounded CTA and direct missing-library route on desktop and mobile', async ({ page }, info) => {
  seed(10, 3);
  await page.setViewportSize({ width: 1440, height: 1000 });
  await login(page);
  await dashboard(page, 10);
  await expect(primary(page)).toContainText('Generate ALT text for up to 3 images');
  await expect(primary(page)).toHaveAttribute('data-bbai-bulk-limit', '3');
  await expect(primary(page)).toHaveAttribute('data-action', 'generate-missing');
  await expect(secondary(page)).toContainText('Edit missing ALT text');
  await expect(secondary(page)).toHaveAttribute('href', /status=missing/);
  await visibleWithoutClipping(page);
  await page.screenshot({ path: info.outputPath('partial-desktop.png'), fullPage: true });
  await page.setViewportSize({ width: 390, height: 844 });
  await visibleWithoutClipping(page);
  await page.screenshot({ path: info.outputPath('partial-mobile.png'), fullPage: true });
});

test('zero credits: manual editing remains the primary action and opens the filtered library', async ({ page }, info) => {
  seed(10, 0);
  await page.setViewportSize({ width: 1440, height: 1000 });
  await login(page);
  await dashboard(page, 10);
  await expect(primary(page)).toContainText('Edit missing ALT text');
  await expect(primary(page)).toHaveAttribute('data-action', 'navigate');
  await expect(primary(page)).not.toHaveAttribute('data-bbai-bulk-limit', /.+/);
  await expect(page.locator('[data-bbai-daily-copy]')).toContainText('credits are used up');
  await visibleWithoutClipping(page);
  await page.screenshot({ path: info.outputPath('exhausted-desktop.png'), fullPage: true });
  await primary(page).click();
  await expect(page).toHaveURL(/page=bbai-library.*status=missing/);
  await expect(page.locator('#bbai-review-filter-tabs')).toBeVisible();
  await page.screenshot({ path: info.outputPath('missing-library.png'), fullPage: true });
});

test('returning user: saved images reduce the next pass; new credits are recognised', async ({ page }, info) => {
  seed(10, 3);
  await login(page);
  await dashboard(page, 10);
  await expect(primary(page)).toHaveAttribute('data-bbai-bulk-limit', '3');
  // Model successful saves using WordPress' real attachment metadata, not an AI call.
  seed(7, 25);
  await dashboard(page, 7);
  await expect(primary(page)).toContainText('Generate ALT text for up to 7 images');
  await expect(primary(page)).toHaveAttribute('data-bbai-bulk-limit', '7');
  await visibleWithoutClipping(page);
  await page.screenshot({ path: info.outputPath('returning-desktop.png'), fullPage: true });
});

test('estimated credit balance uses the non-numeric recommendation', async ({ page }, info) => {
  seed(10, 5, 'local_snapshot');
  await login(page);
  await dashboard(page, 10);
  await expect(primary(page)).toContainText('Generate next batch');
  await expect(primary(page)).toHaveAttribute('data-bbai-bulk-limit', '5');
  await expect(page.locator('[data-bbai-daily-copy]')).toContainText('may be out of date');
  await page.screenshot({ path: info.outputPath('estimated-credit-desktop.png'), fullPage: true });
});
