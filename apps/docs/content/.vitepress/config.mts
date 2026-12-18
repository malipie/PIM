import { defineConfig } from 'vitepress';
import { publishedPages } from '../../scripts/published-pages.mjs';

const publicPageBySource = new Map(Object.entries(publishedPages));
const sourceByPublicPage = new Map(
  Object.entries(publishedPages).map(([source, page]) => [page, source]),
);
const comparableFragment = (fragment: string) =>
  fragment.normalize('NFKD').replace(/[^\p{L}\p{N}]/gu, '').toLowerCase();

// Served under https://<domain>/docs/ by the prod Caddy (file_server on
// /srv/docs). The base path makes every asset/link /docs-prefixed.
export default defineConfig({
  lang: 'pl-PL',
  title: 'Harmon PIM',
  description: 'Dokumentacja użytkownika i API systemu Harmon PIM',
  base: '/docs/',
  // Edge serves these clean URLs from the corresponding .html files.
  cleanUrls: true,
  // The prod Caddy mounts apps/docs/dist as /srv/docs (docker-compose.prod.yml).
  outDir: '../dist',
  lastUpdated: false,
  markdown: {
    config(md) {
      md.core.ruler.after('anchor', 'published-repository-links', (state) => {
        const source = sourceByPublicPage.get(state.env.relativePath);
        if (!source) return;

        const sourceUrl = new URL(source, 'https://repository.invalid/');
        const headingIds = state.tokens
          .filter((token) => token.type === 'heading_open')
          .map((token) => token.attrGet('id'))
          .filter((id): id is string => id !== null);
        for (const block of state.tokens) {
          if (!block.children) continue;
          let keepLink = true;
          block.children = block.children.filter((token) => {
            if (token.type === 'link_open') {
              const href = token.attrGet('href');
              keepLink = true;
              if (!href) return true;
              if (href.startsWith('#')) {
                // Repository and VitePress headings can use different fragments.
                const fragment = decodeURI(href.slice(1));
                if (!headingIds.includes(fragment)) {
                  const key = comparableFragment(fragment);
                  const matches = headingIds.filter((id) => comparableFragment(id) === key);
                  if (matches.length === 1) token.attrSet('href', '#' + matches[0]);
                }
                return true;
              }
              if (/^(?:[/?]|[a-z][a-z\d+.-]*:)/i.test(href)) return true;

              // Resolve relative links before moving the Markdown into the public tree.
              const url = new URL(href, sourceUrl);
              const page = publicPageBySource.get(decodeURI(url.pathname).slice(1));
              if (page) {
                token.attrSet('href', `/${page}${url.search}${url.hash}`);
              } else {
                // Keep repository-only references readable without a dead public link.
                keepLink = false;
              }
              return keepLink;
            }
            return token.type !== 'link_close' || keepLink;
          });
        }
      });
    },
  },
  head: [['link', { rel: 'icon', href: '/docs/favicon.svg' }]],
  themeConfig: {
    // Logotyp zamiast napisu — ten sam plik co w panelu, żeby oba interfejsy
    // pokazywały identyczny lockup. Klik prowadzi na stronę produktu, nie na
    // stronę główną dokumentacji (tam prowadzi pozycja w nawigacji).
    // Bez width/height: VitePress i tak narzuca własną wysokość, a sztywna
    // szerokość przy niej ściskała lockup w poziomie (proporcja pliku to
    // 6.45:1). Rozmiar ustawia brand.css — wyłącznie wysokością, szerokość
    // wyliczana automatycznie.
    logo: { src: '/brand-logo.png', alt: 'harmon PIM' },
    siteTitle: false,
    logoLink: { link: 'https://harmonpim.pl', target: '_self' },
    nav: [
      { text: 'Dokumentacja', link: '/' },
      { text: 'Przewodniki', link: '/guide/feeds' },
      { text: 'Dla developerów', link: '/developer/rbac' },
      { text: 'API (REST)', link: '/api.html', target: '_self' },
      { text: 'Self-hosting', link: '/selfhost' },
      { text: 'Licencja', link: '/licence' },
    ],
    sidebar: [
      {
        text: 'Przewodniki użytkownika',
        items: [
          { text: 'Feedy produktowe XML', link: '/guide/feeds' },
          { text: 'Workflow (przepływy akceptacji)', link: '/guide/workflow' },
          { text: 'Konfigurator API', link: '/guide/api-configurator' },
          { text: 'Agent AI', link: '/guide/agent' },
        ],
      },
      {
        text: 'Wdrożenie i licencja',
        items: [
          { text: 'Self-hosting', link: '/selfhost' },
          { text: 'Licencja', link: '/licence' },
        ],
      },
      {
        text: 'Dla developerów i integratorów',
        items: [
          { text: 'Dokumentacja API (REST)', link: '/api.html', target: '_self' },
          { text: 'Webhooki (HMAC v2)', link: '/developer/webhooks' },
          { text: 'Kształty JSONB (kontrakt)', link: '/developer/jsonb-schemas' },
          { text: 'Role i uprawnienia (RBAC)', link: '/developer/rbac' },
          { text: 'Multi-tenancy', link: '/developer/multi-tenancy' },
          { text: 'Dodanie pola / endpointu', link: '/developer/adding-a-field-or-endpoint' },
        ],
      },
    ],
    outline: { level: [2, 3], label: 'Na tej stronie' },
    docFooter: { prev: 'Poprzednia', next: 'Następna' },
    search: { provider: 'local' },
  },
});
