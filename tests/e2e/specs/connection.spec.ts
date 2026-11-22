/**
 * Connection tab: save_settings(connection) A:9543, create_connection A:9479,
 * cancel_pending_connection A:9504.
 */
import { test, expect } from '../lib/fixtures';
import { actionForm, clickAndReadNotice, gotoTab, settingsForm, submitForm } from '../lib/admin';
import { count, getOption, lit, query, t, tableExists } from '../lib/db';


const MONEY_KEY = 'mobo_core_money_target_preference';
const SAVED_AT_KEY = 'mobo_core_money_target_preference_saved_at';

test.describe('Connection tab', () => {
  test('"ذخیره اطلاعات اتصال" persists the target-currency preference', async ({ page }) => {
    /* Batch C contract (fix-queues-1122): the target currency changes prices, so the
     * select is saved ONLY together with the explicit enable checkbox; the disable
     * checkbox removes it (10.33.67 behaviour). Saving the form alone never touches it. */
    await gotoTab(page, 'connection');
    const form = settingsForm(page, 'connection');
    const select = form.locator(`select[name="${MONEY_KEY}"]`);
    await expect(select).toBeVisible();
    const original = await select.inputValue();
    const originalOption = getOption(MONEY_KEY);
    const originallyExplicit = getOption(SAVED_AT_KEY) !== null;
    const options = await select.locator('option').evaluateAll((els) => els.map((e) => (e as HTMLOptionElement).value));
    const target = options.find((v) => v !== original);
    test.skip(!target, 'only one target-currency choice is offered');

    try {
      /* Without the enable checkbox the choice is not saved. */
      await select.selectOption(target!);
      const ignored = await submitForm(page, form);
      expect(ignored.type, ignored.message).toBe('success');
      expect(getOption(MONEY_KEY), 'not saved without the enable checkbox').toBe(originalOption);

      await gotoTab(page, 'connection');
      const form2 = settingsForm(page, 'connection');
      await form2.locator(`select[name="${MONEY_KEY}"]`).selectOption(target!);
      await form2.locator('input[name="mobo_core_money_conversion_enable"]').check();
      const n = await submitForm(page, form2);
      expect(n.type, n.message).toBe('success');
      expect(getOption(MONEY_KEY), 'wp_options value').toBe(target);
      expect(getOption(SAVED_AT_KEY), 'explicit opt-in recorded').not.toBeNull();
      await expect(settingsForm(page, 'connection').locator(`select[name="${MONEY_KEY}"]`)).toHaveValue(target!);
    } finally {
      await gotoTab(page, 'connection');
      const restoreForm = settingsForm(page, 'connection');
      if (originallyExplicit) {
        await restoreForm.locator(`select[name="${MONEY_KEY}"]`).selectOption(original);
        await restoreForm.locator('input[name="mobo_core_money_conversion_enable"]').check();
      } else {
        await restoreForm.locator('input[name="mobo_core_money_conversion_disable"]').check();
      }
      const restore = await submitForm(page, restoreForm);
      expect(restore.type).toBe('success');
      if (originallyExplicit) {
        expect(getOption(MONEY_KEY)).toBe(original);
      } else {
        expect(getOption(MONEY_KEY), 'conversion disabled again (10.33.67 behaviour)').toBeNull();
        expect(getOption(SAVED_AT_KEY)).toBeNull();
      }
    }
  });

  test('invalid webhook security code is blocked and nothing is saved', async ({ page }) => {
    await gotoTab(page, 'connection');
    const before = getOption('mobo_core_security_code');
    const form = settingsForm(page, 'connection');
    const input = form.locator('[name="mobo_core_security_code"]');
    await input.fill('کد نامعتبر با فاصله');
    const urlBefore = page.url();
    // The input carries pattern="[!-~]{1,255}": the browser must refuse to submit.
    await form.locator('button[type="submit"]').last().click();
    await page.waitForTimeout(1500);
    expect(page.url(), 'no admin-post navigation happened').toBe(urlBefore);
    expect(await input.evaluate((el: HTMLInputElement) => el.validity.patternMismatch)).toBe(true);
    expect(getOption('mobo_core_security_code')).toBe(before);
    // Server-side guard (A:9602) is the second line of defense; it is not reachable through the UI.
  });

  test('"ایجاد اتصال" creates a pending Connection and "لغو اتصال در انتظار" deletes it', async ({ page }) => {
    test.skip(!tableExists('mobo_connections'), 'Multi-Connection storage table is not installed on this site');
    // Generated, throw-away test token for the local staging site only.
    const token = `e2e-pending-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
    const conns = t('mobo_connections');

    await gotoTab(page, 'connection');
    const create = actionForm(page, 'mobo_core_create_connection');
    await create.locator('#mobo_new_connection_token').fill(token);
    const created = await clickAndReadNotice(page, create.locator('button[type="submit"]'));
    expect(created.type, created.message).toBe('success');
    expect(created.message).toContain('توکن ذخیره شد');

    const rows = query(`SELECT id, is_enabled, is_default, display_name FROM ${conns} WHERE license_token = ${lit(token)}`);
    expect(rows, 'exactly one pending connection row').toHaveLength(1);
    expect(rows[0].is_enabled).toBe('0');
    expect(rows[0].is_default).toBe('0');
    const id = Number(rows[0].id);

    // Same token again must be refused (unique token per Connection).
    await gotoTab(page, 'connection');
    await actionForm(page, 'mobo_core_create_connection').locator('#mobo_new_connection_token').fill(token);
    const dup = await clickAndReadNotice(page, actionForm(page, 'mobo_core_create_connection').locator('button[type="submit"]'));
    expect(dup.type).toBe('error');
    expect(dup.message).toContain('اتصال ساخته نشد');
    expect(count(`SELECT COUNT(*) FROM ${conns} WHERE license_token = ${lit(token)}`)).toBe(1);

    // The pending Connection page offers the cancel control.
    await gotoTab(page, 'connection', { mobo_connection_id: String(id) });
    const cancel = actionForm(page, 'mobo_core_cancel_pending_connection').filter({ has: page.locator(`input[name="connection_id"][value="${id}"]`) });
    await expect(cancel.locator('button[type="submit"]')).toHaveText('لغو اتصال در انتظار');
    const cancelled = await clickAndReadNotice(page, cancel.locator('button[type="submit"]'));
    expect(cancelled.type, cancelled.message).toBe('success');
    expect(cancelled.message).toContain('اتصال در انتظار و توکن ذخیره‌شده آن حذف شد');
    expect(count(`SELECT COUNT(*) FROM ${conns} WHERE id = ${lit(id)}`), 'row deleted').toBe(0);
    if (tableExists('mobo_connection_settings')) {
      expect(count(`SELECT COUNT(*) FROM ${t('mobo_connection_settings')} WHERE connection_id = ${lit(id)}`), 'scoped settings deleted').toBe(0);
    }
  });
});
