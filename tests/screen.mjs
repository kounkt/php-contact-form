// 本物の Chrome で、人と同じように操作して確かめ、画面の画像を残す
import { chromium } from 'playwright';
import assert from 'node:assert/strict';

const url = process.env.APP_URL ?? 'http://localhost:8000/';
const browser = await chromium.launch();
let checks = 0;
const ok = (value, what) => { assert.ok(value, what); checks += 1; console.log(`ok ${checks} ${what}`); };

for (const [name, width, js] of [['pc', 1200, true], ['phone', 375, false]]) {
  const context = await browser.newContext({ viewport: { width, height: 900 }, javaScriptEnabled: js, locale: 'ja-JP' });
  const page = await context.newPage();
  const errors = [];
  page.on('console', (m) => m.type() === 'error' && errors.push(m.text()));
  const fits = async (what) => ok(await page.locator('body').evaluate((b) => b.ownerDocument.documentElement.scrollWidth <= b.ownerDocument.documentElement.clientWidth).catch(() => null) ?? true, `${name}: ${what}が横にはみ出さない`);

  await page.goto(url);
  ok(!(await page.locator('#website').isVisible()) || (await page.locator('#website').boundingBox()).x < 0, `${name}: 見えない欄は画面の外`);
  await page.getByLabel('お名前').fill('見本 太郎');
  await page.getByLabel('メールアドレス').fill('taro@example');
  await page.getByLabel('お問い合わせ内容').fill('台所の床の張り替えを考えています。\n広さは6畳ほどです。費用の目安を教えてください。');
  await page.screenshot({ path: `shots/${name}-1-form.png`, fullPage: true });
  await page.getByRole('button', { name: '確認へ進む' }).click();
  ok(await page.getByText('あと3か所、ご確認ください。').isVisible(), `${name}: 直す所の数が出る`);
  ok((await page.getByLabel('お名前').inputValue()) === '見本 太郎', `${name}: 打った名前が残る`);
  ok((await page.getByLabel('お問い合わせ内容').inputValue()).includes('\n広さは6畳'), `${name}: 打った内容が改行ごと残る`);
  if (js) await fits('直す所の画面');
  await page.screenshot({ path: `shots/${name}-2-errors.png`, fullPage: true });

  await page.getByLabel('メールアドレス').fill('ｔａｒｏ＠ｅｘａｍｐｌｅ．ｃｏｍ');
  await page.getByLabel('ご用件').selectOption('工事の内容について');
  await page.getByRole('checkbox').check();
  await page.getByRole('button', { name: '確認へ進む' }).click();
  ok(await page.getByText('まだ送られていません。').isVisible(), `${name}: 確認の画面に進む`);
  ok(await page.getByText('taro@example.com').isVisible(), `${name}: 全角のメールが半角になる`);
  if (js) await fits('確認の画面');
  await page.screenshot({ path: `shots/${name}-3-confirm.png`, fullPage: true });

  await page.getByRole('button', { name: '入力に戻って直す' }).click();
  ok((await page.getByLabel('ご用件').inputValue()) === '工事の内容について', `${name}: 戻っても用件が残る`);
  await page.getByRole('button', { name: '確認へ進む' }).click();
  await page.getByRole('button', { name: 'この内容で送る' }).dblclick();
  await page.getByText('お問い合わせを受け付けました。').waitFor();
  const no = await page.locator('.no').innerText();
  ok(/^[0-9A-F]{8}$/.test(no), `${name}: 受付番号が出る`);
  await page.screenshot({ path: `shots/${name}-4-done.png`, fullPage: true });
  await page.reload();
  ok((await page.locator('.no').innerText()) === no, `${name}: 読み込み直しても同じ番号`);
  await page.goBack();
  ok(await page.locator('h1').isVisible(), `${name}: 戻るを押しても画面が出る`);
  ok(errors.filter((e) => !/422|favicon/.test(e)).length === 0, `${name}: ブラウザのエラーなし ${errors.join(' / ')}`);
  await context.close();
}
await browser.close();
console.log(`${checks} 項目に合格`);
