#!/usr/bin/env python3
"""Public acceptance checks for the production SEO routing."""
import argparse
import concurrent.futures
import json
import re
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET
from html.parser import HTMLParser

SITE = "https://harmonpim.pl"
APP = "https://app.harmonpim.pl"
TENANT = "https://harmon.app.harmonpim.pl"
ALIASES = ("/", "/produkt/", "/funkcje/", "/poradnik/", "/poradnik/pim-a-erp/")
QUERY = "?utm_source=seo-check&example=a%2Bb"


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Page(HTMLParser):
    def __init__(self, body):
        super().__init__()
        self.links = []
        self.canonicals = []
        self.noindex = False
        self.feed(body.decode("utf-8", errors="replace"))

    def handle_starttag(self, tag, attrs):
        values = dict(attrs)
        if tag == "a" and values.get("href"):
            self.links.append(values["href"])
        if tag == "link" and values.get("rel") == "canonical":
            self.canonicals.append(values.get("href"))
        if tag == "meta" and values.get("name", "").lower() in ("robots", "googlebot"):
            self.noindex |= "noindex" in values.get("content", "").lower()


def fetch(url, *, method="GET", data=None):
    headers = {"Accept": "text/html,application/json;q=0.8,*/*;q=0.1",
               "User-Agent": "Harmon-SEO-Acceptance/1.0"}
    if data is not None:
        headers["Content-Type"] = "application/json"
    req = urllib.request.Request(url, headers=headers, data=data, method=method)
    try:
        response = urllib.request.build_opener(NoRedirect()).open(req, timeout=16)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        return response.status, response.headers, response.read(2_000_000)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--baseline", action="store_true")
    parser.add_argument("--marketing-only", action="store_true")
    parser.add_argument("--login-probe", action="store_true")
    args = parser.parse_args()
    failures = []

    def check(condition, message):
        if not condition:
            failures.append(message)

    def redirect(source, target, method="GET"):
        status, headers, _ = fetch(source, method=method)
        location = headers.get("Location")
        check(status in (301, 308) and location is not None and
              urllib.parse.urljoin(source, location) == target,
              f"{method} {source} -> {status} {location}, oczekiwano {target}")

    status, headers, body = fetch(SITE + "/sitemap.xml")
    check(status == 200 and "xml" in headers.get("Content-Type", ""), "Sitemap HTTP lub MIME")
    root = ET.fromstring(body)
    check(root.tag == "{http://www.sitemaps.org/schemas/sitemap/0.9}urlset", "Sitemap XML")
    urls = [element.text for element in root.findall(".//{*}loc")]
    check(len(urls) > 0 and len(urls) == len(set(urls)), "Sitemap pusta lub zawiera duplikaty")
    check(all(url.startswith(SITE + "/") for url in urls), "Sitemap zawiera obcy host")
    with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:
        for url, (status, headers, body) in zip(urls, pool.map(fetch, urls)):
            page = Page(body)
            check(status == 200 and page.canonicals == [url], f"{url} HTTP {status} lub canonical")
            check("noindex" not in headers.get("X-Robots-Tag", "").lower() and not page.noindex,
                  f"{url} noindex")
            for link in page.links:
                target = urllib.parse.urlsplit(urllib.parse.urljoin(url, link))
                if target.hostname in ("harmonpim.pl", "www.harmonpim.pl"):
                    check(not urllib.parse.unquote(target.path).lower().endswith("/index.html"),
                          f"{url} link do {target.path}")

    status, headers, body = fetch(SITE + "/robots.txt")
    check(status == 200 and headers.get("Content-Type", "").startswith("text/plain") and
          (SITE + "/sitemap.xml").encode() in body, "Marketing robots.txt")
    check(fetch(SITE + "/")[0] == 200, "Strona główna")
    for path in sorted(set(ALIASES) | {urllib.parse.urlsplit(u).path for u in urls if u.endswith("/")}):
        redirect(SITE + path + "index.html" + QUERY, SITE + path + QUERY)
    for origin in ("http://harmonpim.pl", "http://www.harmonpim.pl", "https://www.harmonpim.pl"):
        for path in ("/", "/poradnik/pim-a-erp/", "/poradnik/pim-a-erp/index.html", "/poradnik/pim-a-erp"):
            redirect(origin + path + QUERY, SITE + ("/" if path == "/" else "/poradnik/pim-a-erp/") + QUERY)
    redirect(SITE + "/index.html" + QUERY, SITE + "/" + QUERY, "HEAD")
    redirect(SITE + "/poradnik/pim-a-erp" + QUERY, SITE + "/poradnik/pim-a-erp/" + QUERY)
    for path in ("/poradnik/seo-check-nie-istnieje/", "/poradnik/seo-check-nie-istnieje/index.html"):
        check(fetch(SITE + path)[0] == 404, f"{path} 404")
    check(fetch(SITE + "/mail.php")[0] in (400, 405), "PHP mail.php GET")
    check(fetch(SITE + "/404.html")[0] == 200, "Statyczny dokument 404")
    check(fetch("https://www.harmonpim.pl/poradnik/seo-check-nie-istnieje/index.html")[0] == 404,
          "Nieistniejący index.html na www")

    if not args.marketing_only:
        for origin in (APP, TENANT, "https://admin.app.harmonpim.pl", "https://demo.app.harmonpim.pl"):
            status, headers, body = fetch(origin + "/robots.txt")
            check(status == 200 and headers.get("Content-Type", "").startswith("text/plain") and
                  body.decode(errors="replace").strip().splitlines() == ["User-agent: *", "Disallow:"],
                  f"{origin}/robots.txt {status} {headers.get('Content-Type')}")
            paths = ("/", "/login") if origin != TENANT else (
                "/", "/login", "/forgot-password", "/password-reset", "/accept-invitation",
                "/dashboard", "/settings/users", "/admin/tenants")
            for path in paths:
                status, headers, body = fetch(origin + path)
                expected = 301 if origin == APP else 200
                check(status == expected and headers.get("X-Robots-Tag") == "noindex",
                      f"{origin}{path} {status} {headers.get('X-Robots-Tag')}")
                if origin != APP:
                    check(headers.get("Content-Type", "").startswith("text/html") and b"/assets/" in body,
                          f"{origin}{path} brak powłoki SPA")
        redirect(APP + "/login" + QUERY, TENANT + "/login" + QUERY)
        check(fetch(TENANT + "/api")[0] == 200, "Tenanta API")
        check(fetch(TENANT + "/api/products")[0] in (401, 403), "Chroniony endpoint tenanta")
        if args.login_probe:
            status, _, _ = fetch(TENANT + "/api/auth/login", method="POST", data=b"{}")
            check(status in (400, 401, 422), f"Walidacja logowania w API {status}")
        status, headers, _ = fetch(TENANT + "/docs/")
        check(status == 200 and "noindex" not in headers.get("X-Robots-Tag", ""), "Publiczna dokumentacja")
        for path in ("/api/catalogs/pull/", "/api/feeds/pull/"):
            _, headers, _ = fetch(TENANT + path)
            check("noindex" not in headers.get("X-Robots-Tag", ""), "Polityka eksportu " + path)

    print(json.dumps({"sitemap": len(urls), "failures": sorted(set(failures))}, ensure_ascii=False, indent=2))
    if failures and not args.baseline:
        raise SystemExit(1)


if __name__ == "__main__":
    main()
