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
 *   node collect.cjs [--limit 30] [--out library-new.json] [--delay 10] URL [URL ...]
 *
 * Each URL is a gambl.com list page:
 *   /zh/soft/{provider}/{type}   e.g. /zh/soft/pragmatic-play/slots, /zh/soft/ka-gaming/roulettes
 *                                → the first --limit games of that list, in the site's default (popularity) order
 *   /zh/soft/{provider}          e.g. /zh/soft/jdb-gaming
 *                                → the first --limit games over that provider's type lists, biggest list first
 *
 * Output (same shape as library.json): { source, providers: [{name, slug, games, founded, website, owner, logo}],
 *   games: [{title, provider, type, themes, features, reels, rows, lines, rtp, release_year, plays, description,
 *   cover, screenshots}] } with pictures embedded as data URIs. Screenshots are re-encoded to JPEG q82, at most
 *   1280 px wide; covers and logos over 500 KB get the same treatment at 800 px, so the file stays importable.
 *
 * Resume-safe: progress is written to {out}.progress.json after every game; run the same command again after an
 * interruption and finished games are skipped.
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
const opt = { limit: 30, delay: 10, out: `library-${new Date().toISOString().slice(0, 10)}.json` };
const urls = [];
for (let i = 0; i < args.length; i++) {
  if (args[i] === '--limit') opt.limit = Math.max(1, parseInt(args[++i], 10) || 30);
  else if (args[i] === '--delay') opt.delay = Math.max(10, parseFloat(args[++i]) || 10);
  else if (args[i] === '--out') opt.out = args[++i];
  else urls.push(args[i]);
}
if (!urls.length) { console.error('用法：node collect.cjs [--limit 30] [--out file.json] URL [URL ...]'); process.exit(1); }

const BASE = 'https://www.gambl.com';
const FORBIDDEN = /^\/(?:[a-z]{2}\/)?(?:api|go|search)(?:\/|$)/;
const abs = (u) => new URL(u, BASE).toString();
const allowed = (u) => { const p = new URL(u, BASE); return p.hostname.endsWith('gambl.com') && !FORBIDDEN.test(p.pathname); };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const clean = (s) => String(s || '').replace(/[™®©]/g, '').replace(/\s+/g, ' ').trim();
const split = (s) => clean(s).split(/[,，、]/).map((x) => x.trim()).filter(Boolean);

// ---- progress ----
const progressFile = opt.out + '.progress.json';
const state = fs.existsSync(progressFile) ? JSON.parse(fs.readFileSync(progressFile, 'utf8')) : { providers: {}, games: {} };
const save = () => fs.writeFileSync(progressFile, JSON.stringify(state));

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
  const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'gambl-'));
  const context = await chromium.launchPersistentContext(profile, { channel: 'chrome', headless: false, viewport: { width: 1366, height: 900 }, locale: 'zh-CN' });
  const page = context.pages()[0] || (await context.newPage());
  const failed = [];
  try {
    for (const url of urls) {
      const m = new URL(url, BASE).pathname.match(/\/soft\/([^/]+)(?:\/([^/]+))?\/?$/);
      if (!m) { console.warn('跳过（不是 /soft/厂商 或 /soft/厂商/类型 页面）：', url); continue; }
      const slug = m[1];
      const prov = await provider(page, context, slug);
      const lists = m[2] ? [`/zh/soft/${slug}/${m[2]}`] : prov.types.length ? prov.types : [`/zh/soft/${slug}`];
      console.log(`${prov.name}：从 ${lists.join(', ')} 取前 ${opt.limit} 款`);
      const picked = [];
      for (const list of lists) {
        if (picked.length >= opt.limit) break;
        await open(page, list);
        for (const c of await cards(page)) {
          if (picked.length >= opt.limit) break;
          if (!picked.some((x) => x.href === c.href)) picked.push(c);
        }
      }
      let n = 0;
      for (const card of picked) {
        n++;
        if (state.games[card.href]) { console.log(`  [${n}/${picked.length}] 已有，跳过：${card.title.trim()}`); continue; }
        try {
          const g = await game(page, context, card);
          if (!g.provider) g.provider = prov.name;
          state.games[card.href] = g;
          save();
          console.log(`  [${n}/${picked.length}] ${g.title}  RTP ${g.rtp || '-'}  截图 ${g.screenshots.length}`);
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
  const providers = Object.values(state.providers).map(({ types, ...p }) => p);
  const games = Object.values(state.games);
  fs.writeFileSync(opt.out, JSON.stringify({ source: 'gambl.com', providers, games }));
  const mb = (fs.statSync(opt.out).size / 1048576).toFixed(1);
  console.log(`\n完成：${opt.out}（${mb} MB），厂商 ${providers.length} 家，游戏 ${games.length} 款，有 RTP ${games.filter((g) => g.rtp).length}，有封面 ${games.filter((g) => g.cover).length}，有截图 ${games.filter((g) => g.screenshots.length).length}`);
  if (failed.length) console.log('失败的页面（再运行一次同样的命令会重试）：\n' + failed.join('\n'));
  console.log('导入：后台 游戏库 › 上传 JSON 导入，或服务器上 php artisan games:import ' + path.basename(opt.out));
})().catch((e) => { console.error(e); process.exit(1); });
