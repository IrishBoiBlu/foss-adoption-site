#!/usr/bin/env python3
"""Quick health pass over the public site: every page, asset, link and image."""
import concurrent.futures as cf
import json
import re
import ssl
import time
import urllib.parse
import urllib.request

BASE = "https://foss.bluhuskyinc.com"
UA = {"User-Agent": "Mozilla/5.0 (compatible; site-check/1.0)"}
CTX = ssl.create_default_context()


def fetch(url, head=False):
    req = urllib.request.Request(url, headers=UA, method="HEAD" if head else "GET")
    started = time.time()
    try:
        with urllib.request.urlopen(req, timeout=30, context=CTX) as res:
            body = b"" if head else res.read()
            return {
                "url": url,
                "status": res.status,
                "ms": int((time.time() - started) * 1000),
                "bytes": int(res.headers.get("content-length") or len(body)),
                "type": (res.headers.get("content-type") or "").split(";")[0],
                "enc": res.headers.get("content-encoding") or "",
                "cache": res.headers.get("cache-control") or "",
                "body": body,
            }
    except urllib.error.HTTPError as err:
        return {"url": url, "status": err.code, "ms": int((time.time() - started) * 1000),
                "bytes": 0, "type": "", "enc": "", "cache": "", "body": b""}
    except Exception as err:  # timeouts, resets
        return {"url": url, "status": 0, "ms": int((time.time() - started) * 1000),
                "bytes": 0, "type": "", "enc": "", "cache": "", "body": b"", "error": str(err)}


