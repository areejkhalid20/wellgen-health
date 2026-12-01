// Blog posts and topics, read from Sanity when the site is built.
// Needs PUBLIC_SANITY_PROJECT_ID in the .env file. Without it the blog pages still build, just empty.
import { createClient, type SanityClient } from '@sanity/client';
import { createImageUrlBuilder } from '@sanity/image-url';
import { toHTML, uriLooksSafe } from '@portabletext/to-html';

const projectId = import.meta.env.PUBLIC_SANITY_PROJECT_ID as string | undefined;
const dataset = (import.meta.env.PUBLIC_SANITY_DATASET as string | undefined) || 'production';
export const sanityReady = Boolean(projectId);

const client: SanityClient | null = sanityReady
  ? createClient({ projectId, dataset, apiVersion: '2025-02-19', useCdn: false, perspective: 'published' })
  : null;
const builder = sanityReady ? createImageUrlBuilder({ projectId: projectId!, dataset }) : null;

export type SanityImage = { asset?: { _ref?: string; _id?: string; metadata?: { dimensions?: { width: number; height: number }; lqip?: string } }; alt?: string; caption?: string; hotspot?: unknown; crop?: unknown };
export type Topic = { title: string; slug: string; description?: string; service?: string; order?: number; count?: number };
export type QA = { q: string; a: string };
export type Post = {
  _id: string;
  title: string;
  slug: string;
  publishedAt: string;
  excerpt?: string;
  category?: Topic;
  mainImage?: SanityImage;
  body?: any[];
  faqs?: QA[];
  seo?: { title?: string; description?: string; focusKeyword?: string; keywords?: string[] };
};

const postFields = `_id, title, "slug": slug.current, publishedAt, excerpt,
  "category": category->{ title, "slug": slug.current, description, service },
  mainImage{ ..., asset->{ _id, metadata { dimensions, lqip } } }`;

// Built once per build and shared by every page
let postsPromise: Promise<Post[]> | null = null;
let topicsPromise: Promise<Topic[]> | null = null;

// For testing the pages without Sanity: BLOG_FIXTURE=path/to/posts.json npm run dev
const fixture = import.meta.env.BLOG_FIXTURE as string | undefined;
const fromFixture = async () => (fixture ? JSON.parse((await import('node:fs')).readFileSync(fixture, 'utf8')) : null) as { posts: Post[]; topics: Topic[] } | null;

/** Every published post, newest first (posts with a future publish date are left out until then) */
export function getPosts(): Promise<Post[]> {
  if (fixture) return fromFixture().then((f) => f!.posts);
  if (!client) return Promise.resolve([]);
  postsPromise ??= client.fetch<Post[]>(
    `*[_type == "post" && defined(slug.current) && publishedAt <= now()] | order(publishedAt desc) {
      ${postFields}, body[]{ ..., _type == "image" => { ..., asset->{ _id, metadata { dimensions } } } }, faqs, seo
    }`,
  );
  return postsPromise;
}

/** Topics that have at least one published post, in their set order */
export function getTopics(): Promise<Topic[]> {
  if (fixture) return fromFixture().then((f) => f!.topics);
  if (!client) return Promise.resolve([]);
  topicsPromise ??= client.fetch<Topic[]>(
    `*[_type == "category"] | order(order asc, title asc) {
      title, "slug": slug.current, description, service, order,
      "count": count(*[_type == "post" && references(^._id) && publishedAt <= now()])
    }[count > 0]`,
  );
  return topicsPromise;
}

export const postUrl = (p: { slug: string }) => `/blog/${p.slug}/`;
export const topicUrl = (t: { slug: string }) => `/blog/category/${t.slug}/`;
export const postDate = (iso: string) => new Date(iso).toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' });

/** Image address on Sanity's image CDN, resized and in a modern format */
export function imageUrl(img: SanityImage | undefined, width: number, height?: number) {
  if (!builder || !img?.asset) return '';
  let b = builder.image(img as any).width(width).auto('format').quality(78);
  if (height) b = b.height(height).fit('crop');
  return b.url();
}
export function imageSrcset(img: SanityImage | undefined, widths: number[], ratio?: number) {
  return widths.map((w) => `${imageUrl(img, w, ratio ? Math.round(w / ratio) : undefined)} ${w}w`).join(', ');
}

const plain = (blocks: any[] = []) =>
  blocks.filter((b) => b._type === 'block').map((b) => (b.children ?? []).map((c: any) => c.text).join('')).join('\n');

export const readingMinutes = (p: Post) => Math.max(1, Math.round(plain(p.body).split(/\s+/).filter(Boolean).length / 220));

const slugify = (t: string) => t.toLowerCase().replace(/&/g, 'and').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');

/** The article's h2 headings, for the "On this page" list */
export const headingsOf = (p: Post) =>
  (p.body ?? []).filter((b) => b._type === 'block' && b.style === 'h2').map((b) => {
    const text = (b.children ?? []).map((c: any) => c.text).join('');
    return { text, id: slugify(text) };
  });

const esc = (s: string) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

/** The article body as HTML */
export function bodyHtml(p: Post) {
  return toHTML(p.body ?? [], {
    components: {
      block: {
        h2: ({ children, value }) => `<h2 id="${slugify((value.children ?? []).map((c: any) => c.text).join(''))}">${children}</h2>`,
        h3: ({ children }) => `<h3>${children}</h3>`,
        h4: ({ children }) => `<h4>${children}</h4>`,
        blockquote: ({ children }) => `<blockquote>${children}</blockquote>`,
      },
      marks: {
        link: ({ children, value }) => {
          const href: string = value?.href ?? '';
          if (!uriLooksSafe(href)) return children;
          const external = /^https?:\/\//.test(href) && !/wellgen-health\.com/.test(href);
          return `<a href="${esc(href)}"${external ? ' target="_blank" rel="noopener"' : ''}>${children}</a>`;
        },
      },
      types: {
        image: ({ value }) => {
          const dims = value.asset?.metadata?.dimensions;
          const w = Math.min(1200, dims?.width ?? 1200);
          const ratio = dims ? dims.width / dims.height : undefined;
          const src = imageUrl(value, w);
          if (!src) return '';
          return `<figure><img src="${src}" srcset="${imageSrcset(value, [480, 800, 1200].filter((x) => x <= (dims?.width ?? 1200)), undefined)}" sizes="(min-width: 1024px) 680px, 92vw" alt="${esc(value.alt ?? '')}" loading="lazy" decoding="async"${dims ? ` width="${w}" height="${Math.round(w / ratio!)}"` : ''} />${value.caption ? `<figcaption>${esc(value.caption)}</figcaption>` : ''}</figure>`;
        },
      },
    },
  });
}
