#!/usr/bin/env node
/*
 * gambl.com game collector → game-library JSON for the admin (游戏库 › 上传 JSON 导入, or `php artisan games:import file`).
 *
 * Runs on a PC with Google Chrome installed, in a VISIBLE Chrome window (gambl.com is behind Cloudflare, which
 * rejects headless browsers and servers). If Cloudflare shows a check, complete it yourself in that window;
 * the script waits for it.
 *
 * Rules kept from the first collection: robots.txt is respected (never any /api/, /go/ or /search URL), at least
 * 10 seconds between page loads, no login, nothing submitted.
 *
 * Usage:
 *   npm i playwright-core sharp        (once, in this folder)
 *   node collect.cjs [--limit 30] [--max 3000] [--split 100] [--skip old.json ...] [--out library-new.json] URL [URL ...]
 *
 *   --limit N   games per list (default 30; a list page shows at most 100, the rest needs the site's /api/, which
 *               robots.txt forbids)
 *   --max N     stop after N new games in total
 *   --split N   N games per output file (default 100), so each file stays small enough to upload
 *   --skip F    games already collected: a library JSON (.json or .json.gz) or a text file with one title per
 *               line; repeatable. Games whose title matches are not opened at all.
 *
 * Each URL is a gambl.com list page:
 *   /zh/soft/{provider}/{type}   e.g. /zh/soft/pragmatic-play/slots, /zh/soft/ka-gaming/roulettes
 *                                → the first --limit games of that list, in the site's default (popularity) order
 *   /zh/soft/{provider}          e.g. /zh/soft/jdb-gaming
 *                                → the first --limit games over that provider's type lists, biggest list first
 *   /zh/soft                     → every provider in the site's own order, each like /zh/soft/{provider}
 *
 * Output (same shape as library.json): { source, providers: [{name, slug, games, founded, website, owner, logo}],
 *   games: [{title, provider, type, themes, features, reels, rows, lines, rtp, release_year, plays, description,
 *   cover, screenshots}] } with pictures embedded as data URIs. Screenshots are re-encoded to JPEG q82, at most
 *   1280 px wide; covers and logos over 500 KB get the same treatment at 800 px, so the file stays importable.
 *
 * Resume-safe: each finished game is appended to {out}.games.ndjson; run the same command again after an
 * interruption and finished games are skipped. Output: {out without .json}-001.json, -002.json, …
 */
const fs = require('fs');
const os = require('os');
const path = require('path');

let chromium;
try { ({ chromium } = require('playwright-core')); } catch { console.error('先在这个文件夹运行：npm i playwright-core sharp'); process.exit(1); }
let sharp = null;
try { sharp = require('sharp'); } catch { console.warn('没有 sharp：图片按原样保存，文件会比较大'); }

// ---- arguments ----
const args = process.argv.slice(2);
const opt = { limit: 30, max: Infinity, split: 100, delay: 10, skip: [], out: `library-${new Date().toISOString().slice(0, 10)}.json` };
const urls = [];
for (let i = 0; i < args.length; i++) {
  if (args[i] === '--limit') opt.limit = Math.max(1, parseInt(args[++i], 10) || 30);
  else if (args[i] === '--max') opt.max = Math.max(1, parseInt(args[++i], 10) || Infinity);
  else if (args[i] === '--split') opt.split = Math.max(10, parseInt(args[++i], 10) || 100);
  else if (args[i] === '--delay') opt.delay = Math.max(10, parseFloat(args[++i]) || 10);
  else if (args[i] === '--skip') opt.skip.push(args[++i]);
  else if (args[i] === '--out') opt.out = args[++i];
  else urls.push(args[i]);
}
if (!urls.length) { console.error('用法：node collect.cjs [--limit 30] [--max 3000] [--split 100] [--skip 旧文件.json] [--out file.json] URL [URL ...]'); process.exit(1); }

