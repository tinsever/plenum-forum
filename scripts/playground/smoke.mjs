import assert from 'node:assert/strict';
import { chromium } from '../../build/playground-deps/node_modules/playwright-core/index.mjs';

const address = process.env.PLENUM_PLAYGROUND_URL || 'http://127.0.0.1:8971/';

async function openThread(page) {
  const forum = page.frameLocator('#forum');
  await forum.getByRole('link', { name: 'Austausch', exact: true }).first().click({ timeout: 50_000 });
  await forum.locator('h1').filter({ hasText: 'Austausch' }).waitFor({ timeout: 25_000 });
  await forum.getByRole('link', { name: 'Willkommen im Plenum', exact: true }).first().click();
  await forum.locator('h1').filter({ hasText: 'Willkommen im Plenum' }).waitFor({ timeout: 25_000 });
  return forum;
}

const browser = await chromium.launch({ channel: 'chrome', headless: true });
try {
  const context = await browser.newContext();
  const page = await context.newPage();
  await page.goto(address);
  await page.getByRole('link', { name: 'Plenum ausprobieren', exact: true }).click();
  const forum = await openThread(page);
  assert.match(await forum.locator('body').innerText(), /Hallo! Dieses Forum läuft in Ihrem Browser/);

  const text = `Eine Testantwort aus dem Browser ${Date.now()}`;
  await forum.locator('.ck-editor__editable[contenteditable=true]').first().pressSequentially(text);
  const submitted = page.waitForResponse(response => response.request().method() === 'POST'
    && response.request().postData()?.includes('quickReply'), { timeout: 25_000 });
  await forum.getByRole('button', { name: 'Antworten', exact: true }).last().click();
  const response = await submitted;
  assert.equal(response.status(), 200, await response.text());
  assert.equal(response.fromServiceWorker(), true);

  const reply = forum.locator('.messageBody').getByText(text, { exact: true });
  await reply.waitFor({ timeout: 25_000 });
  const thread = page.frames().find(frame => frame.url().includes('thread/'));
  await thread.goto(thread.url());
  await reply.waitFor({ timeout: 25_000 });
  console.log('The real editor posted a browser-local reply that survived reloading the thread.');

  const board = `Demo-Forum ${Date.now()}`;
  await page.getByRole('button', { name: 'Administration', exact: true }).click();
  await forum.locator('h1').filter({ hasText: /^Foren$/ }).waitFor({ timeout: 25_000 });
  await forum.locator('.contentHeaderNavigation').getByRole('link', { name: 'Forum hinzufügen', exact: true }).click();
  // The form script drops this from the hidden link target once it has loaded.
  await forum.locator('#externalURL:not([required])').waitFor({ state: 'attached', timeout: 25_000 });
  await forum.locator('#title').fill(board);
  const saved = page.waitForResponse(response => response.request().method() === 'POST'
    && response.url().includes('/forum/acp/'), { timeout: 25_000 });
  await forum.locator('form:has(#title) [type=submit]').click();
  assert.ok((await saved).status() < 400);
  await page.getByRole('button', { name: 'Forum', exact: true }).click();
  const boardLink = forum.getByRole('link', { name: board, exact: true });
  await boardLink.waitFor({ timeout: 25_000 });
  console.log('The demo administrator created a board visible in the forum.');

  const other = await context.newPage();
  await other.goto(new URL('playground/', address).href);
  const otherForum = await openThread(other);
  assert.equal(await otherForum.getByText(text, { exact: true }).count(), 0);
  await other.close();
  console.log('A second tab opened its own copy of the sample forum.');

  const before = await page.locator('#forum').getAttribute('src');
  await page.getByRole('button', { name: 'Demo zurücksetzen' }).click();
  await forum.getByRole('link', { name: 'Austausch', exact: true }).first().waitFor({ timeout: 50_000 });
  assert.equal(await boardLink.count(), 0);
  await openThread(page);
  assert.notEqual(await page.locator('#forum').getAttribute('src'), before);
  assert.equal(await reply.count(), 0);
  console.log('Reset cleared the board and reply and restored the sample forum.');
} finally {
  await browser.close();
}
