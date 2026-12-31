// cases.json のテストケースを、本物の Chrome で1件ずつ実行し、実際の結果と画面を残す。
// 不合格が在っても最後まで進む。結果は results.json、画面は shots-qa/ に出る
import { chromium } from 'playwright';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, readdirSync, readFileSync, writeFileSync } from 'node:fs';

const OPEN = process.env.APP_URL ?? 'http://localhost:8001/';      // 件数の制限をゆるめた物
const LIMITED = 'http://localhost:8002/'; // 10分に5件まで（B08 だけが使う）
const SHARED = 'http://localhost:8003/';  // 10分に5件まで（B10 だけが使う）
const SHORT = 'http://localhost:8004/';   // 15秒に5件まで（B11 だけが使う）
const NOMAIL = 'http://localhost:8005/';  // メールの書き出し先が使えない（D04 だけが使う）
const cases = JSON.parse(readFileSync(new URL('./cases.json', import.meta.url), 'utf8'));
mkdirSync('shots-qa', { recursive: true });

const csv = (env = {}) => execFileSync('php', ['bin/export.php'], { encoding: 'utf8', env: { ...process.env, ...env } });
const mails = () => (existsSync('var/mail') ? readdirSync('var/mail') : []);
const newMails = (before) => mails().filter((f) => !before.includes(f)).map((f) => readFileSync(`var/mail/${f}`, 'utf8'));
// 保存の件数。1件も無い時は表がまだ無いので、書き出しと同じ道を通して表を作らせてから数える
const saved = () => { csv(); return Number(execFileSync('php', ['-r', '$d=new PDO("sqlite:var/inquiries.sqlite");echo $d->query("SELECT COUNT(*) FROM inquiries")->fetchColumn();'], { encoding: 'utf8' })); };
class Ng extends Error {}
const must = (value, actual) => { if (!value) throw new Ng(actual); return actual; };

const GOOD = { name: '見本 太郎', company: '', email: 'taro@example.com', tel: '', topic: '見積もりの相談', message: '床の張り替えの費用を教えてください。', agree: true };
const fill = async (page, over = {}, base = OPEN) => {
  const v = { ...GOOD, ...over };
  await page.goto(base);
  for (const f of ['name', 'company', 'email', 'tel', 'message']) await page.locator(`#${f}`).fill(v[f]);
  await page.locator('#topic').selectOption(v.topic);
  await page.locator('#agree').setChecked(v.agree);
};
const next = (page) => page.getByRole('button', { name: '確認へ進む' }).click();
const send = (page) => page.getByRole('button', { name: 'この内容で送る' }).click();
const head = (page) => page.locator('h1').innerText();
const no = (page) => page.locator('.no').innerText();
const row = (page, label) => page.locator('dl > div', { hasText: label }).locator('dd').innerText();

/** 進んだら確認の画面になる */
const passes = (over) => async ({ page }) => {
  await fill(page, over); await next(page);
  const h = await head(page);
  return must(h === '内容の確認', h === '内容の確認' ? '確認の画面へ進んだ' : `「${h}」の画面のまま。${(await page.locator('.error').allInnerTexts()).join(' ')}`);
};
/** 進めず、その欄だけに理由が出る */
const refuses = (field, over, word) => async ({ page }) => {
  await fill(page, over); await next(page);
  const h = await head(page);
  if (h !== 'お問い合わせ') throw new Ng(`理由が出ず、「${h}」の画面へ進んだ`);
  const all = await page.locator('.error').allInnerTexts();
  const one = await page.locator(`#e-${field}`).innerText().catch(() => '');
  return must(all.length === 1 && one.includes(word), `「${all.join('／')}」と出た`);
};

