// Footer contrast sweep: all theme CSS + footer markup, random palettes x footer variants x the frames that allow them x skins x styles.
// Usage: node tests/Contrast/footer-audit.cjs [count] [seed] [width]  -> JSON list of footer texts under 4.5:1 (3:1 large), [] when all pass.
const { chromium } = require('playwright');
const fs = require('fs'), path = require('path');
const T = path.join(__dirname, '../../resources/theme');
const data = JSON.parse(require('child_process').execFileSync('php', [path.join(__dirname, 'palettes.php'), process.argv[2] || '300', process.argv[3] || '1']).toString());

let css = fs.readFileSync(T + '/critical.css', 'utf8') + fs.readFileSync(T + '/base.css', 'utf8');
for (const d of ['variants', 'frames', 'skins']) for (const f of fs.readdirSync(T + '/' + d)) css += '\n' + fs.readFileSync(`${T}/${d}/${f}`, 'utf8');
const frames = ['', ...fs.readdirSync(T + '/frames').map(f => f.replace('.css', ''))];
const skins = ['classic','bold','editorial','lobby','panels','neon','luxe','vegas','dragon','candy','olympus','cyber','velvet','arcade','aztec','aurora'];
const footers = [['columns'],['simple'],['centered'],['dark'],['columns','neon'],['dark','gold'],['columns','slab'],['centered','badges']];
const html = v => `<footer class="footer footer--${v[0]}${v[1] ? ' footer--' + v[1] : ''}"><div class="container"><div class="footer__cols" style="--fg:3"><div><span class="footer__brand">Brand</span><p>Tagline text here</p><a class="btn" href="#">Play now</a></div>
<details class="footer__group" open><summary class="footer__title">Pages</summary><ul><li><a href="#">Games</a></li><li><a href="#">News</a></li></ul></details>
<details class="footer__group" open><summary class="footer__title">Legal</summary><ul><li><a href="#">Terms</a></li><li><a href="#">Privacy</a></li></ul></details></div>
<p class="footer__notice">18+ only, play responsibly.</p><p class="footer__legal">© 2026 Brand. All rights reserved.</p></div></footer>`;
(async () => {
  const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: +(process.argv[4] || 1280), height: 900 } });
  await p.setContent(`<html><head><style>${css}</style><style id=v></style></head><body><main></main><div id=f></div></body></html>`);
  const res = await p.evaluate(({ pals, fmap, frames, skins, footers, htmls }) => {
    const hex = () => '#' + Math.floor(Math.random() * 0xffffff).toString(16).padStart(6, '0');
    const rgb = h => [1, 3, 5].map(i => parseInt(h.substr(i, 2), 16));
    const L = c => { const f = v => { v /= 255; return v <= .03928 ? v / 12.92 : Math.pow((v + .055) / 1.055, 2.4); }; return .2126 * f(c[0]) + .7152 * f(c[1]) + .0722 * f(c[2]); };
    const C = (a, b) => { const x = L(a), y = L(b); return (Math.max(x, y) + .05) / (Math.min(x, y) + .05); };
    const on = h => C([255,255,255], rgb(h)) >= C([17,17,17], rgb(h)) ? '#ffffff' : '#111111';
    const parse = c => { const s = c.match(/color\(srgb ([^)]+)\)/); if (s) { const q = s[1].split(/[ \/]+/).filter(Boolean).map(Number); return [q[0]*255,q[1]*255,q[2]*255,q[3]===undefined?1:q[3]]; } const m = c.match(/rgba?\(([^)]+)\)/); if (!m) return null; const q = m[1].split(/[ ,\/]+/).filter(Boolean).map(Number); return [q[0],q[1],q[2],q[3]===undefined?1:q[3]]; };
    const blend = (t, b) => [0,1,2].map(i => t[i]*t[3] + b[i]*(1-t[3])).concat(1);
    const stopsOf = cs => { const m = cs.backgroundImage.match(/(rgba?\([^)]*\)|color\(srgb[^)]*\))/g) || []; let all = m.map(parse).filter(x => x && x[3] > .5); if (all.length >= 3) all = all.slice(1, -1); return all; };
    const bgOf = el => { const ls = []; for (let e = el; e; e = e.parentElement) { const cs = getComputedStyle(e); let c = parse(cs.backgroundColor); if (cs.backgroundImage.includes('gradient') && !/^(BODY|HTML)$/.test(e.tagName)) { const st = stopsOf(cs); if (st.length) { if (!c || c[3] < .99) { ls.push(st); break; } } } if (c && c[3] > 0) { ls.push([c]); if (c[3] >= .99) break; } } let bgs = [[255,255,255,1]]; for (let i = ls.length - 1; i >= 0; i--) bgs = ls[i].flatMap(l => bgs.map(b => blend(l, b))); return bgs; };
    const op = el => { let o = 1; for (let e = el; e; e = e.parentElement) o *= +getComputedStyle(e).opacity; return o; };
    const pick = a => a[Math.floor(Math.random() * a.length)];
    const out = [];
    for (let n = 0; n < pals.length; n++) {
      const { sec, pri, acc, root } = pals[n];
      document.getElementById('v').textContent = root;
      for (const [vi, v] of footers.entries()) {
        const vn = v[v.length - 1]; const ok = Object.keys(fmap).filter(k => fmap[k].includes(vn)); const fr = Math.random() < .2 ? '' : pick(ok.length ? ok : ['']), sk = fr ? pick(['classic','luxe','vegas','dragon','candy','olympus','cyber','velvet','arcade','aztec','aurora']) : pick(skins);
        document.body.className = `st-background-${pick(['plain','glow','grid','dots','gradient'])} st-cards-${pick(['bordered','flat','elevated','glass'])} st-buttons-${pick(['solid','gradient','outline'])} st-headings-${pick(['normal','uppercase','accent'])} st-skin-${sk}${fr ? ' fr-' + fr : ''} pg-home`;
        document.getElementById('f').innerHTML = htmls[vi];
        for (const el of document.querySelectorAll('#f .footer__brand,#f p,#f summary,#f a')) {
          const cs = getComputedStyle(el); const fg = parse(cs.color); const bgs = bgOf(el); const o = op(el);
          let cr = 99, bg; for (const b of bgs) { const x = C(blend([fg[0], fg[1], fg[2], fg[3] * o], b), b); if (x < cr) { cr = x; bg = b; } }
          const large = parseFloat(cs.fontSize) >= 24 || (parseFloat(cs.fontSize) >= 18.6 && +cs.fontWeight >= 700);
          if (cr < (large ? 3 : 4.5)) out.push({ v: v.join('+'), body: document.body.className.replace(/st-(background|cards|headings)-\S+ /g,''), sec, pri, acc, el: el.className || el.tagName, cr: +cr.toFixed(2), fg: cs.color, o, bg: bg.map(Math.round).join(","), root: pals[n].root.match(/--c-(footer|deep|surface-muted|surface|text|muted)[a-z-]*:[^;]+/g).join(" ") });
        }
      }
    }
    return out;
  }, { pals: data.palettes, fmap: data.frames, frames, skins, footers, htmls: footers.map(html) }).catch(e => { throw e; });
  console.log(JSON.stringify(res));
  await b.close();
})();