def main():
    sitemap = fetch(BASE + "/sitemap.xml")["body"].decode("utf-8", "replace")
    pages = re.findall(r"<loc>([^<]+)</loc>", sitemap)
    pages = [p for p in pages if "/staff" not in p]
    print(f"pages in sitemap: {len(pages)}")

    with cf.ThreadPoolExecutor(8) as pool:
        page_results = list(pool.map(fetch, pages))

    assets = set()
    links = set()
    page_info = []
    for res, url in zip(page_results, pages):
        html = res["body"].decode("utf-8", "replace")
        title = (re.search(r"<title>(.*?)</title>", html, re.S) or [None, ""])[1].strip()
        desc = re.search(r'<meta name="description" content="([^"]*)"', html)
        canonical = re.search(r'<link rel="canonical" href="([^"]*)"', html)
        imgs = re.findall(r'<img[^>]+src="([^"]+)"', html)
        srcsets = re.findall(r'srcset="([^"]+)"', html)
        scripts = re.findall(r"<script[^>]+src=\"([^\"]+)\"", html)
        styles = re.findall(r'<link[^>]+rel="stylesheet"[^>]+href="([^"]+)"', html)
        hrefs = re.findall(r'<a[^>]+href="([^"]+)"', html)
        for ref in imgs + scripts + styles:
            assets.add(urllib.parse.urljoin(url, ref))
        for ref in srcsets:
            for part in ref.split(","):
                assets.add(urllib.parse.urljoin(url, part.strip().split(" ")[0]))
        for ref in hrefs:
            if ref.startswith("/") and not ref.startswith("//"):
                links.add(urllib.parse.urljoin(BASE, ref))
        page_info.append({
            "url": url, "status": res["status"], "ms": res["ms"], "bytes": res["bytes"],
            "enc": res["enc"], "title": title, "desc": bool(desc), "canonical": bool(canonical),
            "imgs": len(imgs), "scripts": scripts, "styles": styles, "imgs_src": imgs,
        })

    print(f"unique assets: {len(assets)}  unique internal links: {len(links)}")
    with cf.ThreadPoolExecutor(12) as pool:
        asset_results = list(pool.map(fetch, sorted(assets)))
    with cf.ThreadPoolExecutor(8) as pool:
        link_results = list(pool.map(lambda u: fetch(u, head=True), sorted(links)))

    # images by size, with dimensions for the big ones
    try:
        from PIL import Image
        import io
    except ImportError:
        Image = None
    big = []
    asset_by_url = {}
    for res in asset_results:
        asset_by_url[res["url"]] = res
        if res["status"] != 200 or res["type"].startswith("image") is False:
            continue
        dims = ""
        if Image and res["bytes"] > 60_000 and res["body"]:
            try:
                dims = "x".join(str(v) for v in Image.open(io.BytesIO(res["body"])).size)
            except Exception:
                dims = ""
        big.append((res["bytes"], res["url"], dims))
    big.sort(reverse=True)

    print("\n=== biggest images (top 20) ===")
    for size, url, dims in big[:20]:
        print(f"{size/1024:8.0f} KB  {dims:>10}  {url.replace(BASE, '')}")

    print("\n=== per-page weight (HTML + images + scripts + css, worst first) ===")
    page_weight = []
    for info in page_info:
        total = info["bytes"]
        imgs = 0
        for ref in info["imgs_src"]:
            a = asset_by_url.get(urllib.parse.urljoin(info["url"], ref))
            if a and a["status"] == 200:
                imgs += a["bytes"]
        code = 0
        for ref in info["scripts"] + info["styles"]:
            a = asset_by_url.get(urllib.parse.urljoin(info["url"], ref))
            if a and a["status"] == 200:
                code += a["bytes"]
        page_weight.append((total + imgs + code, info["bytes"], imgs, code, info["url"], info["ms"]))
    page_weight.sort(reverse=True)
    for total, html, imgs, code, url, ms in page_weight[:12]:
        print(f"{total/1024:8.0f} KB total  (html {html/1024:5.0f} KB, images {imgs/1024:6.0f} KB, "
              f"code {code/1024:4.0f} KB, {ms:4d} ms)  {url.replace(BASE, '') or '/'}")

    print("\n=== broken pages/assets/links ===")
    for res in page_results + asset_results:
        if res["status"] != 200:
            print(f"  {res['status'] or 'FAIL'}  {res['url'].replace(BASE, '')} {res.get('error', '')}")
    for res in link_results:
        if res["status"] not in (200, 301, 302, 304):
            print(f"  link {res['status'] or 'FAIL'}  {res['url'].replace(BASE, '')}")

    print("\n=== slowest page responses ===")
    for info in sorted(page_info, key=lambda i: -i["ms"])[:8]:
        print(f"  {info['ms']:5d} ms  {info['bytes']/1024:6.0f} KB  enc={info['enc'] or 'none'}  "
              f"{info['url'].replace(BASE, '') or '/'}")

    print("\n=== page metadata gaps ===")
    titles = {}
    for info in page_info:
        titles.setdefault(info["title"], []).append(info["url"].replace(BASE, ""))
        problems = []
        if not info["desc"]:
            problems.append("no description")
        if not info["canonical"]:
            problems.append("no canonical")
        if problems:
            print(f"  {', '.join(problems):30} {info['url'].replace(BASE, '') or '/'}")
    for title, urls in titles.items():
        if len(urls) > 1:
            print(f"  duplicate title: {title!r} -> {urls}")

    print("\n=== compression / caching on code assets ===")
    for res in asset_results:
        if res["type"] in ("text/css", "application/javascript", "text/javascript"):
            print(f"  enc={res['enc'] or 'NONE':8} cache={res['cache'][:24]:24} "
                  f"{res['bytes']/1024:6.0f} KB  {res['url'].replace(BASE, '')}")

    print("\n=== staff area ===")
    for path in ("/staff/", "/staff/api/health", "/staff/api/public-config", "/staff/data/settings.php"):
        r = fetch(BASE + path)
        print(f"  {r['status']}  {r['ms']:4d} ms  {r['bytes']/1024:6.1f} KB  {r['type']:30} {path}")

    print("\n=== html encoding check (first 3 pages) ===")
    for res in page_results[:3]:
        print(f"  enc={res['enc'] or 'NONE'}  {res['bytes']/1024:6.0f} KB  {res['url'].replace(BASE, '')}")


if __name__ == "__main__":
    main()