/** 打った文が消えた欄の名前 */
const missing = async (page, v) => { const lost = []; for (const [k, x] of Object.entries({ ...GOOD, ...v })) if (k !== 'agree' && (await page.locator(`#${k}`).inputValue()) !== x) lost.push(k); if (!(await page.locator('#agree').isChecked())) lost.push('agree'); return lost; };
/** 続けて送り、受け付けた件数を返す */
const sendMany = async (page, base, times) => { let got = 0; for (let i = 1; i <= times; i++) { await fill(page, { message: `${i}件目の文` }, base); await next(page); await send(page); if ((await head(page)) !== '受付完了') break; got++; } return got; };
const mail254 = `${'a'.repeat(64)}@${'b'.repeat(63)}.${'b'.repeat(63)}.${'b'.repeat(57)}.com`;
if (mail254.length !== 254) throw new Error('A26 の長さが違う');

const run = {
  A01: refuses('name', { name: '' }, '入力してください'),
  A02: passes({ name: '林' }),
  A03: passes({ name: 'あ'.repeat(50) }),
  A04: refuses('name', { name: 'あ'.repeat(51) }, '50文字まで'),
  A05: refuses('name', { name: '　　　' }, '入力してください'),
  A06: refuses('name', { name: '\u200B\u200B\u200B' }, '入力してください'),
  A07: passes({ company: 'あ'.repeat(100) }),
  A08: refuses('company', { company: 'あ'.repeat(101) }, '100文字まで'),
  A09: refuses('email', { email: 'taro.example.com' }, '例：'),
  A10: async ({ page }) => { await fill(page, { email: 'ｔａｒｏ＠ｅｘａｍｐｌｅ．ｃｏｍ' }); await next(page); const s = await row(page, 'メールアドレス'); return must(s === 'taro@example.com', `「${s}」と出た`); },
  A11: refuses('tel', { tel: '030000000' }, '市外局番から'),
  A12: passes({ tel: '0300000000' }),
  A13: passes({ tel: '030000000000000' }),
  A14: refuses('tel', { tel: '0300000000000000' }, '市外局番から'),
  A15: async ({ page }) => { await fill(page); await next(page); const s = await row(page, '電話番号'); return must(s === '入力なし', `「${s}」と出た`); },
  A16: async ({ page }) => { await fill(page, { tel: '０９０ー００００ー００００' }); await next(page); const s = await row(page, '電話番号'); return must(s === '090-0000-0000', `「${s}」と出た`); },
  A17: passes({ message: 'あ'.repeat(2000) }),
  A18: refuses('message', { message: 'あ'.repeat(2001) }, '2,001'),
  A19: refuses('message', { message: '\u200B\u200B\u200B' }, '入力してください'),
  A20: refuses('topic', { topic: '' }, '選んでください'),
  A21: refuses('agree', { agree: false }, 'チェックを入れて'),
  A22: async ({ page }) => { await page.goto(OPEN); await next(page); const n = await page.locator('.error').count(); const t = await page.locator('.notice p').innerText(); return must(n === 5 && t.includes('あと5か所'), `「${t}」と出て、理由は${n}つ`); },
  A23: passes({ tel: '+81 90-0000-0000' }),
  A24: passes({ message: `${'あ'.repeat(1000)}\n${'あ'.repeat(999)}` }),
  A25: refuses('message', { message: `${'あ'.repeat(1000)}\n${'あ'.repeat(1000)}` }, '2,001'),
  A26: passes({ email: mail254 }),
  A27: refuses('email', { email: `${mail254}m` }, '例：'),
  A28: passes({ tel: '+0-3-0-0-0-0-0-0-0-0-0-0-0-0-0' }),
  A29: refuses('tel', { tel: '+0--3-0-0-0-0-0-0-0-0-0-0-0-0-0' }, '市外局番から'),
  A30: passes({ message: '林' }),
  A31: async ({ page }) => { const v = { name: '残る 太郎', company: '見本の会社', email: 'x', tel: '03-0000-0000', message: '1行目\n2行目' }; await fill(page, v); await next(page); const h = await head(page); const lost = await missing(page, v); return must(h === 'お問い合わせ' && lost.length === 0, lost.length ? `消えた欄：${lost.join('・')}` : '7つの欄が全部残った'); },
  B01: async ({ page }) => { const a = saved(); await fill(page); await next(page); await send(page); const n = await no(page); const d = saved() - a; return must(/^[0-9A-F]{4}-[0-9A-F]{4}$/.test(n) && d === 1, `受付番号が出た。保存は${d}件増えた`); },
  B02: async ({ page }) => { const v = { name: '戻る 花子', company: '見本の会社', tel: '03-0000-0000', message: '1行目\n2行目' }; await fill(page, v); await next(page); await page.getByRole('button', { name: '入力に戻って直す' }).click(); const lost = await missing(page, v); return must(lost.length === 0, lost.length ? `消えた欄：${lost.join('・')}` : '7つの欄が全部残った'); },
  B03: async ({ page }) => { const a = saved(); await fill(page); await next(page); await page.getByRole('button', { name: 'この内容で送る' }).dblclick(); await page.locator('.no').waitFor(); await page.waitForTimeout(500); const d = saved() - a; return must(d === 1, `保存は${d}件増えた`); },
  B04: async ({ page }) => { await fill(page); await next(page); await send(page); const n = await no(page); const a = saved(); await page.reload(); const m = await no(page); const d = saved() - a; return must(n === m && d === 0, `番号は${n === m ? '同じ' : '変わった'}。保存は${d}件増えた`); },
  B05: async ({ page }) => { await fill(page); await next(page); await send(page); await no(page); const a = saved(); await page.goBack(); const h = await head(page); const d = saved() - a; return must(h === '受付完了' && d === 0, `「${h}」の画面が出た。保存は${d}件増えた`); },
  B06: async ({ page, context }) => { const two = await context.newPage(); await fill(page, { message: '1件目' }); await next(page); await fill(two, { message: '2件目' }); await next(two); await send(page); const n1 = await no(page); await send(two); const n2 = await no(two); await page.reload(); const now = await no(page); return must(now === n1, now === n1 ? '1件目の番号のままだった' : now === n2 ? '1件目の画面なのに、2件目の番号に変わった' : '別の番号が出た'); },
  B07: async ({ page, context }) => { await fill(page, { message: '消えると困る文' }); await next(page); const a = saved(); await context.clearCookies(); await send(page); const t = await page.locator('.notice').innerText(); const m = await page.locator('#message').inputValue(); const d = saved() - a; return must(t.includes('まだ送られていません') && m === '消えると困る文' && d === 0, `「まだ送られていません」が${t.includes('まだ送られていません') ? '出た' : '出ない'}。文は${m ? '残った' : '消えた'}。保存は${d}件増えた`); },
  B08: async ({ page }) => { const got = await sendMany(page, LIMITED, 6); const m = await page.locator('#message').inputValue().catch(() => ''); const t = await page.locator('.notice').innerText().catch(() => ''); return must(got === 5 && m === '6件目の文' && t.includes('受付を止めています'), `受け付けたのは${got}件。6件目は「${t}」と出て、文は${m ? '残った' : '残らない'}`); },
  B09: async ({ page, browser }) => { await fill(page, { message: '他人に見せない文' }); await next(page); const other = await browser.newContext(); const p = await other.newPage(); await p.goto(page.url()); const h = await head(p); const leak = (await p.content()).includes('他人に見せない文'); await other.close(); return must(h === 'お問い合わせ' && !leak, `「${h}」の画面が出た。文は${leak ? '見えた' : '見えない'}`); },
  B10: async ({ page, browser }) => { const got = await sendMany(page, SHARED, 5); const other = await browser.newContext(); const p = await other.newPage(); await fill(p, { message: '別の人の文' }, SHARED); await next(p); await send(p); const t = await p.locator('.notice').innerText().catch(() => ''); const m = await p.locator('#message').inputValue().catch(() => ''); await other.close(); return must(got === 5 && t.includes('受付を止めています') && m === '別の人の文', `1つ目のブラウザから${got}件。別のブラウザの1件は${t ? '止まった' : '受け付けた'}。文は${m ? '残った' : '残らない'}`); },
  B11: async ({ page }) => { const got = await sendMany(page, SHORT, 6); const stopped = (await head(page)) !== '受付完了'; await page.waitForTimeout(16000); await next(page); await send(page); const h = await head(page); return must(got === 5 && stopped && h === '受付完了', `5件の後で${stopped ? '止まった' : '止まらない'}。15秒を過ぎた後は「${h}」の画面が出た`); },
  B12: async ({ page, browser }) => { await fill(page); await next(page); await send(page); const n = await no(page); const other = await browser.newContext(); const p = await other.newPage(); await p.goto(page.url()); const h = await head(p); const leak = (await p.content()).includes(n); await other.close(); return must(h === 'お問い合わせ' && !leak, `「${h}」の画面が出た。受付番号は${leak ? '見えた' : '見えない'}`); },
  B13: async ({ page }) => { const a = saved(); await fill(page); await page.getByRole('button', { name: '確認へ進む' }).evaluate((b) => { b.value = 'send'; }); await next(page); const t = await page.locator('.notice').innerText().catch(() => ''); const d = saved() - a; return must(t.includes('まだ送られていません') && d === 0, `「まだ送られていません」が${t.includes('まだ送られていません') ? '出た' : '出ない'}。保存は${d}件増えた`); },
  C01: async ({ page }) => { let fired = false; page.on('dialog', (d) => { fired = true; d.dismiss(); }); const x = '<script>alert(1)</script>'; await fill(page, { name: x }); await next(page); const s = await row(page, 'お名前'); return must(s === x && !fired, `「${s}」と文字のまま出た。${fired ? '動いた' : '動かない'}`); },
  C02: async ({ page }) => { await fill(page); await next(page); await send(page); return must(/^[0-9A-F-]{9}$/.test(await no(page)), '受付番号が出た'); },
  C03: async ({ page }) => { const wide = []; const look = async (w) => { const o = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth); if (o > 0) wide.push(`${w}が${o}px`); }; await page.goto(OPEN); await look('入力'); await next(page); await look('理由つき'); await fill(page, { name: 'W'.repeat(50), email: `${'a'.repeat(60)}@example.com`, message: 'https://example.com/' + 'x'.repeat(200) }); await next(page); await look('確認'); await send(page); await look('完了'); return must(wide.length === 0, wide.length ? `はみ出した：${wide.join('・')}` : '4画面とも、はみ出しは0px'); },
  C04: async ({ page }) => { await page.goto(OPEN); const stops = []; const k = page.keyboard; const tab = async () => { await k.press('Tab'); stops.push(await page.evaluate(() => document.activeElement.id || document.activeElement.textContent.trim())); }; const type = { name: '鍵盤 一郎', email: 'key@example.com', message: 'キーボードだけで送ります。' }; for (let i = 0; i < 14; i++) { await tab(); const at = stops.at(-1); if (type[at]) await k.type(type[at]); if (at === 'topic') await k.press('ArrowDown'); if (at === 'agree') await k.press('Space'); if (at === '確認へ進む') { await k.press('Enter'); break; } } await page.waitForURL(/confirm=/); for (let i = 0; i < 6; i++) { await tab(); if (stops.at(-1) === 'この内容で送る') { await k.press('Enter'); break; } } await page.locator('.no').waitFor(); return must(!stops.includes('website'), `受付番号が出た。見えない欄に${stops.includes('website') ? '止まった' : '止まらない'}`); },
  C05: async ({ page }) => { await fill(page, { email: 'x', name: '' }); await next(page); await page.locator('.notice a', { hasText: 'メール' }).click(); await page.waitForTimeout(300); const at = await page.evaluate(() => document.activeElement.id); return must(at === 'email', at === 'email' ? 'メールの欄に移り、そのまま打てる' : `メールの欄に移らない（今の場所「${at}」）`); },
  C06: async ({ page }) => { await fill(page, { message: '=1+1', name: 'CSV 確認' }); await next(page); await send(page); await no(page); const line = csv().split('\r\n').find((l) => l.includes('CSV 確認')) ?? ''; return must(line.includes("'=1+1"), line.includes("'=1+1") ? "「'=1+1」と、文字の形で出た" : '式のまま出た'); },
};

