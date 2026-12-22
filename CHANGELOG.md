# Changelog

All changes of **AI Markdown for Gridbox**, newest first. Each version is also published as a [GitHub release](https://github.com/merserwis/plg_system_aimarkdown/releases) with its installation package.

## 2.0.1 — 2026-12-22

### 🛠 Fixes

- **The price in the Markdown is the product's own.** A net or gross price written in another element of the page (a related product, the cart, the wishlist) could replace the price of the product: 49 PLN of a cable instead of 1000 PLN of the meter. Only the structured data (JSON-LD) and Gridbox's Add to Cart element of the product are read now, and a wishlist or cart page is no longer taken for a product.
- **Visits to `/llms.txt` are counted.** The file was in the root of the site, so the web server sent it before Joomla and the plugin could not count the visit; it also went out without an encoding. The plugin now keeps the file in its own folder (`plugins/system/aimarkdown/state`) and serves it itself as `text/plain; charset=utf-8`, with `Last-Modified` and 304 answers. Each time the file is made, the plugin asks the site for a test address; where missing `.txt` files do not reach Joomla (no URL rewriting, some nginx configurations), the file stays in the root of the site as before, and the LLMS.txt page says that visits are not counted.
- **"Clear Cache" of Joomla no longer stops `/llms.txt`.** What the plugin knows about the file was in the cache folder: once cleared, the file was not made again until the settings were saved, and the copy of a `/llms.txt` kept by hand was lost. It is in the folder above now.
- **A `/llms.txt` kept by hand is not lost.** One put on the site after the plugin had already set an earlier one aside was overwritten; now both are kept, and the newest comes back when the generator is switched off or the plugin removed. If it cannot be put back on uninstall, its copy is left in the log folder of Joomla and a message says where.
- **A `/llms.txt` that could not be written is tried again after an hour**, and *Generate now* asks to save the settings first when the generator is not switched on in them.
- **The control panel opens also when only the component is left** and the plugin is uninstalled.
- **Collapsible blocks (`details`) stay in the Markdown of a page with an FAQ.** On a page with an FAQ in its structured data all of them were removed, also those with other content (e.g. technical data). Only the questions that are in the FAQ section are left out.
- **Table cells keep their links, images and bold text**, and lines of a cell are separated by `<br>` instead of running together; the rows of a table inside a cell are no longer repeated.
- **No space before a full stop or comma after a link or bold text** (`[contact](…) .`).
- **Indices are written as such:** `mm²`, `CO₂`, `10⁻³`, `IΔn` instead of `mm 2`, `CO 2`, `10 -3`, `I Δn`.
- **Exclude URLs from /llms.txt: a path matches whole parts of an address.** `/blog` left out `/blog-news` too; now it leaves out `/blog` and `/blog/post`, and `/blog*` leaves out all of them. Entries without a slash at the start match anywhere, as before.
- **The limit of items also applies to Joomla articles** in `/llms.txt`; they were always cut at 150.

### 🧹 Changes

- The setting *Show Description* is gone: it did nothing, because Gridbox has no element of that kind.

### ⬆️ Update

- If an entry in *Exclude URLs from /llms.txt* was meant to cover addresses that only begin with it (`/promo` for `/promo-2026`), add `*` at its end.
- `/llms.txt` moves to its new place when it is made the next time; *Generate now* does it at once.

## 2.0.0 — 2026-12-09

### 🛠 Fixes

- **Gridbox 3: the photos of a product gallery stay in the Markdown.** Gridbox 3 marks a slideshow or carousel with a lightbox `ba-carousel-modal`, and the lightbox and overlay sections `ba-modal-backdrop` (in Gridbox 2 `ba-lightbox-backdrop`); the rule that removes modal windows removed them with all their content. They are kept, as in Gridbox 2. On a copy of a real shop (142 pages) the Markdown under Gridbox 3 lost 255 images on 80 pages; now it has the text and the frontmatter of Gridbox 2, and the same photos.
- **Gridbox 3: Show Category, Show Author and Show Date work again.** Gridbox 3 shows the category, the author and the date of a post or product (its intro and the cards of lists) as `ba-content-category`, `ba-content-author`, `ba-content-date`; switched off, these are left out too.
- **Gridbox 3: the variants of a product are a list again.** Gridbox 3 shows them as a drop-down list (`<select>`), which ran into one line ("Select M11W M20W"); each variant is now an item of a list, without the prompt "Select", as in Gridbox 2.

- **Show Category, Show Author, Show Date and Show Tags also cover the post or product itself (Gridbox 2).** They left out these data only on the cards of lists; the intro of a post or product (`intro-post-category`, `intro-post-author`, `intro-post-date`) and the Post Tags element (`ba-item-post-tags`) stayed. With Show Tags off (the default) the tags of posts are no longer in the Markdown.
- **Show Custom Fields switched off leaves out the Field and Field Group elements of Gridbox**; before, it looked for classes Gridbox does not have and removed nothing.
- **The price, code and stock of a product without them in its structured data (JSON-LD) are read from Gridbox's Add to Cart element** — the price of a sale, not the crossed-out old one; a price of 0 (on request) is no price. The classes the plugin looked for are not used by Gridbox.
- **/llms.txt with the Gridbox address mode "alias" links pages by their alias.** The plugin read a column `alias`, which Gridbox's pages do not have (`page_alias`), and made the address from the title instead.

### 🧹 Changes

- Tests: product pages in the markup of Gridbox 2 and 3 (also without JSON-LD), a Gridbox 2 slideshow with a lightbox, the settings above and the price of a sale; the editor save is named as Gridbox sends it (`editor.saveGridbox`, the same in Gridbox 2 and 3). Apart from the settings above, the Markdown of Gridbox 2 pages does not change.

## 1.8.0 — 2026-12-01

### 🛠 Fixes

- **Saving in the Gridbox editor empties the Markdown cache.** The editor saves through the site (`editor.gridboxAjaxSave`), not through the administrator, and sends no content events, so an edited price or description stayed in the cached Markdown for up to the cache time. Now a POST to Gridbox on either side empties the cache when its task changes something and the user may edit in Gridbox — when the request has ended, so a page cached while Gridbox was still saving cannot keep the old content. Look-ups of the editor, filters and sorting of the lists (no task, or a `get…`, `check…`, `load…` one) no longer empty it; before, any POST to Gridbox in the administrator did.

- **Joomla's page cache no longer answers a Markdown request with the HTML page.** With *System - Page Cache* on, a request with `Accept: text/markdown` for a page whose HTML was cached got the HTML; the page cache is now skipped for Markdown requests.

### ✨ New

- **Visits of AI bots to the HTML pages are counted** (every request of a known AI bot that does not ask for Markdown, logged before Joomla answers — also feeds and addresses that end in a redirect). Most crawlers (GPTBot, ClaudeBot, PerplexityBot) read the HTML page and never ask for Markdown, so the statistics showed a small part of their visits. Known AI bots are now logged on the HTML pages too (also those served from Joomla's page cache); the dashboard shows how many visits were Markdown and how many HTML, marks HTML visits in the list of recent requests, and counts the cache hit rate over the Markdown answers only. Browsers and unknown clients are not logged on HTML pages.
- **`.md` addresses** ([llmstxt.org](https://llmstxt.org)): the Markdown version of a page is also at its address with `.md` added — `/products/mi-3107.md`, and `/index.html.md` for the home page or an address ending with `/`. It is the same page and the same cache entry as `?output=markdown`.
- **Joomla Scheduler task** (new plugin *Task - AI Markdown for Gridbox*, switched on with its first install): the routine *AI Markdown – make /llms.txt again* in *System → Scheduled Tasks* makes the file again on time, also when every page view comes from a cache (the regeneration after the interval runs only on a page view that is not cached). It runs from the site (lazy scheduler, web cron), not from the command line: Joomla builds no links of the site there, so the task ends with a message and leaves the file as it is.
- **Saving content marks `/llms.txt` to be made again**, at the next page view and at most once an hour, instead of waiting for the interval (up to 30 days): new and renamed pages and products appear in it the same day. A failed attempt keeps the mark.

### ⚡ Performance

- The visit of a bot is written to the database after the Markdown or `/llms.txt` has been sent (PHP-FPM), not before.
- Errors of the `/llms.txt` generation are written to `administrator/logs/plg_system_aimarkdown.php`; the message pointed to the Joomla log, but Joomla stored nothing for that category.

### 🧹 Changes

- The installer refuses databases other than MySQL and MariaDB before anything is installed (the log table and its queries are MySQL only).
- `update.xml` announces the package (`pkg_aimarkdown`), not the system plugin: Joomla shows the update on the package, which is what it installs.
- Tests (`tests/run.php`, run inside a Joomla site with Gridbox): content negotiation, prices, bots, `.md` addresses, the Gridbox cache rules and the Markdown of two sample pages.

### ⬆️ Update

- Nothing to do: settings are kept, the log table gets the column `format` (visits before the update count as Markdown).
- Optional: in *System → Scheduled Tasks* add a task of the type *AI Markdown – make /llms.txt again* (e.g. every day), run by the lazy scheduler or web cron.
- If you lowered the cache time because edits in the Gridbox editor stayed in the Markdown, you can raise it again.

## 1.7.1 — 2026-10-30

### 🛠 Fixes

- **The Markdown cache ends with a scheduled publication.** The start and the end of a publication are not events (nothing is saved then), so a promotion that ended stayed in the cached pages — its own and the lists linking to it — for up to the cache time. The plugin now looks up the nearest future start or end anywhere on the site (Joomla articles: `publish_up` / `publish_down`; Gridbox pages: publication date and end of publication), empties the whole Markdown cache when that time comes and sends no longer `max-age` to browsers and proxies than the time left. The date is looked up once and kept in `administrator/cache/plg_system_aimarkdown/schedule.next` until the cache is emptied (saving content or settings does it).

### ⬆️ Update

- Nothing to do. If you lowered the cache time because of short publications, you can raise it again.

## 1.7.0 — 2026-10-30

The code of 1.6.8 under a new minor number: the administrator panel under *Components → AI Markdown for Gridbox* is a new feature, not a fix, so the version says so. Nothing else changes compared to 1.6.8.

### ⬆️ Update

- From 1.6.8: nothing to do, nothing changes.
- From 1.6.7 or earlier: read the changes of 1.6.8 below (the new panel, `/llms.txt` with only public items, the hand-made `/llms.txt` kept when the generator is switched off). Settings are kept.

## 1.6.8 — 2026-10-30

A review of the whole code (done with Codex and checked by hand) and an administrator panel that looks and works like those of MerTools and Better Search.

### ✨ Administrator panel

- **Control panel and pages of settings** under *Components → AI Markdown for Gridbox*, as in MerTools and Better Search: tiles of the parts of the settings in sections (with a dot for what is on), a status box (version, plugin, size of `/llms.txt`, visits of AI bots in 30 days), shortcuts and a reminder to check the site; every part has its own page and a submenu entry (Markdown Pages, LLMS.txt, AI Analytics). The settings are still the parameters of the plugin and are saved through Joomla's plugin model, so nothing changes for the site; the form of the plugin (*System → Plugins*) works as before. The component was a bare redirect to it until now.
- **Help (“?”) as in MerTools:** the description that sits in the tooltip is no longer shown a second time under the field; a click anywhere closes the tooltip.
- **Cards follow Atum's colours** (dark mode too): the `/llms.txt` panel, the analytics dashboard, the settings-file panel and the dashboard widget used fixed light colours and shadows; headings and buttons now follow the same hierarchy as in the sibling plugins.
- Component and widget carry the version of the package again (they stayed at 1.6.6).

### 🛠 Fixes

- **`/llms.txt` lists only what visitors can see.** An article of an unpublished or non-public category was listed, and a public menu item took the meta description of its target without checking that the target is published and public.
- **Switching `/llms.txt` off no longer deletes a file you keep by hand.** The plugin remembers the checksum of the file it wrote and removes it (when switched off, on reset or on uninstall) only if it is still that file. A file that was there before the first generation is kept in `administrator/cache/plg_system_aimarkdown/llms.original.txt` and put back when the generator is switched off or the extension is uninstalled. Files made by earlier versions are still treated as the plugin's own. An update no longer empties that folder, only the cached Markdown pages in it.
- **A stranger's request cannot empty the cache.** Any POST to `com_gridbox` in the administrator cleared the Markdown cache before the user was checked; now only a signed-in manager of Gridbox does.
- **`Accept: text/html, text/markdown;q=0`** no longer returns Markdown (`q=0` means “not acceptable”).
- **A site switched to offline** no longer serves its pages from the Markdown cache.
- **A missing `/llms.txt`** asked for directly is generated at most once an hour (as in the background), not by every request when the folder is not writable.
- **Prices such as `1,234`** (English thousands grouping) are read as 1234, not 1.234.
- **Settings file:** the export takes the settings of other pages from what is saved (a page of the panel holds only its own fields), and the import restores the rows of the own FAQ (an empty list in the file empties them).

### ⬆️ Update

- Nothing to do: settings are kept. After the update `/llms.txt` may lose items that were not public. Pages of the Markdown cache are served for up to the cache time after the end of a scheduled publication (the cache is emptied whenever content is saved, but the end date itself is not an event): lower the cache time if you plan short publications.

## 1.6.7 — 2026-10-26

The SEO audit of merserwis.pl (an agent-readiness check) found three relations of the `Link` header that point to the wrong things, a Markdown version that treats every page as a product, and an `/llms.txt` that is too big and puts services among the products.

### 🛠 Fixes

- **The `Link` header announces only what it should.** `rel="alternate"; type="text/markdown"` stays. Removed: `rel="describedby"` → `/robots.txt` (robots.txt is the site's policy, not metadata of the page) and `rel="service-desc"` → `/llms.txt` (that relation is for machine-readable API descriptions such as OpenAPI). Both files are found by their well-known names. `rel="service-doc"` (documentation of an API) is sent only when *Service Documentation Path* is set, and **the default is now empty**: earlier versions announced `/kontakt`, which on many sites is not a page at all (on merserwis.pl it redirects to the home page). A path saved in the settings stays: clear *Service Documentation Path* on the tab *Settings* if it is `kontakt`.
- **Markdown of a page that is not a product.** The seller's note above the content (“The device … (code: )”), the call below it and the seller's data in the front matter were put on every page, so a contact page or an article “was available from the official distributor” with an empty code. New setting **Where the seller's note applies** (tab *Merchant & CTA*): *Products only* (the default) or *All pages*. A site that wants the former behaviour chooses *All pages*.
- **The `type` of the front matter is true.** `product` for a product, `article` for a blog post (a `BlogPosting`, `NewsArticle`, `TechArticle` or `Article` in the page's data), `page` for the rest (it was `article` for every page). A page of the third kind has no `category` any more: the one of the first news card found on the home page was taken for its own (“category: Wydarzenia”).
- **No menu in the Markdown.** The main menu and the one-page menu of Gridbox and every element with `role="navigation"` are taken out with the header and the footer.

### ✨ Changes in /llms.txt

- **Pages left out by title.** New setting **Leave out of /llms.txt pages with a title containing** (tab *LLMS.txt*), one word per line, case-insensitive: e.g. `[ZAKOŃCZONE]` for promotions that are over but still published.
- **Gridbox apps listed first.** New setting **Gridbox apps listed first in /llms.txt**: the names of apps (e.g. *Usługi*), one per line. The pages of such an app get a section of their own, titled with the app, above the list of the most popular pages, and are not repeated in it — services are no longer lost among hundreds of products.
- **Links without generic descriptions.** When a page, category, article or menu item has no description of its own, its link had the same generic sentence of the tab *Texts for AI* (43 times in the audited file). Now the link stays without a description (`- [Title](url)`, as the format allows): the file is shorter and has no templates. New setting **Links without generic descriptions** (on by default); turn it off to bring the sentences back.

### ⬆️ Update

- The Markdown of pages that are not products loses the seller's note, the call and the seller's data after the update (see above for how to bring them back). Regenerate `/llms.txt` on the tab *LLMS.txt* to see the changes in it; to make the file much smaller, lower *Max Products / Pages in /llms.txt* and *Description length*.

## 1.6.6 — 2026-10-15

Two more ideas from the same Portuguese site (thank you again!).

### ✨ Changes

- **Main sections of `/llms.txt` with real descriptions.** A menu item now gets the meta description of the item itself (*Page Display › Meta Description*) or, when it has none, the one of the page it shows — a Gridbox page, a Gridbox category or app, a Joomla article or category. The generic text stays as the fallback.
- **Descriptions cut after the last whole word.** Descriptions in `/llms.txt` were cut in the middle of a word (“…Reserve online na Natu...”). They now end after the last whole word, with “…”. New setting *Description length* (tab *LLMS.txt*, default 130 characters, 50–500) for all descriptions of the file (categories were 120 before).
- **Markdown pages: noindex** (tab *Settings*, off by default): sends `X-Robots-Tag: noindex` with the Markdown version of a page (never with the HTML page). The Markdown version already sends a canonical `Link` header pointing at the HTML page, which is enough for search engines to treat the HTML page as the original; noindex makes it explicit.

## 1.6.5 — 2026-10-14

Changes after feedback from a Portuguese site (thank you!).

### 🐞 Fixes

- **Accents, Polish letters and curly quotes in titles.** The title in the YAML header, the `{title}` tag and the generated FAQ showed HTML entities (`Espet&#225;culo &#8220;Mil Vezes Revista&#8221;`, also `tr&#243;jfazowej` on Polish pages): the page is read with every non-ASCII character as an entity, and the JSON-LD data was not turned back. Now it is, and remaining entities in titles, brands and categories (also in `/llms.txt`) are decoded.

### ✨ Changes

- **Texts for AI in the language of the site.** The headings and fallback descriptions of `/llms.txt` (“Main sections”, “Categories”, …, “… – a page of …”) and the FAQ and downloads headings and price labels of the Markdown were fixed Polish texts. They now come from the language files: the site's default language for `/llms.txt`, the page's language for the Markdown, English where the plugin has no translation (English, German, Polish, French, Czech and Dutch are included). Each can be replaced by your own wording on the new tab **Texts for AI**. Prices use the number format of that language (`1,234.56` in English, `1 234,56` in Polish).
- **Auto-generated FAQs off by default** for new installations, and the questions are no longer about measuring instruments: the new setting **Questions and answers** offers *Neutral* (only from the product's own data — seller, price, availability, product code, brand — in the page language; a question is left out when the product has no such data), *Own* (your rows with placeholders) and *Measuring instruments* (the Polish set of the earlier versions).
- **Price of the products:** *Net – VAT added* (as before), *Gross – VAT included* (the net price is worked out) or **Final price – without VAT**: the price as it is, without net, gross or VAT labels (e.g. travel agencies under the margin scheme). The VAT rate is hidden with the final price.

### ⬆️ Update

- Nothing changes for a site after the update: the generated FAQ stays on where it was on. A site whose default language is Polish keeps the former FAQ set (*Measuring instruments*) and the former wording of the industry-specific `/llms.txt` texts in the fields of *Texts for AI* (a message says so; clear the fields for the neutral texts). Other sites get the neutral FAQ and texts in their language. The heading of the PDF downloads follows the page language too (in Polish: “Do pobrania i dokumentacja”).

## 1.6.4 — 2026-10-13

### ✨ Changes

- **Close goes to the Gridbox panel.** **Close**, **Save & Close** and **Save** then **Close** in the AI Markdown settings now go to the Gridbox panel instead of the list of plugins, as in MerTools (when Gridbox is installed; otherwise the list of plugins as before).

## 1.6.3 — 2026-10-07

### 🌍 Languages

- The administrator now ships **English (default), German, Polish, French, Czech and Dutch** — plugin settings, the `/llms.txt` panel, the AI Analytics dashboard, the dashboard widget, the menu entry and all messages. The language follows the Joomla administrator language; any other language shows English, also text by text where a translation lacks one.
- **French, Czech and Dutch** translated in full; **German and Polish** reviewed against the English texts and corrected.
- **Ukrainian removed**; its files left by earlier versions are removed on update, so those sites show English.

## 1.6.2 — 2026-10-05

### 💾 Settings file

- A new tab **Settings file** with three buttons:
  - **Export settings** downloads every setting of the form as `ai-markdown-settings-<date>.json` — **including the contents of the text fields** (excluded selectors, `/llms.txt` site title and summary, excluded URLs, merchant name, header and footer texts) and changes not saved yet.
  - **Import settings…** reads such a file and saves the settings at once (after a confirmation), then reloads the page. Only settings the plugin knows are taken; settings missing in the file stay as they are. Files of other extensions are refused.
  - **Restore defaults** brings every setting back to its default after a confirmation.
- Import and reset do what a save of the form does: the Markdown cache is cleared, the site address recorded, a switched-off `/llms.txt` removed. The visit statistics and the `/llms.txt` file are not part of the settings file.
- All three need an administrator who may edit plugins and the security token, like the other buttons of the plugin.

---

**Tested on:** Joomla 6.1.3 (Atum), PHP 8.5: update from 1.6.1; export with Polish texts, HTML and line breaks and an unsaved change; import of an edited file (values, texts, an unknown key ignored); a file of another extension refused; restore defaults (form shows the defaults after the reload); requests without an administrator session and token refused (403).

## 1.6.1 — 2026-10-02

### ❓ Help tooltips

- Every option with a description has a **“?”** beside its name. The explanation appears on hover, on keyboard focus (Tab) and on a click (it then stays open until a click elsewhere or Escape).
- It is shown by CSS next to the “?” itself, so no administrator template can move or hide it. Joomla's *Toggle Inline Help* still works.

### 🌍 Languages

- The administrator now ships **English (default), Polish, Ukrainian and German**. Spanish, French, Arabic and Chinese were removed; sites in those languages show English. Their files left by 1.6.0 are removed on update.

---

**Tested on:** Joomla 6.1.3 (Atum), PHP 8.5: tooltips with a real mouse (hover, click); update from 1.6.0 with files of a removed language present. The generated Markdown and `/llms.txt` are unchanged.

## 1.6.0 — 2026-10-02

The administrator now speaks 8 languages. This release also closes a `/llms.txt` poisoning hole, bounds the cache and the visit log, and makes the Markdown of Gridbox products more complete. **Upgrading is recommended.**

### 🌍 Administrator in 8 languages

- **English, Polish, Ukrainian, German, Spanish, French, Arabic and Chinese (Simplified).** Translated: the plugin settings, the `/llms.txt` panel, the AI Analytics dashboard, the home dashboard widget, the administrator menu entry and all messages.
- The language **follows the Joomla administrator language** automatically. For any other language, and for any text missing in a translation, **English** is used.
- Before 1.6.0 every text was fixed in the code, partly in English and partly in Polish (the dashboard widget and several messages). All of them now come from language files.
- **Right-to-left (Arabic):** addresses, IP numbers and bot names stay readable inside right-to-left tables.
- The generated Markdown and `/llms.txt` are not affected: their content language stays as it was.

### 🔒 Security

- **`/llms.txt` could be poisoned through the `Host` header.** The automatic regeneration ran in a visitor's request and built every link from that request's address. A request with a forged `Host` header at the right moment wrote a `/llms.txt` with links to another domain, served to AI crawlers until the next regeneration. Now a regeneration started by a visitor runs only on the site's own address: `$live_site` of the Global Configuration, or the address recorded when an administrator installs the update, saves the settings or clicks *Generate*.
- **Forged `Host` headers in the Markdown cache.** The cache key no longer contains the host, and the site address is stored in the cache as a placeholder. A forged host neither gets its own entry nor appears in a page other visitors get.
- **The cache could be flooded.** Every query string (`?utm_source=…`, `?x=<random>`) made a new cache file and a full page conversion. Only known parameters (Joomla and Gridbox routing, pagination, search and filters) are now part of the canonical URL and the cache key. At most 20,000 files are kept, the oldest go first.
- **The visit log had no limit.** Requests with forged user agents could grow the table without end. At most 200,000 rows are kept.
- **Proxy IP header:** with *Trust Proxy IP Headers* on, the IP is now the entry of `X-Forwarded-For` added by your own proxy (the rightmost one), not the leftmost one, which the client controls.
- **Error details:** a failed `/llms.txt` generation no longer returns database messages to the browser. The details go to the Joomla log (category `plg_system_aimarkdown`) and are shown only with *Debug System* on.
- **CSRF token in the request body**, not in the address (where it ended up in server logs).
- The **dashboard widget** is shown only to administrators who may manage extensions.
- Markdown responses send `X-Content-Type-Options: nosniff`.

### 🐛 Fixes

- **Cached Markdown outlived changes.** Unpublishing an article, restricting its access or editing a Gridbox page left the old Markdown in the cache for up to the cache lifetime (up to 7 days). Saving or changing the state of content, saving in Gridbox and saving the plugin settings now clear the Markdown cache.
- **Images were Gridbox's lazy-loading placeholder.** With Gridbox lazy loading on, every image came out as `default-lazy-load.webp`. The real address is now taken from `data-gridbox-lazyload-src` / `data-src`.
- **Product photos were missing.** The photos of a Gridbox product slideshow are CSS backgrounds and were skipped. They are now listed as images of the product.
- **A link as the brand.** When a site's structured data gives a link as the brand name (e.g. `index.php?option=com_gridbox&view=page&id=232`), the `brand` field and `{brand}` tag are now left empty instead of showing the link.
- **`/llms.txt` listed trashed, scheduled and expired Gridbox pages.** Gridbox pages are now listed only when not in the trash, already published and not ended — with dates compared in the site time zone, as Gridbox does.
- **"Main sections" of `/llms.txt` was empty on most sites.** The default menu was `main`, which on most sites is the administrator menu. The default is now *all site menus*. Updating from 1.5.x switches a site still on `main` to all site menus when the site has no site menu of that name.
- **Switching `/llms.txt` off or uninstalling left the file online.** The web server serves `/llms.txt` directly, so it stayed public. It is now removed when the generator is switched off and when the plugin is uninstalled.
- **Large stores:** the `/llms.txt` generation is no longer stopped by PHP's time limit or by the visitor closing the connection.
- A failed regular expression on a very large page no longer ends in an empty error page.
- Counts use singular and plural forms ("1 download", "2 downloads").

### ⚙️ Technical notes

- **Updating from 1.5.4 keeps all settings.** The Markdown of the tested pages is identical to 1.5.4. `/llms.txt` additionally gets its "Main sections" block.
- After updating from the command line (CLI), the site address is not known yet: the automatic regeneration of `/llms.txt` starts after the first save of the settings or a click on *Generate*.
- **No PHP warnings** with full error reporting.
- **Tested** on Joomla 6.1.3, PHP 8.5 and Gridbox 2.20.3.1, and against a saved product page of a live Gridbox store (lazy loading, product slideshow).

## 1.5.4 — 2026-09-24

### 🔄 Changed & Improved

* **New Default Gridbox URL Mode: Canonical (menu item + router):**
  * The plugin reads the site menu items that point at Gridbox. A page or category is placed under the menu item that shows its Gridbox app. For example, `https://example.com/mierniki/izolacji-1kv/sonel-mic-10` becomes `https://example.com/oferta/mierniki/izolacji-1kv/sonel-mic-10` for the store app, and blog posts go under `/blog/…`.
  * Both Gridbox menu types are recognised: **App** and **Category** (e.g. a *Gridbox » Category* item with the alias `oferta` for the store). The full category path is placed under the item, e.g. `/oferta/mierniki/mierniki-instalacji-elektrycznych/mierniki-wielofunkcyjne/metrel-mi-3136-eurotestcombo-xc-wielofunkcyjny-miernik-instalacji-elektrycznych`.
  * A Gridbox page that has its own menu item is listed with that item's URL, e.g. `/firma/kontakt`.
  * Pages from apps with no menu item keep the router path from the site root, as in 1.5.3.
  * Options: **Canonical (menu item + router)** *(Default)*, **Joomla Router (SEF)** (the 1.5.3 behaviour) and **Alias (legacy)**.

* **Automatic Migration on Update:**
  * Sites updating from 1.5.3 or older with **Joomla Router** or **Alias** selected are switched to **Canonical** once, during the update. The administrator is asked to regenerate `llms.txt`.
  * A choice made after installing 1.5.4 is respected: reinstalling or updating again never changes it.

---

### 🛠️ Fixed

* **Non-Canonical Product Links:**
  * 1.5.3 links such as `/mierniki/…` opened the right page, but its `rel="canonical"` pointed to `/oferta/mierniki/…`. AI crawlers got a URL that the page itself does not treat as canonical.
  * On a live site, 40 sampled links in the new format all returned `200`, and each page's canonical tag pointed to itself. The links were spread across the `/oferta/`, `/blog/` and `/promocje/` apps.

---

### ⬆️ Upgrade Notes

* Install `aimarkdown-1.5.4.zip` over 1.5.3. Settings are kept, apart from the one-time URL mode switch described above.
* After the update, click **Generate llms.txt** (*LLMS.txt* tab) so the file is rebuilt with the new URLs.

**Package:** `pkg_aimarkdown` 1.5.4 · `plg_system_aimarkdown` 1.5.4 · `com_aimarkdown` 1.5.4 · `mod_aimarkdown_dashboard` 1.5.4

## 1.5.2 — 2026-09-24

Security & reliability release. **Upgrading from 1.5.1 is strongly recommended.** Verified side by side against 1.5.1 on a clean **Joomla 6.1.3 / PHP 8.4 / MySQL 8.0** install (fresh install, upgrade over 1.5.1, uninstall).

---

### 🚀 Added

* **Trust Proxy IP Headers (`trust_proxy_headers`):**
  * Added an *AI Analytics* setting that controls whether the client IP is read from `CF-Connecting-IP` / `X-Forwarded-For`.
  * Default: **No** (uses `REMOTE_ADDR`). Enable it only behind Cloudflare or a trusted reverse proxy; the header value is validated as an IP address.

* **Gridbox URL Mode (`llms_gridbox_url_mode`):**
  * Added an *LLMS.txt* setting that selects how Gridbox page URLs are built in `/llms.txt`.
  * Options: **Alias** *(Default)* (the 1.5.1 behaviour, `/{alias}`) and **Joomla Router** (SEF URLs from the Joomla/Gridbox router).

* **Menu for "Main sections" (`llms_menutype`):**
  * Added an *LLMS.txt* setting that selects the menu used for the main-sections block (previously hard-coded).
  * Default: `main`.

* **Service Documentation Path (`service_doc_path`):**
  * Added a *Settings* option for the path announced as `rel="service-doc"` (previously hard-coded).
  * Default: `kontakt`. Leave empty to omit the link.

* **VAT Rate (`vat_rate`):**
  * Added a *Merchant & CTA* setting for the VAT rate used in net ⇄ gross price derivation (previously hard-coded).
  * Default: `23` %.

* **AI user agents:**
  * Added detection of `Claude-User`, `Perplexity-User`, `Meta-ExternalFetcher`, `MistralAI-User` and `DuckAssistBot`.

---

### 🔒 Security

* **Restricted Content Leaked Through the Markdown Cache:**
  * A logged-in user's Markdown response (e.g. a *Registered*-only article) was cached under the page URL, and every anonymous visitor then received it with `X-Markdown-Cache: HIT`.
  * The cache is now read and written **only for anonymous `GET`/`HEAD` requests with HTTP 200**. Responses for logged-in users are sent with `Cache-Control: private, no-store`.

* **Non-Public Content in `/llms.txt`:**
  * Articles with a non-public access level, scheduled for the future or already expired were published in `/llms.txt`, with titles and intro text.
  * Menu items and articles are now limited to **guest-visible access levels** and to the `publish_up` / `publish_down` window. Gridbox pages and categories are filtered by `access` / `page_access` when those columns exist.

* **Admin Actions Accepted `GET`:**
  * `clear_logs` and `generate_llmstxt` now require `POST`, on top of the CSRF token and the `core.edit` permission on `com_plugins`. A `GET` request now returns `403`.
  * Removed a second "clear statistics" code path that changed data and redirected while the plugin settings form was being built.

* **Spoofable Analytics IP:**
  * `CF-Connecting-IP` and `X-Forwarded-For` were trusted unconditionally. They are now read only when `trust_proxy_headers` is enabled.

* **Stronger IPv6 Anonymisation:**
  * Only the last 16 bits of an IPv6 address were masked before. The stored value is now the `/48` prefix. IPv4 is unchanged (last octet masked).

* **Safer Rendering:**
  * Exclude selectors containing quotes are no longer turned into XPath.
  * Admin dashboard values are escaped consistently with `ENT_QUOTES`.
  * CSRF tokens are embedded in JavaScript through `json_encode()`.

---

### 🔄 Changed & Improved

* **Joomla 5/6 Forward Compatibility:**
  * Replaced every `Factory::getDbo()` call with the DI container / `DatabaseAwareTrait`, and every `$app->input` with `$app->getInput()`. Both old forms are deprecated in Joomla 6 and scheduled for removal in 7.0.
  * The service provider injects the dispatcher and the database through setters, while still supporting the Joomla 5 constructor signature.
  * Removed unused imports of `Joomla\CMS\Filesystem\*`, a namespace that no longer exists in Joomla 6.

* **Non-Blocking `/llms.txt` Regeneration:**
  * Regeneration no longer runs inside a visitor's request. It now runs in `onAfterRespond`, after the page has been delivered (`fastcgi_finish_request()` on PHP-FPM).
  * Concurrent regenerations are prevented with a lock, and the file is written atomically, so bots never download a truncated `/llms.txt`.

* **Installer:**
  * **Updates no longer re-enable the plugin** or reset its ordering. This now happens only on a fresh install; a disabled plugin stays disabled after an upgrade.
  * **Narrower cache clearing.** The installer no longer wipes the entire site and administrator cache or resets the whole OPcache, which affected other extensions and sites in the same PHP pool. It clears only the plugin cache, Joomla's page cache and the plugin's own OPcache entries.
  * **Uninstall cleans up.** It drops `#__aimarkdown_logs` and the plugin cache folder.
  * Minimum requirements are enforced: **PHP 8.2** and **Joomla 5.0**.
  * A failure to create the log table shows a warning instead of failing silently.

* **Cache Hygiene:**
  * Cache entries are written atomically (temp file + rename).
  * Expired entries are purged; previously every URL/config variant stayed on disk forever.
  * `libxml` error handling is restored after conversion.

* **Richer Markdown Structure:**
  * Ordered lists are numbered (`1.`, `2.`, …).
  * `<pre>` becomes fenced code and `<code>` becomes inline code.
  * Empty headings are dropped.
  * Relative links, images and PDF URLs are made absolute. Lazy-loaded images (`data-src`) are supported and `data:` images are skipped.

* **Database & Performance:**
  * Log timestamps are stored in **UTC** (`Factory::getDate()`) instead of the database server's `NOW()`, and displayed in the administrator's time zone.
  * Removed the MySQL-only `DATE_SUB(NOW(), …)` from queries.
  * The dashboard module and the settings dashboard use a single aggregated query for their counters (previously 3–4 queries).
  * `TRUNCATE` falls back to `DELETE` when the database user lacks the `DROP` privilege.
  * Stored URL and user agent are truncated in a UTF-8-safe way (`mb_strcut`).

* **`/llms.txt` Defaults:**
  * The default title is the **Site Name** from Global Configuration, instead of the hard-coded "Merdroid".

---

### 🛠️ Fixed

* **Gridbox Tabs and Accordions Never Unrolled:**
  * The XPath queries used `.*//…`, which XPath 1.0 reads as "context node *multiplied by* …", not as a path, so the whole union query failed.
  * Tab titles and accordion headings are now emitted as `### Heading` sections, as documented.

* **Text Containing `<` Was Deleted:**
  * A final `strip_tags()` removed technical content such as `<50 V` up to the next `>`. The call was removed, because the converter already produces plain text.
  * FAQ answers from JSON-LD are HTML-decoded **after** tag stripping, so `&lt;50 V` survives.

* **Wrong B2B Prices:**
  * Gridbox formats prices with non-breaking spaces, so `1&nbsp;234,56 zł` was read as **1.00**. Thousand separators (`1.234,56`, `1,234.56`) were also misparsed, and a missing number produced a price of `0.00`.
  * A dedicated price parser now handles non-breaking and thin spaces. Zero prices are ignored, and a net or gross value found on the page is no longer overwritten by the fallback calculation.

* **JSON-LD Ignored:**
  * The FAQ was ignored when the JSON-LD was a top-level array or `@type` was an array, and the plugin generated a synthetic FAQ instead.
  * JSON-LD is now parsed once per page and supports `@graph`, top-level arrays and array `@type`. Non-string values (e.g. a `Brand` object) no longer cause a `TypeError`.
  * Product metadata: `AggregateOffer.lowPrice` is used when `price` is missing, `http://schema.org/` availability URLs are normalised like `https://` ones, and `mpn` is used as a fallback for `sku`.

* **Query String Ignored by the Cache:**
  * `?page=2`, filters and non-SEF URLs (`index.php?option=…&id=…`) overwrote each other's cache entry.
  * The canonical URL, cache key and alternate link now include the normalised query string. The `output` / `markdown` switches are ignored and the parameters are sorted.

* **Wrong HTTP Status Codes:**
  * Every `HEAD` request returned `200 OK`, including URLs that do not exist, because the plugin closed the application before routing. `HEAD` is now handled by Joomla, so a `404` stays `404`.
  * The Markdown response always returned `200`. It now keeps the status set by the component.

* **Non-HTML Responses Modified:**
  * JSON, RSS, XML and raw responses are now left alone.
  * The plugin no longer sends a raw `Content-Type: text/html`, and the `Link` header is no longer sent twice.
  * `<link rel="alternate">` is inserted once, before the first `</head>`. Before, the check was case-insensitive while the replacement was case-sensitive, and every `</head>` string in the body was replaced.

* **Broken `/llms.txt` URLs:**
  * Links were built as `root + '/' + alias`, which returned `404` for most Joomla URLs. Menu items and articles are now routed through the Joomla router.
  * The home menu item points to the site root.
  * Separators, headings, URL and alias menu items are skipped.
  * `/llms.txt` is detected relative to the site root, so it also works for Joomla installed in a sub-folder, and root-relative paths no longer duplicate that sub-folder.

* **`/llms.txt` Rebuilt on Every Page View:**
  * If the web root was not writable, the whole generator (dozens of queries) ran on **every page view**. Attempts are now throttled to one per hour.

* **Layout of Nested Blocks:**
  * Headings from nested `<div>` blocks (all of Gridbox) were glued to the preceding text (`…text. ### Heading`). Block containers now keep paragraph breaks.
  * Leading indentation from the HTML source is trimmed, because 4+ spaces turned lines into Markdown code blocks. Fenced code is left untouched.

* **Smaller Fixes:**
  * PDF downloads are collected from the cleaned content only, no longer from the header, footer or menus.
  * Tab and accordion titles containing `&` are no longer double-escaped.
  * Markdown link text and URLs are escaped (`[`, `]`, spaces, parentheses).
  * YAML front matter strips control characters that are invalid in double-quoted scalars.
  * `/llms.txt` link titles are escaped, descriptions are HTML-decoded, and the reported file size is exact.
  * Plugin ID lookups also filter on `folder = system`.
  * User agent detection checks Opera before Chrome.

---

### ⬆️ Upgrade Notes

* Install `aimarkdown-1.5.2.zip` over 1.5.1. Settings are kept, and the Markdown cache is cleared automatically.
* **Behind Cloudflare or a reverse proxy:** enable *AI Analytics → Trust Proxy IP Headers*. Otherwise the proxy's address is logged.
* **Gridbox pages whose URLs are not `/{alias}`:** switch *LLMS.txt → Gridbox URL Mode* to **Joomla Router**.
* Log rows written by 1.5.1 used the database server's local time. Rows written from now on are UTC.

**Package:** `pkg_aimarkdown` 1.5.2 · `plg_system_aimarkdown` 1.5.2 · `com_aimarkdown` 1.5.2 · `mod_aimarkdown_dashboard` 1.5.2

## 1.5.1 — 2026-09-23

### 🚀 Added

* **Popularity-Based Content Prioritization (`llms_sort_by`):**
  * Added a setting allowing products (`#__gridbox_pages`) and articles (`#__content`) in `/llms.txt` to be ordered by **page impressions / view counts (`hits` / `views`)**.
  * Ensures that top-selling, most viewed, and highest-priority items are placed at the top of the `/llms.txt` file for LLM context windows.
  * Options: **Most Popular (By Views / Hits)** *(Default)* and **Newest First (By ID / Date)**.
  * Section title dynamically adjusts to `## Najpopularniejsze produkty i aparatura pomiarowa` when popularity sorting is active.

* **Configurable Catalog Link Limit (`llms_max_items`):**
  * Added an administrative setting to manage the total number of items indexed in `/llms.txt`:
    * `500` – Fast & Curated (Recommended by llmstxt.org)
    * `750` – Medium *(Default)*
    * `1000` – Extended
    * `2000` – Large
    * `0` – All Items (No Limit / 100% database catalog dump)

---

### 🔄 Changed & Improved

* **Three-Tier Category Description Resolution:**
  * **Tier 1:** Prioritizes authentic category `meta_description` or `description` stored in Gridbox.
  * **Tier 2:** Automatically generates unique, contextual descriptions incorporating the specific category title if no description is set.
  * **Tier 3:** Clean, token-efficient link formatting adhering to the [llmstxt.org](https://llmstxt.org) specification.
* **Token Optimization & Signal-to-Noise Ratio:**
  * Drastically reduced redundant token usage by eliminating static boilerplate sentences across dozens of category links.

---

### 🛠️ Fixed

* **Identical Category Link Descriptions:**
  * Fixed an issue where all Gridbox categories were outputting the same repetitive placeholder string (`: Kategoria projektów i materiałów.`).
* **Hardcoded Link Limit:**
  * Removed the hardcoded SQL `setLimit(500)` ceiling on Gridbox pages, allowing stores with thousands of products to index their entire catalog without truncation.

## 1.5.0 — 2026-09-23

### 🚀 Added

* **Standardized `/llms.txt` Domain Generator (llmstxt.org Specification):**
  * **Specification Compliance:** Generates and maintains a standardized `/llms.txt` Markdown file in the site root directory according to the [llmstxt.org](https://llmstxt.org) standard (H1 site title, blockquote summary, H2 structured sections).
  * **Comprehensive Content Extraction:** Gathers Core Pages (Joomla menu), Gridbox Categories, and all Gridbox items across apps (Case Studies, Tools, Blog posts, Store products, and Single Pages), plus standard Joomla articles (`#__content`).
  * **On-Demand Generation Interface (`src/Field/LlmsField.php`):** Added a dedicated **LLMS.txt** admin tab with a real-time AJAX generation button, animated progress bar, status indicators, file size, live link counter, and direct "View /llms.txt" preview button.
  * **Automated Background Scheduler:** Automated regeneration with configurable intervals: Every 12 Hours, Every 24 Hours (Daily), Every 5 Days, Every 15 Days, and Every 30 Days.
  * **URL Blacklist / Exclusion List:** Added multi-line textarea (`llms_exclude_urls`) to filter out specific URLs or paths (e.g., `/cart`, `/privacy-policy`, `/login`).
  * **Direct Routing & RFC 8288 Discovery:** Serves `/llms.txt` requests dynamically with `Content-Type: text/markdown` and advertises the file to crawlers via `Link: </llms.txt>; rel="service-desc"`.
  * **Disabled by Default:** The setting `enable_llmstxt` defaults to `0` (Off) for user safety.

* **Dedicated `/llms.txt` AI Crawler Analytics:**
  * Added a dedicated card to the **AI Analytics** dashboard tab tracking crawlers fetching `/llms.txt`.
  * Displays 30-day `/llms.txt` download volume, percentage distribution by bot with progress bars, and recent request logs (timestamp, bot name, masked IP).

* **Hybrid Product FAQ Engine (Human-Written Priority + Auto Fallback):**
  * **Schema.org & HTML Extraction:** Automatically detects and extracts custom FAQ data from Schema.org `FAQPage` JSON-LD (`mainEntity`) and `<details><summary>` markup already placed in product descriptions.
  * **HTML Clutter Purging:** Automatically strips raw `<details>`, `<summary>`, and `<h2>FAQ...</h2>` markup from the DOM, replacing them with a standardized, clean Markdown structure (`## Najczęściej zadawane pytania (FAQ)` with `### Question` and answer paragraphs).
  * **Contextual Fallback Generator:** When a product lacks a custom FAQ, the engine dynamically generates targeted Q&A pairs based on product attributes (official distribution warranty, calibration laboratory certificates, 24–48h delivery, and industry compliance).
  * **Configuration Toggles:** Added `enable_faq` (toggle) and `auto_generate_faq` (toggle, default: enabled).

* **B2B Price Anchoring (Explicit Netto / Brutto & VAT Separation):**
  * **Tax Discrimination:** Extracts both Net and Gross prices from Gridbox elements and Schema.org offers to prevent LLM price hallucinations with European/Polish VAT.
  * **Automated Calculation Fallback:** If only one rate is provided, the engine calculates the missing Net or Gross price using standard 23% VAT.
  * **Human & AI-Readable Formatting:** Formats prices cleanly in text (e.g., `4 890,00 PLN netto (6 014,70 PLN brutto, 23% VAT)`).
  * **Structured YAML Metadata:** Injects `price_net`, `price_gross`, `currency`, and `vat_rate` into YAML Frontmatter.
  * **New Dynamic CTA Tags:** Added `{price_net}` and `{price_gross}` placeholders for Merchant CTA templates.

* **Automated Blockquote Formatting for Merchant Header:**
  * The Header Authority Note (`merchant_header_text`) now automatically prefixes all content lines with Markdown blockquote syntax (`>`), removing the need to type it manually while preventing accidental double-quoting.

---

### 🔄 Changed & Improved

* **Default Author Visibility:**
  * Changed the default value of the `show_author` setting from `0` (No) to `1` (Yes) in `aimarkdown.xml` and runtime defaults.
* **Placeholder Hints Instead of Hardcoded Defaults:**
  * Replaced hardcoded default values across the **Merchant & CTA** and **LLMS.txt** tabs with clean placeholder hints (`hint="..."`), ensuring fields start empty until explicitly configured.
* **Simplified Analytics Status Badge:**
  * Removed the `(~15ms)` latency label from the cache indicator in the analytics dashboard, leaving a clean, compact `HIT` badge.
* **English Localization for Analytics UI:**
  * Standardized all newly added `/llms.txt` analytics elements, dashboard cards, and column headers into clean English.

---

### 🛠️ Fixed

* **Gridbox Schema Compatibility (`p.alias` SQL Error):**
  * Fixed an SQL error when generating `/llms.txt` on setups where `#__gridbox_pages` does not contain an `alias` column by dynamically inspecting table columns before querying.
* **Non-Product Gridbox Apps Indexing:**
  * Removed the restrictive `page_category = 'product'` SQL filter in `/llms.txt`, ensuring all Gridbox apps (Case Studies, Tools, Blog posts, Single Pages) are fully captured and indexed.
* **FAQ Content Duplication:**
  * Resolved an issue where existing HTML `<details>` and summary headings were duplicated inside the main body when parsing Gridbox descriptions.
* **Obsolete File Auto-Cleanup:**
  * Added automated removal of the legacy field file (`src/Field/LlmsGeneratorField.php`) during installation and updates via `script.php`.

## 1.4.1 — 2026-09-22

### 🚀 Added
* **Merchant Authority Injection & Custom CTA:**
  * Added a dedicated **Merchant & CTA** configuration tab in the plugin settings.
  * **Header Authority Note (Above Content):** Injects customizable distributor credentials, official partnership notices, and E-E-A-T trust signals directly below the YAML Frontmatter.
  * **Footer CTA & Ordering Details (Below Content):** Injects comprehensive ordering guidelines, contact info, lab calibration options, and direct purchase links at the bottom of the Markdown output.
  * **Dynamic Placeholder Tag Engine:** Automatically replaces variables in header and footer templates with actual page and product data:
    * `{title}` – Product / page title
    * `{sku}` – Catalog code / SKU number
    * `{price}` – Current price
    * `{currency}` – Currency (e.g., PLN, EUR)
    * `{availability}` – Stock status (e.g., InStock)
    * `{brand}` – Manufacturer / brand name
    * `{category}` – Category hierarchy
    * `{url}` – Fully qualified canonical URL
  * **Dynamic Tags Legend & GEO Guide:** Added an interactive, educational in-panel information box explaining Generative Engine Optimization (GEO) and providing ready-to-use template examples.
  * **YAML Frontmatter Seller Metadata:** Automatically enriches the frontmatter block with `seller` and `seller_type` attributes to explicitly establish merchant authority for LLMs (SearchGPT, Claude, Perplexity).

* **Joomla Package Architecture (`pkg_aimarkdown`):**
  * Converted the distribution model into an all-in-one native Joomla Package (`pkg_aimarkdown.xml`).
  * Bundles the system plugin, admin sidebar menu component, and dashboard module into a single atomic `.zip` installer.

* **Administrator Sidebar Menu Shortcut (`com_aimarkdown`):**
  * Added a native administrator proxy component (`com_aimarkdown`) that registers **AI Markdown for Gridbox** directly into the Joomla sidebar menu under **Components** with a dedicated robot icon (`class:robot`).
  * Provides one-click access to plugin configuration, custom exclusions, and analytics without searching through the Plugin Manager.

* **Home Dashboard Monitor Widget (`mod_aimarkdown_dashboard`):**
  * Added an administrator module for the Joomla 6 / Joomla 5 Home Dashboard (`cpanel` position).
  * Displays live AI crawler metrics directly on the welcome screen:
    * Visits in the last 24 hours.
    * 30-day cumulative AI traffic.
    * Cache Hit Rate percentage (`HIT` vs. `MISS`).
    * Name and timestamp of the most recent AI crawler visit.
    * Direct "Settings" shortcut button.

---

### 🔄 Changed & Improved
* **Extension Structure Modernization:**
  * Refactored menu integration and dashboard widgets out of procedural script hacks into standalone, native Joomla extensions managed by the package installer.
  * Cleaned manifest `<files>` declarations to prevent installer source copy errors.

---

### 🛠️ Fixed
* **Admin Sidebar Menu Display in Joomla 6:**
  * Resolved an issue where plugin-based menu injections were filtered out by Joomla's `mod_menu` query, which strictly requires extensions linked in the Components sidebar to be registered with `type = 'component'`.
* **Default Merchant Authority Injection & Custom CTA:**
  * Remove ‘Merserwis’ and ‘Laboratorium...’ as default options and leave them as example options.

## 1.3.3 — 2026-09-21

### 🚀 Added
* **Dynamic Client Identification (`Other: [Client Name]`):**
  * Replaced the generic fallback label (`Other AI / Custom Client`) with intelligent User-Agent parsing.
  * Captures and formats non-standard AI bots, CLI scrapers, and browsers as `Other: [Client]` (e.g., `Other: curl/8.4.0`, `Other: python-requests/2.31.0`, `Other: Chrome Browser`, `Other: DuckDuckBot`).
* **Expanded AI Crawler Patterns:**
  * Added detection signatures for OpenAI's dedicated SearchGPT crawler (`OAI-SearchBot`), Anthropic's search agent (`Claude-Search`), and Timpi search engine (`Timpibot`).
* **Interactive Analytics UI:**
  * URLs in the **Top Pages Crawled by AI** and **Latest AI Requests** tables are now clickable hyperlinks (`target="_blank"`), allowing administrators to quickly inspect the exact pages analyzed by bots.

---

### 🛠️ Fixed
* **Cleaning up AI bot statistics**
* **Cloudflare True Client IP Resolution:**
  * Fixed an issue where all visits logged Cloudflare's reverse-proxy IP addresses (`172.70.x.x`). The plugin now prioritizes `HTTP_CF_CONNECTING_IP` and `HTTP_X_FORWARDED_FOR` before falling back to `REMOTE_ADDR`.
* **PHP 8.5 DOM Traversal Fatal Error:**
  * Fixed a potential fatal error in `unrollGridboxAccordions()` by ensuring `instanceof \DOMElement` is verified before calling `getAttribute('class')`, preventing calls to undefined methods on `DOMDocument` or root text nodes.
* **Vary Header Compression Loss:**
  * Fixed an issue where `header('Vary: Accept')` replaced existing server headers, which could strip `Vary: Accept-Encoding` and disable Gzip/Brotli compression in reverse proxies. Now uses `header('Vary: Accept', false)` to preserve upstream compression rules.
* **YAML Frontmatter Syntax Corruption:**
  * Fixed a bug where titles or categories containing unescaped line breaks (`\n`) or unescaped double quotes broke YAML parsers. Added strict whitespace normalization and quote escaping (`\\\\`, `\"`).
* **PDF URL Parsing for Hashes & Protocol-Relative Paths:**
  * Extended the PDF link detector to capture URLs with hash fragments (e.g., `document.pdf#page=2`) and properly resolve protocol-relative URLs (`//cdn.example.com/...`).

---

### 🔄 Changed & Improved
* **Automatic Cache Invalidation on Settings Change:**
  * The cache key now incorporates an 8-character hash of the active plugin configuration (`$configSignature`). Saving changes in the plugin settings (e.g., toggling Frontmatter, modifying custom exclude selectors) now immediately invalidates old cache files without requiring a manual cache purge.
* **Enhanced Access Control:**
  * Added permission validation (`core.edit` on `com_plugins`) in `AnalyticsField.php` to ensure only authorized administrators can view or trigger the log truncation action.

## 1.3.2 — 2026-09-21

### 🚀 Added
* **Clear Statistics Action:**
  * Added a dedicated **"Clear Statistics"** button directly to the AI Analytics dashboard in the Joomla backend.
  * Implemented secure database log truncation (`TRUNCATE` / `DELETE` on `#__aimarkdown_logs`) protected by native Joomla CSRF session tokens and a JavaScript confirmation prompt.
* **Configurable Analytics Display Limit:**
  * Added the `analytics_display_limit` parameter in the plugin configuration (`aimarkdown.xml`) with selectable values: **5, 10 (Default), 15, 30**.
  * Dynamically controls the number of rows shown in:
    * **Top Pages Crawled by AI** list.
    * **Latest AI Requests** inspection table.
* **Extension Project Homepage in Update Manager (`<infourl>`):**
  * Added the `<infourl>` tag to the update manifest (`update.xml`) pointing to `https://github.com/merserwis/plg_system_aimarkdown/`.
  * Administrators can now click "More Info" directly from the Joomla Update Manager (**System → Update → Extensions**) to visit the official GitHub repository.
* **In-Panel Support & Info Banner:**
  * Added an informational card in the plugin configuration settings linking to the GitHub repository, maintainer contact email (`a.blazewicz@merserwis.pl`), and license terms.
* **AGPL-3.0 License & Contact Metadata:**
  * Formally declared `AGPL-3.0-or-later` in `aimarkdown.xml` and in all PHP source file DocBlocks (`AiMarkdown.php`, `AnalyticsField.php`, `provider.php`, `script.php`).
  * Added official maintainer email (`a.blazewicz@merserwis.pl`) and copyright notice.

---

### 🔄 Changed & Improved
* **Token Counter Header Normalization (`x-markdown-tokens`):**
  * Verified and standardized the token estimation header to lowercase **`x-markdown-tokens`** across both **Cache HIT** and **Cache MISS** execution paths, complying with HTTP/2, HTTP/3, and Cloudflare AI Crawl Control specifications.
* **Update Server Endpoint Migration:**
  * Switched the live update server endpoint to the official GitHub Raw path:
    `https://raw.githubusercontent.com/merserwis/plg_system_aimarkdown/refs/heads/main/update.xml`

---

### 🔒 Security
* Enforced strict CSRF token validation (`Session::checkToken('get')`) before allowing database logs to be purged via the administrator interface.

## 1.3.1 — 2026-09-21

- Change update url

## 1.3.0 — 2026-09-21

- Local AI Bot Visit Analytics (Privacy-First Dashboard)
- Universal PDF Documentation & Datasheet Prioritization
- Balbooa Gridbox Tab & Accordion Unrolling
- Custom Exclude Selectors (No-Code Filtering)
