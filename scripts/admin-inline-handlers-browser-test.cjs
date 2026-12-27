// Checks Admin form behavior in Chrome under the real Content Security
// Policy. Started by scripts/admin-inline-handlers-runtime-test.php against a
// disposable install.
const {chromium} = require('playwright-core');
const fs = require('fs');
const path = require('path');

const [base, password, readerId, out] = process.argv.slice(2);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base) || process.env.BMS_DB_DANGER_RESET !== '1') {
  throw Error('A disposable loopback install is required.');
}
const result = {violations: []};

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.BMS_BROWSER_EXECUTABLE || '/usr/bin/google-chrome', args: ['--no-sandbox']});
  try {
    const context = await browser.newContext({viewport: {width: 1440, height: 900}});
    await context.route('**/*', (route) => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    const page = await context.newPage();
    page.on('console', (message) => {
      if (/Content Security Policy|Refused to execute/i.test(message.text())) {
        result.violations.push(page.url() + ': ' + message.text());
      }
    });
    let answer = 'dismiss';
    let question = '';
    page.on('dialog', async (dialog) => {
      question = dialog.message();
      await (answer === 'accept' ? dialog.accept() : dialog.dismiss());
    });

    await page.goto(base + '/admin/login.php');
    await page.locator('[name=username]').fill('owner');
    await page.locator('[name=password]').fill(password);
    await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);

    // Analytics: choosing a range loads it.
    await page.goto(base + '/admin/analytics.php');
    const range = page.locator('#analytics-range');
    if (await range.count()) {
      await Promise.all([page.waitForNavigation({timeout: 5000}).catch(() => null), range.selectOption('30d')]);
      result.analytics_range = new URL(page.url()).searchParams.get('range') || '';
    }

    // Accounts: Deactivate, in the row's Actions menu, asks first.
    const openDeactivate = async () => {
      await page.goto(base + '/admin/users.php');
      const form = page.locator('form:has(input[name=user_id][value="' + readerId + '"]):has(input[name=status][value=inactive])');
      await form.locator('xpath=ancestor::details[1]/summary').click();
      return form.locator('button[type=submit]');
    };
    let deactivate = await openDeactivate();
    question = '';
    answer = 'dismiss';
    await deactivate.click();
    await page.waitForTimeout(500);
    result.deactivate_question = question;
    result.deactivate_declined_kept = new URL(page.url()).pathname.endsWith('/admin/users.php') && (await deactivate.count()) === 1;
    deactivate = await openDeactivate();
    answer = 'accept';
    await Promise.all([page.waitForNavigation(), deactivate.click()]);
    result.deactivate_accepted = true;

    // The account editor: Delete Account asks first.
    await page.goto(base + '/admin/user-edit.php?id=' + readerId);
    const deleteForm = page.locator('form[data-confirm^="Delete this account?"]');
    question = '';
    answer = 'dismiss';
    if (await deleteForm.count()) {
      // The form's own required confirmation comes first.
      await deleteForm.locator('#confirm_username').fill('scanreader');
      await deleteForm.locator('button[type=submit]').first().click();
      await page.waitForTimeout(500);
      result.delete_question = question;
      // Each choice for the account's comments brings its own question.
      await deleteForm.locator('#comments_action').selectOption('reassign');
      question = '';
      await deleteForm.locator('button[type=submit]').first().click();
      await page.waitForTimeout(500);
      result.delete_question_reassign = question;
      result.delete_declined_kept = new URL(page.url()).pathname.endsWith('/admin/user-edit.php');
    }
    // Deleting for good asks first, and says how many (Work 85C).
    const asked = async (address, act) => {
      await page.goto(base + address);
      question = '';
      answer = 'dismiss';
      await act();
      await page.waitForTimeout(500);
      return question;
    };
    const deleteFirst = async () => {
      const menu = page.locator('.content-actions-menu').first();
      await menu.locator('summary').click();
      await menu.locator('button', {hasText: 'Delete permanently'}).click();
    };
    const bulkDelete = async () => {
      await page.locator('[data-select-all]').check();
      await page.locator('#content_bulk_action').selectOption('delete_permanent');
      await page.locator('#bulk-content-form button[type=submit]').click();
    };
    result.trash_one = await asked('/admin/content.php?status=trash', deleteFirst);
    result.trash_bulk = await asked('/admin/content.php?status=trash', bulkDelete);
    result.trash_empty = await asked('/admin/content.php?status=trash', () => page.getByRole('button', {name: 'Empty Trash'}).click());
    result.page_trash_one = await asked('/admin/pages.php?status=trash', deleteFirst);
    result.page_trash_empty = await asked('/admin/pages.php?status=trash', () => page.getByRole('button', {name: 'Empty Page Trash'}).click());
    await page.goto(base + '/admin/content.php?status=trash');
    result.trash_kept = await page.locator('.content-record').count();
    // Accepted, the bulk delete deletes.
    await page.locator('[data-select-all]').check();
    await page.locator('#content_bulk_action').selectOption('delete_permanent');
    answer = 'accept';
    await Promise.all([page.waitForNavigation(), page.locator('#bulk-content-form button[type=submit]').click()]);
    result.trash_after = await page.locator('.content-record').count();
    await context.close();
  } finally {
    await browser.close();
    fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify(result, null, 2));
  }
})().catch((error) => { console.error(error); process.exitCode = 1; });