Object.assign(run, {
  C07: async ({ page }) => { await fill(page, { tel: '09000000000', name: 'ゼロ 確認' }); await next(page); await send(page); await no(page); const all = csv(); const line = all.split('\r\n').find((l) => l.includes('ゼロ 確認')) ?? ''; const bom = all.startsWith('\uFEFF'); const zero = line.includes("'09000000000"); return must(bom && zero, `印は${bom ? '在る' : '無い'}。番号は${zero ? '「\'09000000000」と、文字の形で出た' : '数の形で出た'}`); },
  D01: async ({ page }) => { const a = mails(); await fill(page); await next(page); await page.getByRole('button', { name: 'この内容で送る' }).dblclick(); await page.locator('.no').waitFor(); await page.waitForTimeout(500); const m = newMails(a); const to = (x) => m.filter((s) => s.startsWith(`To: ${x}\n`)).length; const [o, c] = [to('owner@example.com'), to('taro@example.com')]; return must(m.length === 2 && o === 1 && c === 1, `担当者へ${o}通、お客さまへ${c}通`); },
  D02: async ({ page }) => { const a = mails(); await fill(page, { name: '目印の名前', message: '目印の内容' }); await next(page); await send(page); await no(page); const s = newMails(a).find((x) => x.startsWith('To: taro@example.com\n')) ?? ''; const leak = s.includes('目印'); return must(s !== '' && !leak, s === '' ? 'お客さま宛てのメールが無い' : `入力した文は${leak ? '載っていた' : '載っていない'}`); },
  D03: async ({ page }) => { const a = mails(); await fill(page, { message: '目印の内容' }); await next(page); await send(page); await no(page); const s = newMails(a).find((x) => x.startsWith('To: owner@example.com\n')) ?? ''; const [body, reply] = [s.includes('目印の内容'), s.includes('Reply-To: taro@example.com\n')]; return must(body && reply, `内容は${body ? '載っている' : '無い'}。返信先は${reply ? 'お客さま' : 'お客さまでない'}`); },
  D04: async ({ page }) => { await fill(page, { name: '失敗 確認' }, NOMAIL); await next(page); await send(page); const t = await page.locator('main').innerText(); const line = csv({ DB_DSN: 'sqlite:/tmp/nomail.sqlite' }).split('\r\n').find((l) => l.includes('失敗 確認')) ?? ''; return must(t.includes('この番号をお控えください') && line.endsWith('失敗'), `番号を控えるよう${t.includes('この番号をお控えください') ? '伝えた' : '伝えない'}。CSV は「${line.split(',').at(-1) || '行が無い'}」`); },
});
for (const c of cases) if (!run[c.id]) throw new Error(`${c.id} の動かし方が無い`);

