/**
 * 页面 SEO / 社交分享标签统一写入。
 *
 * 只管理带 data-seo 标记的节点，不清除 index.html 里的基础标签；
 * 每次切换页面重写同一批节点，避免重复 meta。
 */

export interface PageSeo {
  title?: string;
  description?: string;
  /** 绝对或相对地址，内部会补成绝对地址 */
  image?: string;
  /** canonical 地址（应为绝对地址） */
  url?: string;
  /** og:type，商品详情用 product，店铺/首页用 website */
  type?: 'website' | 'product' | 'article';
  siteName?: string;
  /** 支付、结果、查询、补照片等页面禁止收录 */
  noindex?: boolean;
  /** 结构化数据（传入完整对象，含 @context） */
  jsonLd?: Record<string, any> | null;
}

const MARK = 'data-seo';

function upsertMeta(attr: 'name' | 'property', key: string, content: string): void {
  let el = document.head.querySelector<HTMLMetaElement>(`meta[${attr}="${key}"][${MARK}]`);
  if (!el) {
    el = document.createElement('meta');
    el.setAttribute(attr, key);
    el.setAttribute(MARK, '1');
    document.head.appendChild(el);
  }
  el.setAttribute('content', content);
}

function removeMeta(attr: 'name' | 'property', key: string): void {
  document.head.querySelector(`meta[${attr}="${key}"][${MARK}]`)?.remove();
}

function upsertCanonical(href: string): void {
  let el = document.head.querySelector<HTMLLinkElement>(`link[rel="canonical"][${MARK}]`);
  if (!el) {
    el = document.createElement('link');
    el.setAttribute('rel', 'canonical');
    el.setAttribute(MARK, '1');
    document.head.appendChild(el);
  }
  el.setAttribute('href', href);
}

function upsertJsonLd(data: Record<string, any> | null): void {
  let el = document.getElementById('seo-jsonld') as HTMLScriptElement | null;
  if (!data) {
    el?.remove();
    return;
  }
  if (!el) {
    el = document.createElement('script');
    el.id = 'seo-jsonld';
    el.type = 'application/ld+json';
    document.head.appendChild(el);
  }
  el.textContent = JSON.stringify(data);
}

/** 相对资源补成绝对地址（og:image / JSON-LD 需要绝对地址） */
export function absoluteAsset(url: string | null | undefined, base?: string): string {
  const value = String(url ?? '').trim();
  if (!value) return '';
  if (/^https?:\/\//i.test(value)) return value;
  const origin = /^https?:\/\//i.test(String(base || '').trim())
    ? String(base).trim().replace(/\/+$/, '')
    : location.origin;
  return `${origin}${value.startsWith('/') ? '' : '/'}${value}`;
}

/** 首屏主图预加载（同一地址只插入一次） */
export function preloadImage(url: string | null | undefined): void {
  const href = absoluteAsset(url);
  if (!href) return;
  if (document.head.querySelector(`link[rel="preload"][as="image"][href="${href}"]`)) return;
  const link = document.createElement('link');
  link.rel = 'preload';
  link.as = 'image';
  link.href = href;
  document.head.appendChild(link);
}

/** 页面级 SEO 写入；未传的字段会保持上一次内容，因此每个页面都应完整调用 */
export function setPageSeo(seo: PageSeo): void {
  if (seo.title) document.title = seo.title;

  const description = String(seo.description ?? '').trim();
  if (description) {
    upsertMeta('name', 'description', description);
    upsertMeta('property', 'og:description', description);
    upsertMeta('name', 'twitter:description', description);
  } else {
    removeMeta('name', 'description');
    removeMeta('property', 'og:description');
    removeMeta('name', 'twitter:description');
  }

  if (seo.title) {
    upsertMeta('property', 'og:title', seo.title);
    upsertMeta('name', 'twitter:title', seo.title);
  }

  upsertMeta('property', 'og:type', seo.type ?? 'website');

  if (seo.siteName) {
    upsertMeta('property', 'og:site_name', seo.siteName);
  }

  const image = absoluteAsset(seo.image);
  if (image) {
    upsertMeta('property', 'og:image', image);
    upsertMeta('name', 'twitter:image', image);
    upsertMeta('name', 'twitter:card', 'summary_large_image');
  } else {
    removeMeta('property', 'og:image');
    removeMeta('name', 'twitter:image');
    upsertMeta('name', 'twitter:card', 'summary');
  }

  if (seo.url) {
    upsertMeta('property', 'og:url', seo.url);
    upsertCanonical(seo.url);
  }

  upsertMeta('name', 'robots', seo.noindex ? 'noindex, nofollow' : 'index, follow');

  upsertJsonLd(seo.jsonLd ?? null);
}