// Same idea as LibraryGame::keyFor on the server: letters and digits only, no accents, lower case.
const keyFor = (title) => String(title || '').replace(/[™®©]/g, '').normalize('NFKD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^\p{L}\p{N}]+/gu, '');
const known = new Set();
for (const file of opt.skip) {
  try {
    let text = fs.readFileSync(file);
    if (file.endsWith('.gz')) text = require('zlib').gunzipSync(text);
    text = text.toString('utf8');
    const titles = file.endsWith('.txt') ? text.split(/\r?\n/) : (JSON.parse(text).games || []).map((g) => g.title);
    titles.forEach((t) => keyFor(t) && known.add(keyFor(t)));
    console.log(`跳过名单：${file}（累计 ${known.size} 款）`);
  } catch (e) { console.warn('读不到跳过名单：', file, e.message); }
}

const BASE = 'https://www.gambl.com';
const FORBIDDEN = /^\/(?:[a-z]{2}\/)?(?:api|go|search)(?:\/|$)/;
const abs = (u) => new URL(u, BASE).toString();
const allowed = (u) => { const p = new URL(u, BASE); return p.hostname.endsWith('gambl.com') && !FORBIDDEN.test(p.pathname); };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const clean = (s) => String(s || '').replace(/[™®©]/g, '').replace(/\s+/g, ' ').trim();
const split = (s) => clean(s).split(/[,，、]/).map((x) => x.trim()).filter(Boolean);

// ---- progress: providers in a small JSON, games one per line (large runs hold thousands) ----
const stem = opt.out.replace(/\.json$/i, '');
const progressFile = stem + '.providers.json';
const gamesFile = stem + '.games.ndjson';
const state = { providers: fs.existsSync(progressFile) ? JSON.parse(fs.readFileSync(progressFile, 'utf8')) : {}, games: new Set() };
// The games file grows past 1 GB with pictures inlined: always read it line by line, never as one string.
async function* gameLines() {
  if (!fs.existsSync(gamesFile)) return;
  const rl = require('readline').createInterface({ input: fs.createReadStream(gamesFile, 'utf8'), crlfDelay: Infinity });
  for await (const line of rl) if (line.trim()) yield line;
}
async function loadProgress() {
  for await (const line of gameLines()) {
    try { const g = JSON.parse(line); state.games.add(g._href); known.add(keyFor(g.title)); } catch {}
  }
}
const save = () => fs.writeFileSync(progressFile, JSON.stringify(state.providers));
const keep = (href, g) => { fs.appendFileSync(gamesFile, JSON.stringify({ _href: href, ...g }) + '\n'); state.games.add(href); known.add(keyFor(g.title)); };

let lastLoad = 0;
async function open(page, url) {
  if (!allowed(url)) throw new Error('robots.txt 不允许：' + url);
  const wait = lastLoad + opt.delay * 1000 - Date.now();
  if (wait > 0) await sleep(wait);
  lastLoad = Date.now();
  await page.goto(abs(url), { waitUntil: 'domcontentloaded', timeout: 90000 });
  // A Cloudflare check: the person at the PC completes it in the window; we only wait.
  for (let i = 0; i < 60; i++) {
    const title = await page.title().catch(() => '');
    const blocked = /just a moment|请稍候|attention required|verify/i.test(title) || (await page.$('#challenge-form, #cf-challenge-running, iframe[src*="challenges.cloudflare.com"]'));
    if (!blocked) break;
    if (i === 0) console.log('  Cloudflare 验证页：请在打开的 Chrome 窗口里手动完成，脚本在等待…');
    await sleep(5000);
  }
  await page.waitForLoadState('load', { timeout: 30000 }).catch(() => {});
  // Lazy pictures fill data-src only when scrolled; the attributes are read directly, so a short pause is enough.
  await sleep(800);
}

async function picture(context, url, kind) {
  if (!url) return '';
  try {
    const res = await context.request.get(abs(url), { timeout: 60000 });
    if (!res.ok()) return '';
    let buf = await res.body();
    let type = (res.headers()['content-type'] || '').split(';')[0] || 'image/jpeg';
    if (sharp && (kind === 'shot' || buf.length > 500 * 1024)) {
      const width = kind === 'shot' ? 1280 : 800;
      buf = await sharp(buf).resize({ width, withoutEnlargement: true }).flatten({ background: '#111111' }).jpeg({ quality: 82 }).toBuffer();
      type = 'image/jpeg';
    }
    if (!/^image\/(jpe?g|png|webp|gif|avif)$/.test(type)) return '';
    return `data:${type};base64,${buf.toString('base64')}`;
  } catch (e) {
    console.warn('  图片下载失败：', url, e.message);
    return '';
  }
}

// Game cards of a list page, in page order: link, title, retina cover.
// Provider pages use .card blocks, list pages .single__card-item ones; both carry data-type="Game".
const cards = (page) => page.$$eval('[data-type="Game"]', (els) => els.map((el) => {
  const a = el.querySelector('a[href*="/games/"]');
  const img = el.querySelector('img');
  const retina = ((img && (img.getAttribute('data-srcset') || img.getAttribute('srcset'))) || '').split(',').map((s) => s.trim().split(/\s+/)).find((p) => p[1] === '2x');
  return {
    href: a ? a.getAttribute('href') : null,
    title: (el.querySelector('.card__title, .single__card-link') || {}).textContent || (img && img.alt) || '',
    cover: retina ? retina[0] : img ? img.getAttribute('data-src') || img.getAttribute('src') : '',
  };
}).filter((c) => c.href).filter((c, i, all) => all.findIndex((x) => x.href === c.href) === i));

// The "label → value" rows of a detail page (game or provider).
const props = (page) => page.$$eval('[data-mob-title]', (els) => Object.fromEntries(els.map((el) => [el.getAttribute('data-mob-title').trim(), el.textContent.replace(/\s+/g, ' ').trim()])));

async function provider(page, context, slug) {
  if (state.providers[slug]) return state.providers[slug];
  await open(page, `/zh/soft/${slug}`);
  const p = await props(page);
  const head = await page.evaluate(() => {
    const h1 = document.querySelector('h1');
    const logo = document.querySelector('.single__logo img');
    const set = logo ? (logo.getAttribute('srcset') || '').split(',').map((s) => s.trim().split(/\s+/)).find((x) => x[1] === '2x') : null;
    const count = (document.querySelector('.single__header .card__caption') || {}).textContent || '';
    // Type lists: the "查看全部" link of each section (count in its heading), or the "by type" sidebar.
    const types = [
      ...[...document.querySelectorAll('.card-list__header')].map((h) => ({ href: (h.querySelector('a[href*="/soft/"]') || { getAttribute: () => '' }).getAttribute('href'), count: parseInt((h.querySelector('.color-grey3') || {}).textContent, 10) || 0 })),
      ...[...document.querySelectorAll('.countries__item a[href*="/soft/"]')].map((a) => ({ href: a.getAttribute('href'), count: parseInt((a.parentElement.querySelector('.countries__count') || {}).textContent, 10) || 0 })),
    ].filter((t, i, all) => t.href && all.findIndex((x) => x.href === t.href) === i);
    return { name: h1 ? h1.textContent : '', logo: set ? set[0] : logo ? logo.getAttribute('src') : '', count, types };
  });
  const record = {
    name: clean(head.name) || slug,
    slug,
    games: parseInt((head.count.match(/\d+/) || [''])[0], 10) || '',
    founded: clean(p['成立年份'] || ''),
    website: clean(p['网站'] || ''),
    owner: clean(p['所有者'] || ''),
    logo: await picture(context, head.logo, 'logo'),
    types: head.types.filter((t) => new RegExp(`/soft/${slug}/[^/]+$`).test(t.href)).sort((a, b) => b.count - a.count).map((t) => t.href),
  };
  state.providers[slug] = record;
  save();
  return record;
}

async function game(page, context, card) {
  await open(page, card.href);
  const p = await props(page);
  const extra = await page.evaluate(() => ({
    h1: (document.querySelector('h1') || {}).textContent || '',
    description: [...document.querySelectorAll('.single__more-article p')].map((x) => x.textContent.trim()).filter(Boolean).join('\n'),
    shots: [...document.querySelectorAll('#screenshots a.single__screenshot-wrp')].map((a) => a.getAttribute('href')).filter(Boolean).slice(0, 2),
    og: (document.querySelector('meta[property="og:image"]') || {}).content || '',
  }));
  const shots = [];
  for (const s of extra.shots) { const d = await picture(context, s, 'shot'); if (d) shots.push(d); }
  return {
    title: clean(card.title) || clean(extra.h1.split(' - ')[0]),
    provider: clean(p['软件提供商'] || ''),
    type: clean(p['类型'] || ''),
    themes: split(p['主题']),
    features: split(p['功能']),
    reels: clean(p['转轴'] || p['卷轴'] || ''),
    rows: clean(p['行数'] || ''),
    lines: clean(p['线数'] || ''),
    rtp: clean(p['RTP'] || ''),
    release_year: clean(p['开业年份'] || p['发行年份'] || ''),
    plays: clean(p['游戏次数'] || ''),
    description: clean(extra.description),
    cover: await picture(context, card.cover || extra.og, 'cover'),
    screenshots: shots,
  };
}

(async () => {
  await loadProgress();
  const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'gambl-'));
  const context = await chromium.launchPersistentContext(profile, { channel: 'chrome', headless: false, viewport: { width: 1366, height: 900 }, locale: 'zh-CN' });
  const page = context.pages()[0] || (await context.newPage());
  const failed = [];
  let added = 0;
  try {
    // /zh/soft expands into every provider, in the site's own order.
    const targets = [];
    for (const url of urls) {
      if (/\/soft\/?$/.test(new URL(url, BASE).pathname)) {
        await open(page, '/zh/soft');
        const slugs = await page.$$eval('a[href*="/soft/"]', (as) => as.map((a) => (a.getAttribute('href').match(/\/soft\/([^/?#]+)\/?$/) || [])[1]).filter(Boolean));
        [...new Set(slugs)].forEach((slug) => targets.push(`/zh/soft/${slug}`));
      } else targets.push(url);
    }
    const seenLists = new Set();
    for (const url of targets) {
      if (added >= opt.max) break;
      const m = new URL(url, BASE).pathname.match(/\/soft\/([^/]+)(?:\/([^/]+))?\/?$/);
      if (!m) { console.warn('跳过（不是 /soft、/soft/厂商 或 /soft/厂商/类型 页面）：', url); continue; }
      const slug = m[1];
      let prov;
      try { prov = await provider(page, context, slug); } catch (e) { failed.push(url); console.warn('厂商页失败：', url, e.message); continue; }
      const lists = (m[2] ? [`/zh/soft/${slug}/${m[2]}`] : prov.types.length ? prov.types : [`/zh/soft/${slug}`]).filter((l) => !seenLists.has(l));
      console.log(`${prov.name}：从 ${lists.join(', ') || '（已采过的列表）'} 取前 ${opt.limit} 款新游戏`);
      const picked = [];
      for (const list of lists) {
        if (picked.length >= opt.limit) break;
        seenLists.add(list);
        try { await open(page, list); } catch (e) { failed.push(list); continue; }
        for (const c of await cards(page)) {
          if (picked.length >= opt.limit) break;
          // Already collected (this run, an earlier run or a --skip file): not even opened.
          if (state.games.has(c.href) || known.has(keyFor(c.title)) || picked.some((x) => x.href === c.href)) continue;
          picked.push(c);
        }
      }
      let n = 0;
      for (const card of picked) {
        if (added >= opt.max) break;
        n++;
        try {
          const g = await game(page, context, card);
          if (!g.provider) g.provider = prov.name;
          keep(card.href, g);
          added++;
          console.log(`  [${n}/${picked.length}] 共 ${state.games.size}  ${g.title}  RTP ${g.rtp || '-'}  截图 ${g.screenshots.length}`);
        } catch (e) {
          failed.push(card.href);
          console.warn(`  [${n}/${picked.length}] 失败：${card.href}  ${e.message}`);
        }
      }
    }
  } finally {
    await context.close().catch(() => {});
    fs.rmSync(profile, { recursive: true, force: true });
  }

  // Output in parts of --split games, each with the providers of its games.
  const providers = Object.values(state.providers).map(({ types, ...p }) => p);
  let part = 0;
  let total = 0;
  const files = [];
  const write = (games) => {
    const names = new Set(games.map((g) => g.provider));
    const file = `${stem}-${String(++part).padStart(3, '0')}.json`;
    fs.writeFileSync(file, JSON.stringify({ source: 'gambl.com', providers: providers.filter((p) => names.has(p.name)), games }));
    files.push(`${path.basename(file)}（${games.length} 款，${(fs.statSync(file).size / 1048576).toFixed(1)} MB）`);
    total += games.length;
  };
  let batch = [];
  for await (const line of gameLines()) {
    try { const { _href, ...g } = JSON.parse(line); batch.push(g); } catch { continue; }
    if (batch.length >= opt.split) { write(batch); batch = []; }
  }
  if (batch.length) write(batch);
  console.log(`\n完成：本次新采 ${added} 款，累计 ${total} 款，厂商 ${providers.length} 家，分成 ${files.length} 个文件：\n  ${files.join('\n  ')}`);
  if (failed.length) console.log('失败的页面（再运行一次同样的命令会重试）：\n' + failed.join('\n'));
  console.log('导入：后台 游戏库 › 上传 JSON 导入（逐个文件），或服务器上 php artisan games:import 文件名');
})().catch((e) => { console.error(e); process.exit(1); });