const browser = await chromium.launch();
const results = [];
for (const c of cases) {
  const context = await browser.newContext({ viewport: c.id === 'C03' ? { width: 375, height: 812 } : { width: 1000, height: 900 }, javaScriptEnabled: c.id !== 'C02', locale: 'ja-JP' });
  context.setDefaultTimeout(8000);
  const page = await context.newPage();
  let r;
  try { r = { id: c.id, result: '合格', actual: await run[c.id]({ page, context, browser }) }; }
  catch (e) { r = { id: c.id, result: e instanceof Ng ? '不合格' : '実行できず', actual: e.message.split('\n')[0] }; }
  await page.screenshot({ path: `shots-qa/${c.id}.png` }).catch(() => {});
  await context.close();
  results.push(r);
  console.log(r.result, c.id, r.actual);
}
const meta = { commit: process.env.GITHUB_SHA ?? '', run: process.env.GITHUB_RUN_ID ?? '', at: new Date().toISOString(), browser: `Chromium ${browser.version()}`, php: execFileSync('php', ['-r', 'echo PHP_VERSION;'], { encoding: 'utf8' }) };
await browser.close();
writeFileSync('results.json', JSON.stringify({ meta, results }, null, 1));
const count = (k) => results.filter((r) => r.result === k).length;
console.log(`合格 ${count('合格')}・不合格 ${count('不合格')}・実行できず ${count('実行できず')}／${results.length}件`);
process.exitCode = count('合格') === results.length ? 0 : 1;
