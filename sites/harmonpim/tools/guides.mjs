import { promises as fs } from 'node:fs';
import path from 'node:path';

export const escapeHtml = (value) => String(value).replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
export const articleUrl = (article) => `/poradnik/${article.slug}/`;
export const dateLabel = (value) => new Date(value + 'T12:00:00Z').toLocaleDateString('pl-PL', {day:'numeric',month:'long',year:'numeric',timeZone:'UTC'});
const validDate = (value) => /^\d{4}-\d{2}-\d{2}$/.test(value) && !Number.isNaN(Date.parse(value)) && new Date(value).toISOString().startsWith(value);

export async function loadGuides(root) {
  const articles = JSON.parse(await fs.readFile(path.join(root, 'content/poradnik.json'), 'utf8'));
  const slugs = new Set();
  for (const article of articles) {
    if (!/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(article.slug) || slugs.has(article.slug)) throw new Error('Nieprawidłowy lub powtórzony slug poradnika: ' + article.slug);
    slugs.add(article.slug);
    if (!['planned','published'].includes(article.status)) throw new Error('Nieprawidłowy status poradnika: ' + article.slug);
    for (const field of ['title','description','topic','image','imageAlt']) if (!article[field]?.trim()) throw new Error(`Brak ${field}: ${article.slug}`);
    if (!article.image.startsWith('/assets/')) throw new Error('Ilustracja poradnika musi być lokalna: ' + article.slug);
    await fs.access(path.join(root, 'static', article.image));
    for (const field of ['imageSmall', 'socialImage']) if (article[field]) {
      if (!article[field].startsWith('/assets/')) throw new Error('Ilustracja poradnika musi być lokalna: ' + article.slug);
      await fs.access(path.join(root, 'static', article[field]));
    }
    if (article.status !== 'published') continue;
    if (!validDate(article.datePublished) || !validDate(article.dateModified) || article.dateModified < article.datePublished) throw new Error('Publikacja wymaga poprawnych dat: ' + article.slug);
    article.body = await fs.readFile(path.join(root, 'content/poradnik', article.slug + '.html'), 'utf8');
    if (!article.body.trim() || article.body.includes('UZUPEŁNIJ')) throw new Error('Artykuł nie ma gotowej treści: ' + article.slug);
  }
  // Published posts appear newest first; announced articles follow them.
  return articles.sort((a, b) => {
    if (a.status !== b.status) return a.status === 'published' ? -1 : 1;
    return (b.datePublished || '').localeCompare(a.datePublished || '');
  });
}

export function guideCard(article) {
  const published = article.status === 'published';
  const url = articleUrl(article);
  const author = article.author?.trim() ? `<span class="blog-post-author">${escapeHtml(article.author)}</span>` : '';
  const cover = `<img src="${escapeHtml(article.imageSmall || article.image)}" width="${article.imageWidth || 720}" height="${article.imageHeight || 520}" alt="${escapeHtml(article.imageAlt)}" loading="lazy" decoding="async">`;
  return `<article class="blog-post">
    ${published ? `<a class="blog-post-cover" href="${url}" tabindex="-1" aria-hidden="true">${cover}</a>` : `<div class="blog-post-cover">${cover}</div>`}
    <div class="blog-post-body">
      <div class="blog-post-meta"><span class="blog-post-topic">${escapeHtml(article.topic)}</span>${published ? `<time datetime="${article.datePublished}">${dateLabel(article.datePublished)}</time>` : '<span class="status-pill">W przygotowaniu</span>'}</div>
      <h3>${published ? `<a href="${url}">${escapeHtml(article.title)}</a>` : escapeHtml(article.title)}</h3>
      <p>${escapeHtml(article.description)}</p>
      <div class="blog-post-footer">${published ? `${author}<a class="text-link" href="${url}" aria-label="${escapeHtml('Czytaj artykuł: ' + article.title)}">Czytaj artykuł <span aria-hidden="true">→</span></a>` : '<span class="blog-post-soon">Wkrótce w poradniku</span>'}</div>
    </div>
  </article>`;
}

export async function articleSource(root, article) {
  const template = await fs.readFile(path.join(root, 'tools/templates/article.html'), 'utf8');
  const responsive = article.imageSmall ? ` srcset="${escapeHtml(article.imageSmall)} 600w, ${escapeHtml(article.image)} ${article.imageWidth}w" sizes="(max-width: 800px) calc(100vw - 48px), (max-width: 1100px) calc(100vw - 338px), 740px"` : '';
  const cover = `<figure class="article-cover"><img src="${escapeHtml(article.image)}"${responsive} width="${article.imageWidth || 720}" height="${article.imageHeight || 520}" alt="${escapeHtml(article.imageAlt)}" fetchpriority="high" decoding="async"></figure>`;
  const updated = article.dateModified !== article.datePublished ? `<span>Aktualizacja: <time datetime="${article.dateModified}">${dateLabel(article.dateModified)}</time></span>` : '';
  const author = article.author?.trim() ? `<span>Autor: ${escapeHtml(article.author)}</span>` : '';
  const values = {TITLE:escapeHtml(article.title), SEO_TITLE:escapeHtml(article.seoTitle || article.title + ' | Harmon'), DESCRIPTION:escapeHtml(article.description), TOPIC:escapeHtml(article.topic), AUTHOR_META:author, DATE:article.datePublished, DATE_LABEL:dateLabel(article.datePublished), UPDATED_META:updated, COVER:cover, BODY:article.body};
  return template.replace(/%%([A-Z_]+)%%/g, (_, key) => values[key] ?? '');
}
