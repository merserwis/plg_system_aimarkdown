# AI Markdown for Balbooa Gridbox (Joomla 5 & 6 Package)

[![Joomla Version](https://img.shields.io/badge/Joomla-5.x%20%7C%206.x-blue?style=for-the-badge&logo=joomla)](https://www.joomla.org)
[![PHP Version](https://img.shields.io/badge/PHP-8.2%20--%208.5%2B-777BB4?style=for-the-badge&logo=php)](https://www.php.net)
[![Standards](https://img.shields.io/badge/Standards-RFC%208288%20%7C%20llmstxt.org-orange?style=for-the-badge)](https://llmstxt.org)
[![Version](https://img.shields.io/badge/Release-v1.8.0-brightgreen?style=for-the-badge)](https://github.com/merserwis/plg_system_aimarkdown/releases)
[![License](https://img.shields.io/badge/License-AGPL--3.0-green?style=for-the-badge)](https://www.gnu.org/licenses/agpl-3.0.html)

A high-performance, native Joomla 5 and 6 extension suite designed to provide end-to-end **Generative Engine Optimization (GEO)**. It serves clean, machine-readable **Markdown** directly to AI search agents (**SearchGPT, OpenAI GPTBot, Anthropic Claude, Perplexity AI, Google Gemini, Apple Intelligence**) and automatically generates standardized **`/llms.txt`** domain maps.

Fully tailored for **Balbooa Gridbox** (Store, Blog, Case Studies & Pages), eliminating layout bloat and ensuring maximum citation probability in AI-generated answers — a superior, self-hosted alternative to Cloudflare Pro's $20/mo *Markdown for Agents*.

---

## ⚡ Key Highlights & Capabilities

* **Standardized `/llms.txt` Domain Generator ([llmstxt.org](https://llmstxt.org)):** Automatically compiles and serves a structured `/llms.txt` at the site root, indexing Core Pages, Gridbox Categories, and all published items (Products, Case Studies, Blog posts, Tools, Articles). Includes on-demand generation with a live link counter and automated background intervals (12h, 24h, 5d, 15d, 30d).
* **Hybrid Product FAQ Engine (Human-Written Priority + Auto Fallback):** Automatically detects and parses existing Schema.org `FAQPage` JSON-LD (`mainEntity`) or `<details><summary>` HTML accordions, strips out raw HTML tags, and converts them into standardized Markdown. If no FAQ exists and *Auto-generate Missing FAQs* is on (off by default since 1.6.5), it adds questions and answers built only from the product's own data (seller, price, availability, product code, brand) in the language of the page — or your own questions with placeholders. The former Polish set for measuring instruments (warranty in Poland, calibration certificate, 24–48 h dispatch) is still available as an option.
* **B2B Price Anchoring (Net, Gross & VAT):** Extracts and discriminates Net and Gross prices to prevent LLM hallucinations with European VAT. Computes missing rates automatically, injects structured fields into YAML Frontmatter, and provides `{price_net}` and `{price_gross}` dynamic tags. Since 1.6.5 the price of the products can also be gross (VAT included) or a **final price** shown as it is, without net, gross or VAT (e.g. travel agencies under the margin scheme); numbers follow the format of the content's language.
* **Texts for AI in the language of the site (1.6.5):** the headings and descriptions written into `/llms.txt` and the Markdown (sections, categories, fallback descriptions, FAQ and downloads headings, price labels) come from the language files — the site's default language for `/llms.txt`, the page's language for the Markdown, English where the plugin has no translation — and each can be replaced on the tab *Texts for AI*.
* **Merchant Authority & Custom CTA Injection:** Injects customizable distributor credentials, E-E-A-T badges, and order CTAs with dynamic placeholder replacement (`{title}`, `{sku}`, `{price}`, `{url}`, `{brand}`, `{category}`). Automatically formats header callouts into Markdown blockquotes (`>`).
* **Ultra-Fast Cache Engine (~15ms TTFB):** Intercepts requests on `onAfterInitialise`, bypassing database queries, component routing, and template rendering for cached pages. Automatically invalidates old cache files whenever plugin configuration changes.
* **Balbooa Gridbox Tab & Accordion Unrolling:** Extracts content from collapsed or hidden tabs (`.ba-item-tabs`, `.tab-pane`) and accordions (`.ba-item-accordion`), converting them into sequential Markdown headings (`###`).
* **Universal PDF Datasheet Prioritization:** Scans the entire page for `.pdf` links (datasheets, user manuals, certificates), normalizes relative paths to absolute HTTPS URLs, and compiles a clean `## Downloads & Documentation` section.
* **Embedded AI Analytics Dashboard:** Privacy-first, 100% local database logging in Joomla backend. Tracks 30-day AI visits, Cache Hit Rate, crawler distribution, top visited products, and a dedicated analytics card for `/llms.txt` downloads. Since 1.8.0 it also counts the visits of known AI bots to the HTML pages (most crawlers never ask for Markdown), shown apart from the Markdown answers.
* **`.md` addresses (1.8.0):** the Markdown version of a page is also at its address with `.md` added, as [llmstxt.org](https://llmstxt.org) proposes — `/products/mi-3107.md`, and `/index.html.md` for the home page or any address ending with `/`.
* **Joomla Scheduler task (1.8.0):** the plugin *Task - AI Markdown for Gridbox* adds the routine *AI Markdown – make /llms.txt again* to *System → Scheduled Tasks*, so `/llms.txt` is made again on time even when every page comes from a cache (run by the lazy scheduler or web cron; not from the command line, where Joomla builds no links of the site). Saving content also marks `/llms.txt` to be made again (at most once an hour).
* **Joomla Package Suite:** Bundles the System Plugin, the administrator panel (`com_aimarkdown`: control panel with tiles, pages of settings, same look as MerTools and Better Search), and Home Dashboard Widget (`mod_aimarkdown_dashboard`) into a single atomic installer.
* **Zero Remote Telemetry:** 100% self-hosted, independent, and GDPR/RODO compliant.
* **6 administrator languages:** English (default), German, Polish, French, Czech and Dutch — plugin settings, the llms.txt panel, the analytics dashboard, the dashboard widget and all messages. The language follows the Joomla administrator language; for other languages the texts are in English. The generated Markdown and `/llms.txt` use the language of the content (see *Texts for AI*), not the administrator's.
* **Settings file (new in 1.6.2):** export every setting — with the contents of the text fields and changes not saved yet — to a JSON file, import it on this or another site, or restore all defaults with one click (tab *Settings file*).
* **Help tooltips (new in 1.6.1):** a “?” beside every option shows its description on hover, keyboard focus or a click.

---

## 🛠️ How It Works (Request Routing Architecture)

```text
Incoming Request
  │
  ├─► Path: /llms.txt ─────────────────────────► Serve /llms.txt + Log AI Download ──► Exit
  │
  ├─► Path: /page.md ──────────────────────────► Routed as /page, Markdown requested
  │
  ├─► Method: HEAD (HTML) ─────────────────────► Instant Discovery Headers (~5ms) ────► Exit
  │
  ├─► Method: GET (HTML) ──────────────────────► Append RFC 8288 Link & <head> tags ──► Serve HTML
  │
  └─► Accept: text/markdown OR ?output=markdown
        │
        ├─► Cache HIT ────────────────────────► Serve Cached Markdown (~15ms TTFB) ──► Exit
        │
        └─► Cache MISS
              │
              ├─► Render Page Buffer
              ├─► Extract Schema.org JSON-LD & B2B Prices (Netto / Brutto)
              ├─► Harvest PDF Datasheets & Manuals (Absolute URLs)
              ├─► Extract Existing Schema FAQPage OR Generate Auto-FAQ
              ├─► Unroll Gridbox Tabs & Accordions
              ├─► Strip Layout, Scripts, Styles, Forms & Custom Selectors
              ├─► Inject Merchant Header Note & Footer Ordering CTA
              ├─► Generate YAML Frontmatter + Markdown
              ├─► Save to /cache/plg_system_aimarkdown/ (Config-hashed key)
              └─► Log AI Visit Locally & Return with RFC 8288 Headers
```

---

## 📦 What the Output Looks Like

When an AI crawler (SearchGPT, Claude, Perplexity) crawls a product:

```markdown
---
title: "Metrel MI 3107 EurotestEASI Touch"
type: "product"
sku: "MI3107"
brand: "Metrel"
price: "4 890,00 PLN netto (6 014,70 PLN brutto, 23% VAT)"
price_net: "4890.00"
price_gross: "6014.70"
vat_rate: "23%"
currency: "PLN"
availability: "InStock"
category: "Electrical Installation Testers"
url: "https://www.example.com/products/testers/metrel-mi-3107"
seller: "Merserwis"
seller_type: "Official Polish Distributor & Calibration Laboratory"
downloads:
  - "https://www.example.com/images/pdf/metrel-mi3107-datasheet.pdf"
  - "https://www.example.com/images/pdf/metrel-mi3107-manual.pdf"
---

> **Oficjalna dystrybucja i polska gwarancja:** Kupujesz urządzenie Metrel MI 3107 EurotestEASI Touch bezpośrednio u autoryzowanego partnera Merserwis z pełnym wsparciem technicznym i opcją wzorcowania w Laboratorium Merserwis.

# Metrel MI 3107 EurotestEASI Touch

Wielofunkcyjny miernik parametrów instalacji elektrycznych niskiego napięcia oraz stacji ładowania pojazdów elektrycznych EVSE.

### Dane techniczne
| Parametr | Zakres pomiarowy | Dokładność |
| --- | --- | --- |
| Pętla zwarcia (bez wyzwolenia RCD) | 0.12 Ω ... 1999 Ω | ±(5% + 5 cyfr) |
| Rezystancja izolacji (Riso) | do 999 MΩ (napięcia do 1000V) | ±(5% + 3 cyfry) |
| Ciągłość przewodów ochronnych | 0.00 Ω ... 19.99 Ω | ±(3% + 3 cyfry) |

### Wyposażenie standardowe
* Komplet przewodów pomiarowych
* Zasilacz USB-C 45W z akumulatorem Li-Ion
* Świadectwo wzorcowania producenta

## Najczęściej zadawane pytania (FAQ)

### Czym jest miernik Metrel MI 3107 EurotestEASI Touch?
Metrel MI 3107 EurotestEASI Touch to kompaktowy i wszechstronny miernik przeznaczony do wykonywania podstawowych badań bezpieczeństwa instalacji elektrycznych...

### Czy miernik nadaje się do testowania stacji ładowania samochodów elektrycznych?
Miernik umożliwia pomiary stacji ładowania pojazdów elektrycznych AC przy użyciu opcjonalnego adaptera A1532 XA...

## Downloads & Documentation
* [Karta katalogowa Metrel MI 3107 (PDF)](https://www.example.com/images/pdf/metrel-mi3107-datasheet.pdf)
* [Instrukcja obsługi PL (PDF)](https://www.example.com/images/pdf/metrel-mi3107-manual.pdf)

### Informacje handlowe i zamówienia
* **Dystrybutor w Polsce:** Merserwis Sp. z o.o.
* **Produkt:** Metrel MI 3107 EurotestEASI Touch (SKU: MI3107)
* **Cena:** 4 890,00 PLN netto (6 014,70 PLN brutto, 23% VAT)
* **Zamów online:** [Kup ten model w sklepie online](https://www.example.com/products/testers/metrel-mi-3107)
* **Wzorcowanie:** Możliwość wystawienia świadectwa wzorcowania w Laboratorium Badawczo-Wzorcującym Merserwis.
* **Czas dostawy:** Wysyłka w 24-48h.
* **Kontakt:** Telefon: +48 22 831 25 08 | E-mail: dh@merserwis.pl
```

---

## 🚀 Installation & Suite Structure

1. Download the latest `aimarkdown-1.8.0.zip` from the [Releases](https://github.com/merserwis/plg_system_aimarkdown/releases) section.
2. In your Joomla Administrator panel, navigate to:  
   **System → Install → Extensions**.
3. Upload the package file. The native Joomla package will automatically deploy:
   * **`plg_system_aimarkdown`** (Core negotiation, DOM parsing, caching, and analytics engine).
   * **`plg_task_aimarkdown`** (a routine of the Joomla Scheduler that makes `/llms.txt` again; switched on with its first install).
   * **`com_aimarkdown`** (the control panel and the pages of settings, under the **Components** menu).
   * **`mod_aimarkdown_dashboard`** (Real-time crawler monitor widget on Joomla's Home Dashboard).
4. The installer script automatically sets the plugin order to the end of the system queue, enables all extensions, creates database tables, and purges system caches.

---

## ⚙️ Configuration Reference

Access the settings via **Components → AI Markdown for Gridbox**: the control panel has a tile for every part of the settings (Markdown pages, Merchant & CTA, LLMS.txt, Texts for AI, AI Analytics, Settings file). The plugin's own settings form (*System → Plugins*) still works, with the same fields:

| Tab | Setting | Default | Description |
| :--- | :--- | :--- | :--- |
| **Settings** | **Enable YAML Frontmatter** | `Yes` | Injects structured YAML metadata (inc. B2B Net/Gross prices, SKU, downloads, seller) at the top of Markdown. |
| **Settings** | **Enable Product FAQ Section** | `Yes` | Parses custom FAQPage Schema / details from descriptions or falls back to auto-generating contextual FAQs. |
| **Settings** | **Auto-generate Missing FAQs** | `No` | Adds questions and answers to products without their own FAQ (since 1.6.5 off by default — switch it on only when the answers are true for your products). |
| **Settings** | **Questions and answers** | `Neutral` | *Neutral*: only from the product's data (seller, price, availability, product code, brand), in the page language; a question is left out when the product lacks that data. *Own*: your rows (placeholders `{title}`, `{sku}`, `{brand}`, `{category}`, `{availability}`, `{price}`, `{seller}`, `{url}`). *Measuring instruments*: the fixed Polish set of the versions up to 1.6.4. |
| **Settings** | **Prioritize PDF Downloads** | `Yes` | Extracts all PDF datasheets, converts them to absolute URLs, and appends a `## Downloads & Documentation` section. |
| **Settings** | **Extract Tabs & Accordions** | `Yes` | Unrolls hidden Balbooa Gridbox tabs and accordions into sequential Markdown sections (`###`). |
| **Settings** | **Enable Markdown Cache** | `Yes` | Reduces TTFB from ~2.5s to ~15ms via early disk cache serving. |
| **Settings** | **Cache Lifetime** | `24 Hours` | Expiration threshold before regenerating cached Markdown. |
| **Settings** | **Markdown pages: noindex** | `No` | Sends `X-Robots-Tag: noindex` with the Markdown version of a page (never with the HTML page), so search engines keep only the HTML page in their results. The Markdown version always sends a `Link: <…>; rel="canonical"` header pointing at the HTML page. |
| **Settings** | **Custom Exclude Selectors** | *Empty* | Multi-line textarea for stripping arbitrary elements via CSS (`.promo`, `#chat`) or XPath (`//div[@data-ad]`). |
| **Settings** | **Show Author** | `Yes` | Includes author attribution in the generated output. |
| **LLMS.txt** | **Enable /llms.txt Generator** | `No` | Compiles a domain-wide `/llms.txt` file adhering to [llmstxt.org](https://llmstxt.org). |
| **LLMS.txt** | **Auto-generation Interval** | `24 Hours` | Background scheduler interval (Every 12h, 24h, 5d, 15d, 30d). |
| **LLMS.txt** | **Exclude URLs from /llms.txt** | *Empty* | Multi-line blacklist for omitting specific paths (`/cart`, `/privacy-policy`). A path matches whole parts of an address (`/blog` = `/blog`, `/blog/post`); `/blog*` also `/blog-news`. |
| **LLMS.txt** | **Description length** | `130` | Maximum length of a description in `/llms.txt` (50–500 characters); longer ones are cut after the last whole word and end with `…`. Menu items of *Main sections* use the meta description of the item or of the page it shows, else the generic text. |
| **LLMS.txt** | **Generate Now Dashboard** | — | Interactive card with animated progress bar, status, link count, and on-demand AJAX generation button. |
| **Merchant & CTA** | **Enable Merchant Authority & CTA** | `Yes` | Injects seller credentials and customized buying guidelines for GEO. |
| **Merchant & CTA** | **Merchant / Company Name** | *Empty (Hint)* | Company name injected into YAML Frontmatter (`seller`). |
| **Merchant & CTA** | **Price of the products** | `Net – VAT added` | *Net*: the gross price is added with the VAT rate. *Gross*: VAT included, the net price is worked out. *Final price*: written as it is, without net, gross or VAT. |
| **Merchant & CTA** | **VAT Rate (%)** | `23` | Used to work out the net or gross price (not with *Final price*). |
| **Merchant & CTA** | **Header Authority Note** | *Empty (Hint)* | Above-content text automatically formatted as a blockquote (`>`). Supports `{title}`, `{sku}`, `{price}`, etc. |
| **Merchant & CTA** | **Footer CTA & Ordering Info** | *Empty (Hint)* | End-of-content order guidelines, phone/email, and purchasing instructions. |
| **Texts for AI** | 11 text fields | *Empty* | Own wording of the `/llms.txt` headings and fallback descriptions and of the FAQ and downloads headings of the Markdown. Empty = the language file of the content's language. Placeholders `{title}`, `{site}`. |
| **AI Analytics** | **Enable AI Analytics** | `Yes` | Local database logging of AI crawler traffic in `#__aimarkdown_logs`. |
| **AI Analytics** | **Analytics Display Limit** | `10` | Limit for top crawled pages and recent requests tables (`5`, `10`, `15`, `30`). |
| **AI Analytics** | **Log Retention** | `30 Days` | Automatic background pruning threshold for old crawler logs. |
| **Settings file** | **Export settings** | — | Downloads `ai-markdown-settings-<date>.json` with every setting of the form, including the texts (selectors, site summary, merchant header and footer, excluded URLs) and unsaved changes. |
| **Settings file** | **Import settings…** | — | Reads such a file and saves it at once; only known settings are taken (texts up to 100 000 characters), settings missing in the file stay. Then the page reloads. |
| **Settings file** | **Restore defaults** | — | Every setting back to its default (after a confirmation); the cache is cleared and a switched-off `/llms.txt` removed, as after a save. Statistics are kept. |

---

## 🧪 Verification & Testing

### 1. Test Content Negotiation (AI Crawler Simulation)
```bash
curl -I -H "Accept: text/markdown" https://www.example.com/your-product
```
*Expected Response:*
```http
HTTP/1.1 200 OK
Content-Type: text/markdown; charset=utf-8
Vary: Accept
Link: <https://www.example.com/your-product>; rel="canonical"; type="text/html"
X-Markdown-Cache: HIT
x-markdown-tokens: 842
```
With *Markdown pages: noindex* on, also `X-Robots-Tag: noindex`.

Or the `.md` address of the same page:
```bash
curl -I https://www.example.com/your-product.md
```

### 2. Verify `/llms.txt` Generation
```bash
curl -I https://www.example.com/llms.txt
```
*Expected Response:*
```http
HTTP/1.1 200 OK
Content-Type: text/markdown; charset=utf-8
X-Robots-Tag: all
```

### 3. Verify RFC 8288 Headers on Standard HTML Requests
```bash
curl -I https://www.example.com/
```
*Expected Response:*
```http
HTTP/1.1 200 OK
Content-Type: text/html; charset=utf-8
Vary: Accept
Link: <https://www.example.com/?output=markdown>; rel="alternate"; type="text/markdown"
```

---

## 🔒 Security & Performance Features

* **Real IP behind a proxy (opt-in):** with *Trust Proxy IP Headers* on, bot IPs come from `CF-Connecting-IP` or the entry of `X-Forwarded-For` added by your own proxy (the rightmost one); otherwise `REMOTE_ADDR`. IPs are anonymised.
* **Host-header safe (1.6.0):** cached Markdown stores the site address as a placeholder and the cache key has no host, so a forged `Host` header neither gets its own entry nor reaches other visitors. A `/llms.txt` regeneration started by a visitor runs only on the site's own address (`$live_site`, or the address recorded when an administrator saves the settings or generates the file).
* **Bounded resources (1.6.0):** only known query parameters (pagination, filters, Joomla and Gridbox routing; more in *Extra query parameters*) are part of the canonical URL and the cache key, so `utm_*` or random parameters cannot fill the cache. At most 20,000 cached files and 200,000 log rows.
* **Fresh after changes (1.6.0):** saving or (un)publishing content, saving in Gridbox (in the administrator and, since 1.8.0, in the Gridbox editor, which saves through the site) and saving the plugin settings clear the Markdown cache. Switching `/llms.txt` off (or uninstalling) removes the file.
* **`/llms.txt` served by the plugin (2.0.1):** the file is kept in `plugins/system/aimarkdown/state`, so visits are counted. Where the web server does not send missing `.txt` files to Joomla (no URL rewriting), it is a real file in the site root, and its visits are not counted.
* **Dynamic Cache Invalidation:** The cache key embeds a hash signature of active plugin settings (`$configSignature`), ensuring instant regeneration upon saving options.
* **Cache Poisoning Defense:** Emits `Vary: Accept` without replacing upstream compression headers (`Vary: Accept-Encoding`).
* **CSRF & Permission Protection:** Log truncation and `/llms.txt` generation require `POST`, a Joomla session token (sent in the request body) and `core.edit` on plugins. Error details go to the Joomla log (category `plg_system_aimarkdown`), shown only with Debug System on. The dashboard widget needs `core.manage` on plugins.
* **Sanitized DOM Parsing:** Converts characters safely using `mb_encode_numericentity` for complete PHP 8.5+ compatibility without deprecated functions.

---

## 📝 Changelog

The full history of every version is in **[CHANGELOG.md](CHANGELOG.md)**.

---

## 📋 Requirements

* **Joomla:** 5.0 - 6.x (Full native Dependency Injection & Service Provider architecture)
* **PHP:** 8.2 - 8.5+ (Strict mode, typed methods)
* **Database:** MySQL or MariaDB (the installer refuses other databases since 1.8.0)
* **Supported Extensions:** Balbooa Gridbox 2.x and 3.x (Store, Blog, Case Studies, Custom Fields), Native Joomla Content (`com_content`)

---

## 📄 License & Maintainer
* **License:** [GNU Affero General Public License v3.0 or later (AGPL-3.0-or-later)](https://www.gnu.org/licenses/agpl-3.0.html)
* **Author / Maintainer:** Merserwis ([a.blazewicz@merserwis.pl](mailto:a.blazewicz@merserwis.pl))
* **Project Repository:** [https://github.com/merserwis/plg_system_aimarkdown/](https://github.com/merserwis/plg_system_aimarkdown/)
```
