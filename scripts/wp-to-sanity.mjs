// Copies the WordPress blog into Sanity: topics, posts, images, SEO and FAQs.
// Run once, from C:\wellgen-site, after the Sanity setup steps:
//   npm run blog:import -- --limit 3     (try 3 posts first)
//   npm run blog:import                  (all posts)
// Options:
//   --limit N   only the N newest posts
//   --dry       read and convert, but don't write anything to Sanity
//   --force     also overwrite posts that are already in Sanity (this undoes edits made there!)
//
// Needs in .env: PUBLIC_SANITY_PROJECT_ID, PUBLIC_SANITY_DATASET, SANITY_WRITE_TOKEN

import fs from 'node:fs';
import path from 'node:path';
import { createClient } from '@sanity/client';
import { parseHTML } from 'linkedom';

// read .env (KEY=value lines) without extra packages
if (fs.existsSync('.env')) for (const line of fs.readFileSync('.env', 'utf8').split(/\r?\n/)) {
  const m = line.match(/^\s*([A-Z0-9_]+)\s*=\s*(.*?)\s*$/);
  if (m && !process.env[m[1]]) process.env[m[1]] = m[2].replace(/^["']|["']$/g, '');
}

const WP = 'https://wellgen-health.com';
const args = process.argv.slice(2);
const dry = args.includes('--dry');
const force = args.includes('--force');
const limit = args.includes('--limit') ? Number(args[args.indexOf('--limit') + 1]) : Infinity;

// ---------------------------------------------------------------- the 8 new topics
// wp: WordPress categories that move into this topic. words: used to sort "Uncategorized" posts by their title.
const TOPICS = [
  { slug: 'chronic-care', title: 'Chronic Care', order: 1, service: '/services/primary-preventive-care/chronic-care-management/',
    description: 'Living well with long-term conditions: blood pressure, heart and lung health, arthritis, pain and more.',
    wp: ['Chronic Disease Management', 'Pain Management'], words: /chronic|blood pressure|hypertension|heart|lung|copd|asthma|arthritis|pain|kidney|cholesterol/i },
  { slug: 'diabetes-hormones', title: 'Diabetes & Hormones', order: 2, service: '/services/primary-preventive-care/diabetes-and-endocrinology/',
    description: 'Diabetes, thyroid and hormone health, explained by our care team.',
    wp: ['Diabetes', 'Endocrine Health', 'Hormone Health'], words: /diabet|insulin|blood sugar|a1c|thyroid|hormone|testosterone|menopause|endocrin|hrt/i },
  { slug: 'weight-nutrition', title: 'Weight & Nutrition', order: 3, service: '/services/specialized-medical-services/weight-loss-management/',
    description: 'Healthy weight, nutrition and metabolism, without the fads.',
    wp: ['Weight Management'], words: /weight|obes|glp|semaglutide|tirzepatide|nutrition|diet|metabol/i },
  { slug: 'mental-health-sleep', title: 'Mental Health & Sleep', order: 4, service: '/services/primary-preventive-care/mental-health/',
    description: 'Stress, mood, anxiety and better sleep.',
    wp: ['Mental Health & Wellness', 'sleep health', 'Sleep Health'], words: /mental|anxiety|depress|stress|mood|sleep|insomnia|apnea|burnout/i },
  { slug: 'preventive-care', title: 'Preventive Care', order: 5, service: '/services/primary-preventive-care/',
    description: 'Screenings, check-ups, vaccines and catching problems early.',
    wp: ['Preventive Care & Screenings', 'Preventive Medicine', 'Symptom Education'], words: /prevent|screen|check-?up|physical|vaccin|immuniz|symptom|early/i },
  { slug: 'primary-care-telehealth', title: 'Primary Care & Telehealth', order: 6, service: '/services/specialized-medical-services/telemedicine/',
    description: 'Getting the most from your visits, in person or online.',
    wp: ['Primary Care Services', 'Process Explanation'], words: /telehealth|telemedicine|virtual|primary care|visit|appointment|doctor|physician|provider/i },
  { slug: 'wellness-lifestyle', title: 'Wellness & Lifestyle', order: 7, service: '',
    description: 'Everyday habits for a healthier life.',
    wp: ['Wellness & Lifestyle'], words: /./ },
  { slug: 'inside-wellgen', title: 'Inside WellGen', order: 8, service: '/company/about-us/',
    description: 'News from our clinics, our people and how we work as a team.',
    wp: ['Healthcare Leadership & Teamwork', 'Practice News & Community'], words: /leadership|team|staff|wellgen news|community/i },
];
// When a post has several WordPress categories, the more specific topic wins
const PRIORITY = ['diabetes-hormones', 'weight-nutrition', 'mental-health-sleep', 'chronic-care', 'preventive-care', 'primary-care-telehealth', 'inside-wellgen', 'wellness-lifestyle'];

// ---------------------------------------------------------------- helpers
const key = () => Math.random().toString(36).slice(2, 14);
const decode = (s = '') => parseHTML(`<p>${s}</p>`).document.querySelector('p').textContent;
const clean = (s = '') => s.replace(/\u00a0/g, ' ').replace(/\bWellgen\b/g, 'WellGen').replace(/[ \t\r\n]+/g, ' ');
const JUNK = /^(related resources|faq'?s|got any questions|everything you need to know about wellgen)/i;

function pickTopic(post, catNames) {
  const names = post.categories.map((id) => catNames[id]).filter(Boolean);
  const hits = TOPICS.filter((t) => t.wp.some((w) => names.some((n) => n.toLowerCase() === w.toLowerCase()))).map((t) => t.slug);
  if (hits.length) return PRIORITY.find((p) => hits.includes(p));
  const title = decode(post.title.rendered);
  return PRIORITY.find((p) => TOPICS.find((t) => t.slug === p).words.test(title)) || 'wellness-lifestyle';
}

// ---------------------------------------------------------------- HTML → Portable Text
const SKIP = new Set(['SCRIPT', 'STYLE', 'NOSCRIPT', 'SVG', 'BUTTON', 'FORM', 'NAV', 'IFRAME', 'H1', 'INPUT', 'SELECT', 'TEXTAREA']);
const SKIP_CLASS = /wg-tag-wrap|elementor-widget-button|elementor-button-wrapper|elementor-share|elementor-widget-html|elementskit-accordion|elementor-widget-divider|elementor-widget-spacer|elementor-widget-social|elementor-post-navigation/;
const INLINE = new Set(['#text', 'A', 'STRONG', 'B', 'EM', 'I', 'SPAN', 'BR', 'U', 'SUP', 'SUB', 'SMALL', 'MARK', 'CODE', 'ABBR']);

function inlineSpans(nodes, marks = [], markDefs = []) {
  const spans = [];
  for (const n of nodes) {
    if (n.nodeType === 3) { spans.push({ text: n.textContent, marks }); continue; }
    if (n.nodeType !== 1 || SKIP.has(n.tagName) || n.tagName === 'IMG') continue;
    const t = n.tagName;
    if (t === 'BR') { spans.push({ text: '\n', marks }); continue; }
    let m = marks;
    if (t === 'STRONG' || t === 'B') m = [...marks, 'strong'];
    else if (t === 'EM' || t === 'I') m = [...marks, 'em'];
    else if (t === 'A' && n.getAttribute('href')) {
      let href = n.getAttribute('href').trim();
      href = href.replace(/^https?:\/\/(www\.)?wellgen-health\.com(?=\/)/, '');
      if (href && !href.startsWith('#')) { const k = key(); markDefs.push({ _key: k, _type: 'link', href }); m = [...marks, k]; }
    }
    spans.push(...inlineSpans([...n.childNodes], m, markDefs));
  }
  return spans;
}

function makeBlock(nodes, style = 'normal', extra = {}) {
  const markDefs = [];
  let spans = inlineSpans(nodes, [], markDefs);
  // collapse whitespace, merge neighbours with the same marks
  spans = spans.map((s) => ({ ...s, text: s.text === '\n' ? '\n' : clean(s.text) }));
  const merged = [];
  for (const s of spans) {
    const last = merged[merged.length - 1];
    if (last && last.marks.join() === s.marks.join()) last.text += s.text; else merged.push({ ...s });
  }
  if (merged.length) { merged[0].text = merged[0].text.replace(/^\s+/, ''); merged[merged.length - 1].text = merged[merged.length - 1].text.replace(/\s+$/, ''); }
  const children = merged.filter((s) => s.text).map((s) => ({ _type: 'span', _key: key(), text: s.text.replace(/ ?\n ?/g, '\n'), marks: s.marks }));
  if (!children.map((c) => c.text).join('').trim()) return null;
  const used = new Set(children.flatMap((c) => c.marks));
  return { _type: 'block', _key: key(), style, markDefs: markDefs.filter((d) => used.has(d._key)), children, ...extra };
}

/** Converts article HTML; image elements become placeholders that are uploaded afterwards */
function htmlToBlocks(html) {
  const { document } = parseHTML(`<!doctype html><html><body><div id="root">${html}</div></body></html>`);
  const out = [];
  let stop = false;
  const textOf = (n) => clean(n.textContent).trim();

  function list(el, level) {
    const type = el.tagName === 'OL' ? 'number' : 'bullet';
    for (const li of el.children) {
      if (li.tagName !== 'LI') continue;
      const own = [...li.childNodes].filter((c) => !(c.nodeType === 1 && (c.tagName === 'UL' || c.tagName === 'OL')));
      const b = makeBlock(own, 'normal', { listItem: type, level });
      if (b) out.push(b);
      for (const sub of li.children) if (sub.tagName === 'UL' || sub.tagName === 'OL') list(sub, level + 1);
    }
  }

  function walk(el) {
    let run = [];
    const flush = () => { if (run.length) { const b = makeBlock(run); if (b && !JUNK.test(textOf({ textContent: b.children.map((c) => c.text).join('') }))) out.push(b); run = []; } };
    for (const n of [...el.childNodes]) {
      if (stop) return;
      if (n.nodeType === 3) { if (n.textContent.trim()) run.push(n); continue; }
      if (n.nodeType !== 1) continue;
      const t = n.tagName;
      if (SKIP.has(t) || SKIP_CLASS.test(n.getAttribute('class') || '')) { flush(); continue; }
      if (INLINE.has(t) && !n.querySelector('p,div,ul,ol,h2,h3,h4,img,figure,table')) { run.push(n); continue; }
      flush();
      if (/^H[2-6]$/.test(t)) {
        const text = textOf(n);
        if (JUNK.test(text)) { stop = true; return; }
        const b = makeBlock([...n.childNodes], t === 'H2' ? 'h2' : t === 'H3' ? 'h3' : 'h4');
        if (b) { b.markDefs = []; b.children.forEach((c) => (c.marks = c.marks.filter((m) => m === 'em'))); out.push(b); }
      } else if (t === 'P') {
        if (JUNK.test(textOf(n))) continue;
        const imgs = [...n.querySelectorAll('img')];
        const b = makeBlock([...n.childNodes]);
        if (b) out.push(b);
        imgs.forEach((img) => out.push({ _placeholderImg: img.getAttribute('data-lazy-src') || img.getAttribute('src'), alt: img.getAttribute('alt') || '' }));
      } else if (t === 'UL' || t === 'OL') list(n, 1);
      else if (t === 'BLOCKQUOTE') { const b = makeBlock([...n.childNodes], 'blockquote'); if (b) out.push(b); }
      else if (t === 'IMG') out.push({ _placeholderImg: n.getAttribute('data-lazy-src') || n.getAttribute('src'), alt: n.getAttribute('alt') || '' });
      else if (t === 'TABLE') {
        for (const tr of n.querySelectorAll('tr')) {
          const cells = [...tr.children].map((c) => textOf(c)).filter(Boolean);
          if (cells.length) out.push({ _type: 'block', _key: key(), style: 'normal', markDefs: [], children: [{ _type: 'span', _key: key(), text: cells.join(' — '), marks: [] }] });
        }
      } else walk(n);
    }
    flush();
  }
  walk(document.getElementById('root'));
  // drop tiny decorative images (icons) and data: placeholders
  return out.filter((b) => !b._placeholderImg || (/wp-content\/uploads/.test(b._placeholderImg) && !/icon|logo|-\d{2}x\d{2}\./i.test(b._placeholderImg)));
}

function faqsFrom(html) {
  const { document } = parseHTML(`<!doctype html><html><body>${html}</body></html>`);
  return [...document.querySelectorAll('.elementskit-card, .e-n-accordion-item, details')].map((it) => ({
    _type: 'faq', _key: key(),
    q: clean(it.querySelector('.elementskit-btn-link, summary, .e-n-accordion-item-title')?.textContent || '').trim(),
    a: clean(it.querySelector('.elementskit-card-body, [role=region]')?.textContent || '').trim(),
  })).filter((f) => f.q && f.a);
}

// ---------------------------------------------------------------- run
async function getJSON(url) {
  const res = await fetch(url, { headers: { 'User-Agent': 'Mozilla/5.0 (WellGen blog import)' } });
  if (!res.ok) throw new Error(`${url} → ${res.status}`);
  return { data: await res.json(), pages: Number(res.headers.get('x-wp-totalpages') || 1) };
}

async function main() {
  const projectId = process.env.PUBLIC_SANITY_PROJECT_ID, dataset = process.env.PUBLIC_SANITY_DATASET || 'production', token = process.env.SANITY_WRITE_TOKEN;
  if (!dry && (!projectId || !token)) {
    console.log('Missing PUBLIC_SANITY_PROJECT_ID or SANITY_WRITE_TOKEN in .env. See the setup steps.');
    process.exit(1);
  }
  const sanity = dry ? null : createClient({ projectId, dataset, token, apiVersion: '2025-02-19', useCdn: false });

  console.log('Reading WordPress categories and posts…');
  const cats = (await getJSON(`${WP}/wp-json/wp/v2/categories?per_page=100&_fields=id,name`)).data;
  const catNames = Object.fromEntries(cats.map((c) => [c.id, decode(c.name)]));
  let posts = [], page = 1, pages = 1;
  do {
    const r = await getJSON(`${WP}/wp-json/wp/v2/posts?per_page=50&page=${page}&_embed=wp:featuredmedia`);
    posts.push(...r.data); pages = r.pages; page++;
  } while (page <= pages && posts.length < limit);
  posts = posts.slice(0, limit);
  console.log(`Found ${posts.length} posts.`);

  // topics
  if (!dry) {
    const tx = sanity.transaction();
    for (const t of TOPICS) tx.createOrReplace({ _id: `topic-${t.slug}`, _type: 'category', title: t.title, slug: { _type: 'slug', current: t.slug }, description: t.description, service: t.service || undefined, order: t.order });
    await tx.commit();
    console.log(`Created ${TOPICS.length} topics.`);
  }
  const existing = dry ? [] : await sanity.fetch('*[_type == "post" && defined(wpId)]._id');

  // images: each WordPress image is uploaded once (remembered in scripts/.sanity-images.json)
  const cacheFile = path.join('scripts', '.sanity-images.json');
  const cache = fs.existsSync(cacheFile) ? JSON.parse(fs.readFileSync(cacheFile, 'utf8')) : {};
  async function upload(url) {
    if (!url || dry) return null;
    const full = url.replace(/-\d+x\d+(?=\.[a-z]+$)/i, ''); // the original size, not a thumbnail
    if (cache[full]) return cache[full];
    for (const u of [full, url]) {
      try {
        const res = await fetch(u.startsWith('http') ? u : WP + u);
        if (!res.ok) continue;
        const asset = await sanity.assets.upload('image', Buffer.from(await res.arrayBuffer()), { filename: decodeURIComponent(u.split('/').pop()) });
        cache[full] = asset._id;
        fs.writeFileSync(cacheFile, JSON.stringify(cache, null, 1));
        return asset._id;
      } catch { /* try the next size */ }
    }
    return null;
  }

  const counts = Object.fromEntries(TOPICS.map((t) => [t.slug, 0]));
  let done = 0, skipped = 0, images = 0;
  for (const p of posts) {
    const id = `wp-post-${p.id}`;
    const topic = pickTopic(p, catNames);
    counts[topic]++;
    if (existing.includes(id) && !force) { skipped++; continue; }

    const blocks = htmlToBlocks(p.content.rendered);
    const body = [];
    for (const b of blocks) {
      if (!b._placeholderImg) { body.push(b); continue; }
      const ref = await upload(b._placeholderImg);
      if (ref) { body.push({ _type: 'image', _key: key(), asset: { _type: 'reference', _ref: ref }, alt: b.alt }); images++; }
    }
    const media = p._embedded?.['wp:featuredmedia']?.[0];
    const mainRef = media?.source_url ? await upload(media.source_url) : null;
    const seo = p.aioseo_head_json || {};
    const seoTitle = clean(decode(seo.title || '')).replace(/\s*[|–-]\s*(wellgen[- ]health|wellgen)\s*$/i, '').trim();
    const keywords = (typeof seo.keywords === 'string' ? seo.keywords.split(',') : Array.isArray(seo.keywords) ? seo.keywords : []).map((k) => k.trim()).filter(Boolean);
    const excerpt = clean(decode((p.excerpt?.rendered || '').replace(/<[^>]+>/g, ' '))).replace(/\s*\[…\]|\s*\[&hellip;\]/g, '…').trim();

    const doc = {
      _id: id, _type: 'post', wpId: p.id,
      title: clean(decode(p.title.rendered)).trim(),
      slug: { _type: 'slug', current: p.slug },
      publishedAt: new Date(`${p.date_gmt}Z`).toISOString(),
      category: { _type: 'reference', _ref: `topic-${topic}` },
      excerpt: (excerpt || clean(decode(seo.description || ''))).slice(0, 240) || undefined,
      mainImage: mainRef ? { _type: 'image', asset: { _type: 'reference', _ref: mainRef }, alt: media.alt_text || '' } : undefined,
      body,
      faqs: faqsFrom(p.content.rendered),
      seo: { title: seoTitle && seoTitle.length <= 70 ? seoTitle : undefined, description: clean(decode(seo.description || '')).trim() || undefined, focusKeyword: keywords[0], keywords: keywords.slice(1, 10) },
    };
    if (dry) console.log(`  ${doc.title.slice(0, 60)}  →  ${topic}  (${body.length} blocks, ${blocks.filter((b) => b._placeholderImg).length} images, ${doc.faqs.length} FAQs)`);
    else { await sanity.createOrReplace(doc); console.log(`  ✓ ${doc.title.slice(0, 70)}  →  ${topic}`); }
    done++;
  }

  console.log(`\nDone: ${done} posts ${dry ? 'converted (dry run, nothing saved)' : 'saved to Sanity'}, ${skipped} already there (kept), ${images} images in articles.`);
  console.log('Posts per topic: ' + Object.entries(counts).map(([k, v]) => `${k} ${v}`).join(', '));
  if (skipped) console.log('Posts already in Sanity were left alone so edits there are safe. Add --force to overwrite them.');
}

export { htmlToBlocks, faqsFrom, pickTopic, TOPICS };
if (process.argv[1]?.endsWith('wp-to-sanity.mjs')) main().catch((e) => { console.error(e.message || e); process.exit(1); });
