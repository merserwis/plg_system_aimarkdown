<?php
namespace Merserwis\Plugin\System\AiMarkdown\Extension;

defined('_JEXEC') or die;

use Joomla\CMS\Access\Access;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Language\LanguageFactoryInterface;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Content\Site\Helper\RouteHelper;
use Joomla\Database\DatabaseAwareInterface;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\SubscriberInterface;
use Joomla\Http\HttpFactory;

/**
 * Main plugin class providing clean, cached Markdown negotiation with B2B Price Anchoring,
 * YAML Frontmatter, Hybrid FAQ Extraction/Generation, Merchant Authority Injection,
 * Tab/Accordion unrolling, PDF prioritization, and local AI analytics.
 */
final class AiMarkdown extends CMSPlugin implements SubscriberInterface, DatabaseAwareInterface
{
    use DatabaseAwareTrait;

    /** Minimum pause between two failed/attempted background /llms.txt regenerations. */
    private const LLMS_RETRY_SECONDS = 3600;

    /** Query parameters that only switch the output format and must not split the cache. */
    private const FORMAT_PARAMS = ['output', 'markdown'];

    /**
     * Query parameters that can change a page (Joomla core, Gridbox, pagination, search). Others
     * (utm_*, fbclid, random values) are left out of the canonical URL and the cache key, so a
     * visitor cannot fill the cache with endless variants of one page. More: setting "Extra query
     * parameters".
     */
    private const QUERY_PARAMS = ['option', 'view', 'layout', 'id', 'catid', 'Itemid', 'app', 'category', 'tag', 'author',
        'page', 'start', 'limitstart', 'limit', 'query', 'search', 'searchword', 'q', 'lang', 'format', 'filter_tag', 'year', 'month'];

    /** At most this many Markdown files in the cache; the oldest go first. */
    private const CACHE_MAX_FILES = 20000;

    /** At most this many rows in the visit log; the oldest go first. */
    private const LOG_MAX_ROWS = 200000;

    /** A missing .txt file asked for by the plugin itself: answered only when the web server sends such addresses to Joomla. */
    private const LLMS_CHECK_FILE = 'aimarkdown-check.txt';

    /** A space put around an inline element by parseNode(): dropped before punctuation (see normalizeWhitespace()). */
    private const SOFT_SPACE = "\x01";

    /** Put before an index (sub, sup) by parseNode(): it stays next to what it belongs to, "**mm**²". */
    private const GLUE = "\x02";

    /** A table cell is being converted: images and headings stay on the line. */
    private bool $inTableCell = false;

    /** Placeholder of scheme://host:port inside cached Markdown (restored on reading). */
    private const HOST_PLACEHOLDER = "\0aimd-host\0";

    /** Set in onAfterInitialise, executed in onAfterRespond (after the visitor got the page). */
    private bool $llmsRegenerationDue = false;

    /** Parsed JSON-LD objects of the page being converted (parsed once, used by FAQ + metadata). */
    private array $jsonLdItems = [];

    /** Language of the texts written for AI models now ('' = the default language of the site). */
    private string $contentTag = '';

    /** Languages of those texts, by tag. */
    private array $botLanguages = [];

    public static function getSubscribedEvents(): array
    {
        return [
            'onAfterInitialise' => 'onAfterInitialise',
            'onAfterRender'     => 'onAfterRender',
            'onAfterRespond'    => 'onAfterRespond',
            // cached Markdown must not outlive an unpublished or restricted page, nor old settings
            'onContentAfterSave'   => 'onContentChanged',
            'onContentChangeState' => 'onContentChanged',
            'onContentAfterDelete' => 'onContentChanged',
            'onExtensionAfterSave' => 'onExtensionAfterSave',
            // Joomla's page cache keys pages by address only: it would answer a Markdown request with HTML
            'onPageCacheSetCaching' => 'onPageCacheSetCaching',
        ];
    }

    public function onAfterInitialise(): void
    {
        $app = $this->getApplication();

        // emptied when the request has ended (also after Gridbox's exit): a page cached while Gridbox
        // was still saving would keep the old content for the whole cache time
        if ($this->isGridboxChange()) {
            register_shutdown_function(function (): void {
                $this->purgeAllCache();
                $this->markLlmsStale();
            });
        }

        // 1. Obsługa zaplecza administratora
        if ($app->isClient('administrator')) {
            $this->handleAdministratorRequest();
            return;
        }

        if (!$app->isClient('site')) {
            return;
        }

        // 2. Obsługa bezpośredniego zapytania o /llms.txt z logowaniem analityki
        if ((bool) $this->params->get('enable_llmstxt', 0) && $this->isRootFileRequest(self::LLMS_CHECK_FILE)) {
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            echo self::LLMS_CHECK_FILE;
            $app->close();
        }
        if ($this->isRootFileRequest('llms.txt')) {
            if ((bool) $this->params->get('enable_llmstxt', 0)) {
                $this->serveLlmsTxt();
            }
            return;
        }

        $this->routeMarkdownSuffix();

        // 3. Automatyczne generowanie /llms.txt: tylko zaznaczamy, praca odbywa się w onAfterRespond
        if ((bool) $this->params->get('enable_llmstxt', 0)) {
            $this->llmsRegenerationDue = $this->isLlmsRegenerationDue() && $this->isTrustedHost();
        }

        // 4. Standard HTML (and HEAD) requests are rendered by Joomla; headers are added in onAfterRender
        if (!$this->isMarkdownRequested()) {
            // most AI crawlers read the HTML page: their visits are counted too (known bots only, logged
            // here because a page served from Joomla's page cache never reaches onAfterRender)
            if (in_array($app->getInput()->getMethod(), ['GET', 'HEAD'], true) && !str_starts_with($this->detectAiBot($app->getInput()->server->getString('HTTP_USER_AGENT', '')), 'Other: ')) {
                $this->logAiVisit($this->getCleanCanonicalUrl(), 0, 'html');
            }

            return;
        }

        // 5. Markdown requests: serve from cache (guests only - see isCacheableRequest())
        // (a site switched to offline must not keep serving its pages from the cache)
        if (!(bool) $this->params->get('enable_cache', 1) || !$this->isCacheableRequest() || $app->get('offline')) {
            return;
        }

        $canonicalUrl   = $this->getCleanCanonicalUrl();
        $cachedMarkdown = $this->getCache($this->getCacheKey($canonicalUrl));

        if ($cachedMarkdown !== null) {
            $this->emitMarkdown($canonicalUrl, 'HIT', $cachedMarkdown, 200, true);
        }
    }

    public function onAfterRender(): void
    {
        $app = $this->getApplication();

        if (!$app->isClient('site')) {
            return;
        }

        // Only HTML documents are touched: JSON/XML/RSS/raw responses (com_ajax, feeds, sitemaps) stay intact
        $document = $app->getDocument();
        if (!$document || $document->getType() !== 'html') {
            return;
        }

        $canonicalUrl = $this->getCleanCanonicalUrl();

        // 1. Standard HTML response
        if (!$this->isMarkdownRequested()) {
            $app->setHeader('Vary', 'Accept', false);

            if ((bool) $this->params->get('show_alternate_link', 1)) {
                $this->addDiscoveryHeaders();

                $body = $app->getBody();
                $pos  = stripos($body, '</head>');
                if ($pos !== false) {
                    $linkTag = '    <link rel="alternate" type="text/markdown" href="'
                        . htmlspecialchars($this->getAlternateUrl(), ENT_QUOTES, 'UTF-8') . '">' . "\n";
                    $app->setBody(substr_replace($body, $linkTag, $pos, 0));
                }
            }
            return;
        }

        $html = trim($app->getBody());
        if ($html === '') {
            return;
        }

        $status    = $this->getResponseStatus();
        $cacheable = $status === 200 && $this->isCacheableRequest();

        // 2. Convert generated HTML into clean Markdown with B2B Pricing, FAQ & Frontmatter
        $markdown = $this->convertToMarkdown($html, $canonicalUrl);

        // 3. Save to cache (only successful guest responses)
        if ($cacheable && (bool) $this->params->get('enable_cache', 1)) {
            $this->setCache($this->getCacheKey($canonicalUrl), $markdown);
        }

        // 4. Send HTTP headers and the Markdown, then log the visit
        $this->emitMarkdown($canonicalUrl, 'MISS', $markdown, $status, $cacheable);
    }

    /**
     * Background /llms.txt regeneration, executed after the response was sent to the visitor.
     */
    public function onAfterRespond(): void
    {
        if (!$this->llmsRegenerationDue) {
            return;
        }

        $this->llmsRegenerationDue = false;

        $this->finishResponse();
        $this->generateLlmsTxtFile();
    }

    /** Releases the visitor's connection (PHP-FPM); skipped in debug mode so the debug console is not cut off. */
    private function finishResponse(): void
    {
        if (function_exists('fastcgi_finish_request') && !(\defined('JDEBUG') && JDEBUG)) {
            @fastcgi_finish_request();
        }
    }

    public function onContentChanged(): void
    {
        $this->purgeAllCache();
        $this->markLlmsStale();
    }

    /**
     * Gridbox saves its pages and products through its own requests, without content events: the
     * editor through the site (editor.saveGridbox in Gridbox 2 and 3), the lists through the administrator. A POST to
     * Gridbox from a user who may edit there changes content, unless its task only reads (look-ups of
     * the editor, filters and sorting of the lists send no task or a get/check/load… one). A visitor's
     * POST (ratings, comments, the cart) never does: a stranger must not be able to empty the cache.
     */
    private function isGridboxChange(): bool
    {
        $app   = $this->getApplication();
        $input = $app->getInput();
        if ($input->getCmd('option') !== 'com_gridbox' || $input->getMethod() !== 'POST') {
            return false;
        }

        $task   = strtolower($input->getCmd('task', ''));
        $method = substr((string) strrchr('.' . $task, '.'), 1);
        if ($method === '' || preg_match('/^(get|check|load|render|fetch|search|export|download|show|display|preview|request|reload)/', $method)) {
            return false;
        }

        // no CSRF token is checked: Gridbox sends none with its saves (and the worst is an empty cache)
        $actor = $app->getIdentity();
        if (!$actor || $actor->guest) {
            return false;
        }
        foreach (['core.manage', 'core.edit', 'core.edit.own', 'core.create', 'core.edit.state', 'core.delete'] as $action) {
            if ($actor->authorise($action, 'com_gridbox')) {
                return true;
            }
        }

        return false;
    }

    /** No page cache for a Markdown request (an .md address, ?output=markdown or Accept: text/markdown). */
    public function onPageCacheSetCaching($event): void
    {
        if (!$this->isMarkdownRequested()) {
            return;
        }
        if (method_exists($event, 'addResult')) {
            $event->addResult(false);
        } else {
            $event->setArgument('result', array_merge((array) $event->getArgument('result', []), [false]));
        }
    }

    /** Content changed: /llms.txt is made again at the next regeneration window (at most once an hour). */
    private function markLlmsStale(): void
    {
        if ((bool) $this->params->get('enable_llmstxt', 0)) {
            @touch(self::llmsDir() . '/llms.stale');
        }
    }

    /** Settings saved: the site address is recorded, the cache cleared, a disabled /llms.txt removed. */
    public function onExtensionAfterSave($event): void
    {
        $args    = method_exists($event, 'getArguments') ? $event->getArguments() : [];
        $context = $args['context'] ?? $args[0] ?? '';
        $table   = $args['subject'] ?? $args['item'] ?? $args[1] ?? null;
        if ($context !== 'com_plugins.plugin' || !is_object($table) || ($table->element ?? '') !== 'aimarkdown') {
            return;
        }

        $this->recordSiteBase();
        $this->purgeAllCache();

        $params = json_decode((string) ($table->params ?? ''), true);
        if (is_array($params) && empty($params['enable_llmstxt'])) {
            // switched off means removed (our own file only)
            $this->removeOwnLlmsFile();
        }
    }

    private function handleAdministratorRequest(): void
    {
        $app   = $this->getApplication();
        $input = $app->getInput();

        $action = $input->getCmd('aimarkdown_action', '');
        if (!in_array($action, ['generate_llmstxt', 'clear_logs', 'settings_export', 'settings_import', 'settings_reset'], true)) {
            return;
        }

        // AJAX actions change state: POST + CSRF token + permission are all required
        $user    = $app->getIdentity();
        $allowed = $input->getMethod() === 'POST'
            && $user
            && $user->authorise('core.edit', 'com_plugins')
            && Session::checkToken('request');

        $this->loadLanguage();
        if (!$allowed) {
            $this->sendJson(['success' => false, 'message' => Text::_('PLG_SYSTEM_AIMARKDOWN_AJAX_UNAUTHORIZED')], 403);
        }

        if ($action === 'generate_llmstxt') {
            $this->recordSiteBase();
        }
        $this->sendJson(match ($action) {
            // the plugin serves the file only with the saved setting on
            'generate_llmstxt' => (bool) $this->params->get('enable_llmstxt', 0) ? $this->generateLlmsTxtFile()
                : ['success' => false, 'message' => Text::_('PLG_SYSTEM_AIMARKDOWN_TASK_LLMS_DISABLED')],
            'settings_export'  => $this->exportSettings((array) $input->post->get('jform', [], 'array')),
            'settings_import'  => $this->importSettings((string) $input->post->get('data', '', 'raw')),
            'settings_reset'   => $this->resetSettings(),
            default            => $this->clearLogs(),
        });
    }

    // ---------------------------------------------------------------- settings file

    /**
     * Names and types of the settings a settings file carries: every field of the plugin form,
     * texts included (selectors, summaries, merchant texts), without notes and dashboards.
     *
     * @return array<string, string>
     */
    private function settingNames(): array
    {
        $xml   = @simplexml_load_file(JPATH_PLUGINS . '/system/aimarkdown/aimarkdown.xml');
        $names = [];
        foreach ($xml ? ($xml->xpath('//config/fields[@name="params"]/fieldset/field') ?: []) : [] as $field) {
            $type = strtolower((string) $field['type']);
            if (!in_array($type, ['note', 'spacer', 'help', 'llms', 'analytics', 'settingsfile'], true)) {
                $names[(string) $field['name']] = $type;
            }
        }

        return $names;
    }

    /**
     * The settings of the form (also unsaved ones) as a JSON file. Values come from the form the
     * administrator sees, so what is exported is exactly what is on the screen.
     */
    private function exportSettings(array $form): array
    {
        // the form of a page carries only that page's settings: the others come from what is saved
        $saved  = json_decode($this->savedParamsJson(), true);
        $values = array_replace(is_array($saved) ? $saved : [], isset($form['params']) && is_array($form['params']) ? $form['params'] : []);
        $params = array_intersect_key($values, $this->settingNames());
        ksort($params);

        return ['success' => true, 'name' => 'ai-markdown-settings-' . gmdate('Y-m-d') . '.json', 'data' => [
            'extension' => 'plg_system_aimarkdown', 'version' => $this->manifestVersion(), 'exported' => gmdate('c'),
            'site' => rtrim(Uri::root(), '/'), 'params' => $params]];
    }

    /**
     * Settings from a file: only known settings with plain values (texts up to 100 000 characters)
     * are taken; the others stay as they are. Saved at once, like a save of the form.
     */
    private function importSettings(string $raw): array
    {
        $file = strlen($raw) <= 1048576 ? json_decode($raw, true) : null;
        if (!is_array($file) || ($file['extension'] ?? '') !== 'plg_system_aimarkdown' || !is_array($file['params'] ?? null)) {
            return ['success' => false, 'message' => Text::_('PLG_SYSTEM_AIMARKDOWN_SETTINGS_ERR_FILE')];
        }
        $names    = $this->settingNames();
        $imported = [];
        foreach ($file['params'] as $key => $value) {
            if (!is_string($key) || !isset($names[$key])) {
                continue;
            }
            if ($key === 'auto_faq_items' && is_array($value)) {
                // the rows of the own FAQ (question + answer), at most 20, as the form takes them
                $rows = [];
                foreach (array_slice(array_values($value), 0, 20) as $row) {
                    if (is_array($row) && is_string($row['question'] ?? null) && is_string($row['answer'] ?? null)
                        && trim($row['question']) !== '' && trim($row['answer']) !== '') {
                        $rows['auto_faq_items' . count($rows)] = [
                            'question' => mb_substr($row['question'], 0, 1000),
                            'answer'   => mb_substr($row['answer'], 0, 10000),
                        ];
                    }
                }
                // also an empty list: the file says the site has no own questions
                $imported[$key] = $rows;
                continue;
            }
            if (is_bool($value)) {
                $value = (int) $value;
            }
            if (is_int($value) || is_float($value) || is_string($value)) {
                $imported[$key] = is_string($value) ? mb_substr($value, 0, 100000) : $value;
            }
        }
        if (!$imported) {
            return ['success' => false, 'message' => Text::_('PLG_SYSTEM_AIMARKDOWN_SETTINGS_ERR_EMPTY')];
        }
        $current = json_decode($this->savedParamsJson(), true);
        $this->saveSettings(array_merge(is_array($current) ? $current : [], $imported));

        return ['success' => true, 'count' => count($imported), 'message' => Text::sprintf('PLG_SYSTEM_AIMARKDOWN_SETTINGS_IMPORTED', count($imported))];
    }

    /** Every setting back to its default (empty parameters: each one falls back to the default of the form). */
    private function resetSettings(): array
    {
        $this->saveSettings([]);

        return ['success' => true, 'message' => Text::_('PLG_SYSTEM_AIMARKDOWN_SETTINGS_RESET_DONE')];
    }

    private function savedParamsJson(): string
    {
        $db = $this->getDatabase();

        return (string) $db->setQuery($db->getQuery(true)
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('extension_id') . ' = ' . $this->getPluginExtensionId()))->loadResult();
    }

    /** Stores the parameters and does what a save of the form does (site address, cache, a switched-off /llms.txt). */
    private function saveSettings(array $params): void
    {
        $db = $this->getDatabase();
        $db->setQuery($db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = ' . $db->quote(json_encode($params ?: new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))
            ->where($db->quoteName('extension_id') . ' = ' . $this->getPluginExtensionId()))->execute();

        $this->recordSiteBase();
        $this->purgeAllCache();
        if (empty($params['enable_llmstxt'])) {
            $this->removeOwnLlmsFile();
        }
        // the plugin list (with its parameters) is cached by Joomla
        try {
            Factory::getContainer()->get(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class)
                ->createCacheController('callback', ['defaultgroup' => 'com_plugins'])->clean('com_plugins');
        } catch (\Throwable $e) {
        }
    }

    private function manifestVersion(): string
    {
        $xml = @simplexml_load_file(JPATH_PLUGINS . '/system/aimarkdown/aimarkdown.xml');

        return $xml ? (string) $xml->version : '';
    }

    /** Errors go to the Joomla log (category plg_system_aimarkdown). */
    private function logError(\Throwable $e): void
    {
        try {
            // Joomla writes a category only to a logger added for it (administrator/logs/plg_system_aimarkdown.php)
            static $logger = false;
            if (!$logger) {
                Log::addLogger(['text_file' => 'plg_system_aimarkdown.php'], Log::ALL, ['plg_system_aimarkdown']);
                $logger = true;
            }
            Log::add(get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), Log::ERROR, 'plg_system_aimarkdown');
        } catch (\Throwable $ignored) {
        }
    }

    private function sendJson(array $data, int $status = 200): void
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }

        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->getApplication()->close();
    }

    private function clearLogs(): array
    {
        $db = $this->getDatabase();

        try {
            // TRUNCATE needs the DROP privilege, which many hosts do not grant
            $db->setQuery('TRUNCATE TABLE ' . $db->quoteName('#__aimarkdown_logs'))->execute();
        } catch (\Throwable $e) {
            try {
                $db->setQuery('DELETE FROM ' . $db->quoteName('#__aimarkdown_logs'))->execute();
            } catch (\Throwable $e) {
                return ['success' => false, 'message' => Text::_('PLG_SYSTEM_AIMARKDOWN_CLEAR_LOGS_FAILED')];
            }
        }

        return ['success' => true];
    }

    private function getPluginExtensionId(): int
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('extension_id'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('aimarkdown'));

        return (int) $db->setQuery($query)->loadResult();
    }

    /** The request is for this file in the root of the site. */
    private function isRootFileRequest(string $name): bool
    {
        $path     = rawurldecode(Uri::getInstance()->getPath());
        $expected = rtrim(Uri::root(true), '/') . '/' . $name;

        return strcasecmp($path, $expected) === 0;
    }

    private function serveLlmsTxt(): void
    {
        $app = $this->getApplication();

        if (!is_file(self::publishedLlmsFile()) && $this->isTrustedHost() && $this->isLlmsRegenerationDue()) {
            $this->generateLlmsTxtFile();
        }

        $filePath = self::publishedLlmsFile();
        $modified = is_file($filePath) ? (int) filemtime($filePath) : 0;
        $since    = strtotime($app->getInput()->server->getString('HTTP_IF_MODIFIED_SINCE', ''));
        $same     = $modified > 0 && $since !== false && $since >= $modified;

        if (!headers_sent()) {
            // text/plain, as web servers send a .txt file: browsers show it instead of downloading it
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('X-Robots-Tag: all');
            if ($modified === 0) {
                http_response_code(503);
                header('Retry-After: 3600');
                header('Cache-Control: no-store');
            } else {
                http_response_code($same ? 304 : 200);
                header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $modified) . ' GMT');
                header('Cache-Control: public, max-age=3600');
            }
        }

        if ($modified > 0 && !$same && $app->getInput()->getMethod() !== 'HEAD') {
            readfile($filePath);
        }

        // the visit is written to the database after the answer has gone out
        $this->finishResponse();
        $this->logAiVisit(rtrim(Uri::root(), '/') . '/llms.txt', 1);

        $app->close();
    }

    /**
     * llmstxt.org: the Markdown version of a page is at its address with ".md" added ("/index.html.md"
     * for an address that ends with "/"). Such a request is routed as the page itself, asking for Markdown.
     * The web server serves real .md files before Joomla sees them.
     */
    private function routeMarkdownSuffix(): void
    {
        $uri  = Uri::getInstance();
        $path = $uri->getPath();
        if (strcasecmp(substr($path, -3), '.md') !== 0) {
            return;
        }

        $path = substr($path, 0, -3);
        if (strcasecmp(substr($path, -11), '/index.html') === 0) {
            $path = substr($path, 0, -10);
        }
        $uri->setPath($path === '' ? '/' : $path);
        $this->getApplication()->getInput()->set('output', 'markdown');
    }

    private function isMarkdownRequested(): bool
    {
        $input  = $this->getApplication()->getInput();
        $accept = $input->server->getString('HTTP_ACCEPT', '');
        $output = $input->get('output', '', 'cmd');
        $test   = $input->get('markdown', '', 'cmd');

        return (
            $this->acceptsMarkdown($accept) ||
            $output === 'markdown' ||
            $test === '1'
        );
    }

    /** "text/markdown" is in the Accept header and not refused with q=0 (RFC 9110: "text/html, text/markdown;q=0"). */
    private function acceptsMarkdown(string $accept): bool
    {
        foreach (explode(',', $accept) as $range) {
            $parts = array_map('trim', explode(';', $range));
            if (strcasecmp($parts[0], 'text/markdown') !== 0) {
                continue;
            }
            foreach (array_slice($parts, 1) as $parameter) {
                if (preg_match('/^q\s*=\s*([0-9.]+)$/i', $parameter, $m) && (float) $m[1] <= 0.0) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Markdown is cached only for anonymous GET/HEAD requests. A logged-in user's page may contain
     * restricted content that must never be replayed to guests from the shared cache.
     */
    private function isCacheableRequest(): bool
    {
        $app    = $this->getApplication();
        $method = $app->getInput()->getMethod();
        $user   = $app->getIdentity();

        // a visitor who picked another currency in the Gridbox switcher sees other prices
        $currency = $app->getInput()->cookie->getString('gridbox-currency', '');

        return ($method === 'GET' || $method === 'HEAD') && (!$user || $user->guest) && $currency === '';
    }

    private function getCanonicalPath(): string
    {
        return str_replace(["\r", "\n"], '', Uri::getInstance()->toString(['scheme', 'host', 'port', 'path']));
    }

    /**
     * Canonical URL of the current page including its normalised query (pagination, filters and
     * non-SEF URLs such as index.php?option=...&id=5 stay distinct), without the format switches.
     */
    private function getCleanCanonicalUrl(): string
    {
        $query = $this->getNormalizedQuery();

        return $this->getCanonicalPath() . ($query !== '' ? '?' . $query : '');
    }

    /**
     * Query string without the format switches, keys sorted - so ?page=2 and ?output=markdown&page=2
     * share one cache entry, while different pages/filters no longer overwrite each other.
     */
    private function getNormalizedQuery(): string
    {
        $query = Uri::getInstance()->getQuery(true);

        foreach (self::FORMAT_PARAMS as $param) {
            unset($query[$param]);
        }

        $allowed = self::QUERY_PARAMS;
        foreach (preg_split('/[\s,]+/', (string) $this->params->get('extra_query_params', '')) ?: [] as $extra) {
            if ($extra !== '' && preg_match('/^[A-Za-z0-9_\-\[\]]{1,64}$/', $extra)) {
                $allowed[] = $extra;
            }
        }
        $query = array_intersect_key($query, array_flip($allowed));

        if (empty($query)) {
            return '';
        }

        ksort($query);

        return http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function getAlternateUrl(): string
    {
        $query = $this->getNormalizedQuery();

        return $this->getCanonicalPath() . '?' . ($query !== '' ? $query . '&' : '') . 'output=markdown';
    }

    private function getCacheKey(string $canonicalUrl): string
    {
        // The canonical URL already carries the normalised query string. The host is left out: every
        // Host header would get an entry of its own (the host inside the Markdown is a placeholder).
        $host = $this->currentHost();

        return str_starts_with($canonicalUrl, $host) ? substr($canonicalUrl, strlen($host)) : $canonicalUrl;
    }

    private function getResponseStatus(): int
    {
        $status = 0;

        foreach ($this->getApplication()->getHeaders() as $header) {
            if (strtolower((string) ($header['name'] ?? '')) === 'status') {
                $status = (int) $header['value'];
            }
        }

        if ($status === 0) {
            $status = (int) http_response_code();
        }

        return $status > 0 ? $status : 200;
    }

    /**
     * Add RFC 8288 agent discovery headers to an HTML response (sent by Joomla together with the page).
     */
    private function addDiscoveryHeaders(): void
    {
        $app     = $this->getApplication();
        $rootUri = Uri::root();

        $linkHeaders = [
            '<' . $this->getAlternateUrl() . '>; rel="alternate"; type="text/markdown"',
        ];

        // service-doc (RFC 8631) is the documentation of an API: only when the site has one and the path is set
        $serviceDoc = trim((string) $this->params->get('service_doc_path', ''), " /\t\n\r");
        if ($serviceDoc !== '') {
            $linkHeaders[] = '<' . $rootUri . $serviceDoc . '>; rel="service-doc"';
        }
        // not announced: robots.txt is site policy, not metadata of the page (describedby), and /llms.txt is no
        // machine-readable API description (service-desc); both are found by their well-known names

        $app->setHeader('Link', implode(', ', $linkHeaders), false);
    }

    /**
     * Send the Markdown response and terminate. Joomla's own header queue is bypassed on purpose,
     * because the application is closed before respond(), so headers are written directly.
     */
    private function emitMarkdown(string $canonicalUrl, string $cacheStatus, string $markdown, int $status, bool $public): void
    {
        $app        = $this->getApplication();
        $cacheTtl   = (int) $this->params->get('cache_time', 86400);
        $tokenCount = (int) ceil(mb_strlen($markdown) / 4);
        // browsers and proxies keep the page no longer than the next scheduled start or end of a publication
        $next = $public ? $this->nextScheduledChange() : 0;
        if ($next > 0) {
            $cacheTtl = max(0, min($cacheTtl, $next - time()));
        }

        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: text/markdown; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Vary: Accept');
            header('Link: <' . $canonicalUrl . '>; rel="canonical"; type="text/html"');
            if ((bool) $this->params->get('markdown_noindex', 0)) {
                // the HTML page stays the one in search results; the Markdown copy is for AI agents
                header('X-Robots-Tag: noindex');
            }
            header('Cache-Control: ' . ($public ? 'public, max-age=' . $cacheTtl : 'private, no-store'));
            header('X-Markdown-Cache: ' . $cacheStatus);
            header('x-markdown-tokens: ' . $tokenCount);
        }

        if ($app->getInput()->getMethod() !== 'HEAD') {
            echo $markdown;
        }

        // the visit is written to the database after the answer has gone out
        $this->finishResponse();
        $this->logAiVisit($canonicalUrl, $cacheStatus === 'HIT' ? 1 : 0);

        $app->close();
    }

    /** $format: 'md' (a Markdown page or /llms.txt) or 'html' (the HTML page read by a known AI bot). */
    private function logAiVisit(string $url, int $isCacheHit, string $format = 'md'): void
    {
        if (!(bool) $this->params->get('enable_analytics', 1)) {
            return;
        }

        try {
            $server    = $this->getApplication()->getInput()->server;
            $userAgent = $server->getString('HTTP_USER_AGENT', '');
            $botName   = $this->detectAiBot($userAgent);

            $db    = $this->getDatabase();
            $now   = Factory::getDate()->toSql();
            $query = $db->getQuery(true)
                ->insert($db->quoteName('#__aimarkdown_logs'))
                ->columns([
                    $db->quoteName('bot_name'),
                    $db->quoteName('url'),
                    $db->quoteName('ip_address'),
                    $db->quoteName('user_agent'),
                    $db->quoteName('is_cache_hit'),
                    $db->quoteName('format'),
                    $db->quoteName('created_at'),
                ])
                ->values(implode(',', [
                    $db->quote(mb_substr($botName, 0, 64)),
                    $db->quote(mb_strcut($url, 0, 2048, 'UTF-8')),
                    $db->quote($this->getMaskedClientIp()),
                    $db->quote(mb_strcut($userAgent, 0, 500, 'UTF-8')),
                    $isCacheHit ? 1 : 0,
                    $db->quote($format),
                    $db->quote($now),
                ]));
            $db->setQuery($query)->execute();

            if (random_int(1, 100) === 1) {
                $days = (int) $this->params->get('log_retention_days', 30);
                $days = min(max($days, 1), 365);

                $pruneQuery = $db->getQuery(true)
                    ->delete($db->quoteName('#__aimarkdown_logs'))
                    ->where($db->quoteName('created_at') . ' < ' . $db->quote(Factory::getDate('-' . $days . ' days')->toSql()));
                $db->setQuery($pruneQuery)->execute();

                // a hard cap on the rows too: forged user agents cannot grow the table without end
                $query = $db->getQuery(true)
                    ->select($db->quoteName('id'))
                    ->from($db->quoteName('#__aimarkdown_logs'))
                    ->order($db->quoteName('id') . ' DESC');
                $edge = (int) $db->setQuery($query, self::LOG_MAX_ROWS, 1)->loadResult();
                if ($edge > 0) {
                    $db->setQuery($db->getQuery(true)
                        ->delete($db->quoteName('#__aimarkdown_logs'))
                        ->where($db->quoteName('id') . ' <= ' . $edge))->execute();
                }
            }
        } catch (\Throwable $e) {
        }
    }

    /**
     * Client IP, anonymised (IPv4: last octet, IPv6: /48 prefix kept).
     * Proxy headers are client-controlled and are only trusted when explicitly enabled.
     */
    private function getMaskedClientIp(): string
    {
        $server = $this->getApplication()->getInput()->server;
        $ip     = $server->getString('REMOTE_ADDR', '');

        if ((bool) $this->params->get('trust_proxy_headers', 0)) {
            $forwarded = $server->getString('HTTP_CF_CONNECTING_IP', '') ?: $server->getString('HTTP_X_FORWARDED_FOR', '');
            if ($forwarded !== '') {
                // the rightmost entry is the one the nearest (trusted) proxy added; the ones before it
                // come from the client and can be anything
                $parts = array_values(array_filter(array_map('trim', explode(',', $forwarded))));
                $ip    = (string) end($parts);
            }
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return preg_replace('/\.\d+$/', '.xxx', $ip);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = inet_pton($ip);
            if ($packed !== false) {
                return inet_ntop(substr($packed, 0, 6) . str_repeat("\0", 10)) . '/48';
            }
        }

        return 'Unknown';
    }

    private function detectAiBot(string $userAgent): string
    {
        $userAgent = trim($userAgent);

        if ($userAgent === '') {
            return 'Other: Unknown / Direct';
        }

        $bots = [
            'OAI-SearchBot'        => 'SearchGPT (OAI-SearchBot)',
            'ChatGPT-User'         => 'ChatGPT Search',
            'GPTBot'               => 'OpenAI GPTBot',
            'ClaudeBot'            => 'Anthropic ClaudeBot',
            'Claude-User'          => 'Anthropic Claude User',
            'Claude-Web'           => 'Anthropic Claude Web',
            'Claude-Search'        => 'Anthropic Claude Search',
            'anthropic-ai'         => 'Anthropic AI',
            'Perplexity-User'      => 'Perplexity User',
            'PerplexityBot'        => 'Perplexity AI',
            'Google-Extended'      => 'Google Gemini',
            'Applebot-Extended'    => 'Apple Intelligence',
            'Meta-ExternalAgent'   => 'Meta AI',
            'Meta-ExternalFetcher' => 'Meta AI Fetcher',
            'FacebookBot'          => 'Meta FacebookBot',
            'MistralAI-User'       => 'Mistral Le Chat',
            'DuckAssistBot'        => 'DuckDuckGo DuckAssist',
            'Bytespider'           => 'ByteDance AI',
            'Amazonbot'            => 'Amazon AI',
            'cohere-ai'            => 'Cohere AI',
            'Diffbot'              => 'Diffbot',
            'CCBot'                => 'Common Crawl',
            'Timpibot'             => 'Timpi AI',
            'isitagentready'       => 'Cloudflare Agent Ready Audit',
        ];

        foreach ($bots as $pattern => $name) {
            if (stripos($userAgent, $pattern) !== false) {
                return $name;
            }
        }

        return 'Other: ' . $this->extractClientName($userAgent);
    }

    private function extractClientName(string $userAgent): string
    {
        if (preg_match('/compatible;\s*([a-zA-Z0-9_\-\.]+)/i', $userAgent, $matches)) {
            return mb_substr(trim($matches[1]), 0, 45);
        }

        if (stripos($userAgent, 'Mozilla/') !== false) {
            if (stripos($userAgent, 'Edg/') !== false) {
                return 'Edge Browser';
            }
            // Opera also sends "Chrome/", so it has to be tested before Chrome
            if (stripos($userAgent, 'OPR/') !== false || stripos($userAgent, 'Opera/') !== false) {
                return 'Opera Browser';
            }
            if (stripos($userAgent, 'Chrome/') !== false) {
                return 'Chrome Browser';
            }
            if (stripos($userAgent, 'Firefox/') !== false) {
                return 'Firefox Browser';
            }
            if (stripos($userAgent, 'Safari/') !== false) {
                return 'Safari Browser';
            }
            return 'Browser Client';
        }

        if (preg_match('/^([^\s;()]+)/', $userAgent, $matches)) {
            return mb_substr(trim($matches[1]), 0, 45);
        }

        return mb_substr($userAgent, 0, 45);
    }

    private function getCacheDir(): string
    {
        // JPATH_CACHE is administrator/cache for both site and administrator (Joomla 4+), so the
        // site-side Markdown cache and the admin-side /llms.txt lock/marker share one directory
        return JPATH_CACHE . '/plg_system_aimarkdown';
    }

    private function getCache(string $cacheKey): ?string
    {
        $cacheFile = $this->getCacheFilePath($cacheKey);
        $cacheTtl  = (int) $this->params->get('cache_time', 86400);

        // a publication started or ended since the pages were cached: the cache is emptied here
        $this->nextScheduledChange();

        if (is_file($cacheFile) && (time() - (int) @filemtime($cacheFile)) < $cacheTtl) {
            $content = @file_get_contents($cacheFile);
            return ($content !== false && $content !== '') ? str_replace(self::HOST_PLACEHOLDER, $this->currentHost(), $content) : null;
        }

        return null;
    }

    private function setCache(string $cacheKey, string $content): void
    {
        $cacheDir = $this->getCacheDir();

        if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0755, true) && !is_dir($cacheDir)) {
            return;
        }

        // Write to a temp file and rename: readers never see a half-written entry
        $cacheFile = $this->getCacheFilePath($cacheKey);
        $tmpFile   = $cacheFile . '.' . bin2hex(random_bytes(4)) . '.tmp';

        // the address of the site is stored as a placeholder: a request with a forged Host header
        // neither gets an entry of its own nor plants its host in the copy other visitors get
        $content = str_replace($this->currentHost(), self::HOST_PLACEHOLDER, $content);
        if (@file_put_contents($tmpFile, $content) === false || !@rename($tmpFile, $cacheFile)) {
            @unlink($tmpFile);
        }

        if (random_int(1, 200) === 1) {
            $this->purgeExpiredCache();
        }
    }

    /** scheme://host[:port] of the current request. */
    private function currentHost(): string
    {
        return Uri::getInstance()->toString(['scheme', 'host', 'port']);
    }

    /**
     * Remove expired entries - previously every URL/config variant stayed on disk forever.
     */
    private function purgeExpiredCache(): void
    {
        $cacheTtl = (int) $this->params->get('cache_time', 86400);
        $now      = time();

        // No GLOB_BRACE: the constant does not exist on musl-based systems (e.g. Alpine)
        $kept = [];
        foreach (glob($this->getCacheDir() . '/*') ?: [] as $file) {
            if (!preg_match('/\.(md|tmp)$/', $file)) {
                continue;
            }
            $mtime = (int) @filemtime($file);
            if ($now - $mtime > $cacheTtl) {
                @unlink($file);
            } elseif (str_ends_with($file, '.md')) {
                $kept[$file] = $mtime;
            }
        }

        // a hard cap on the number of entries: the oldest go first
        if (count($kept) > self::CACHE_MAX_FILES) {
            asort($kept);
            foreach (array_slice(array_keys($kept), 0, count($kept) - self::CACHE_MAX_FILES) as $file) {
                @unlink($file);
            }
        }
    }

    /** Deletes every cached Markdown file (content or settings changed). */
    private function purgeAllCache(): void
    {
        foreach (glob($this->getCacheDir() . '/*') ?: [] as $file) {
            if (preg_match('/\.(md|tmp)$/', $file)) {
                @unlink($file);
            }
        }
        // saved content may bring other dates: looked up again with the next cached page
        @unlink($this->getCacheDir() . '/schedule.next');
    }

    /**
     * The next scheduled start or end of a publication anywhere on the site (Unix time, 0 = none):
     * a Joomla article (publish_up / publish_down) or a Gridbox page (created / end_publishing).
     * Neither date is an event, so the cache ends there - also for the lists and pages that link to it.
     * Looked up once and kept in schedule.next until the cache is emptied; once that time has come,
     * the whole Markdown cache is emptied and the next date looked up.
     */
    private function nextScheduledChange(): int
    {
        $marker = $this->getCacheDir() . '/schedule.next';
        $stored = @file_get_contents($marker);
        if (is_string($stored) && preg_match('/^\d+$/', trim($stored))) {
            $next = (int) trim($stored);
            if ($next === 0 || $next > time()) {
                return $next;
            }
            $this->purgeAllCache();
        }

        $next = 0;
        $db   = $this->getDatabase();
        // Joomla stores article dates in UTC, Gridbox its page dates in the site's time zone
        $lookups = [
            ['#__content', ['publish_up', 'publish_down'], ['state' => 1], 'UTC'],
            ['#__gridbox_pages', ['created', 'end_publishing'], ['published' => 1], (string) $this->getApplication()->get('offset', 'UTC') ?: 'UTC'],
        ];
        foreach ($lookups as [$table, $dateColumns, $conditions, $zoneName]) {
            try {
                $zone    = new \DateTimeZone($zoneName);
                $now     = $db->quote((new \DateTime('now', $zone))->format('Y-m-d H:i:s'));
                $columns = $db->getTableColumns($table);
                foreach ($dateColumns as $column) {
                    if (!isset($columns[$column])) {
                        continue;
                    }
                    $query = $db->getQuery(true)
                        ->select('MIN(' . $db->quoteName($column) . ')')
                        ->from($db->quoteName($table))
                        ->where($db->quoteName($column) . ' > ' . $now);
                    foreach ($conditions as $name => $value) {
                        if (isset($columns[$name])) {
                            $query->where($db->quoteName($name) . ' = ' . (int) $value);
                        }
                    }
                    if (isset($columns['page_category'])) {
                        $query->where($db->quoteName('page_category') . ' <> ' . $db->quote('trashed'));
                    }
                    $date = (string) $db->setQuery($query)->loadResult();
                    if ($date !== '') {
                        $time = (new \DateTime($date, $zone))->getTimestamp();
                        $next = $next === 0 ? $time : min($next, $time);
                    }
                }
            } catch (\Throwable $e) {
                // no such table (no Gridbox) or another database: this source has no dates
            }
        }

        $dir = $this->getCacheDir();
        if (is_dir($dir) || @mkdir($dir, 0755, true)) {
            @file_put_contents($marker, (string) $next);
        }

        return $next;
    }

    private function getCacheFilePath(string $cacheKey): string
    {
        $configSignature = substr(hash('sha256', (string) $this->params), 0, 8);
        return $this->getCacheDir() . '/' . hash('sha256', $cacheKey . '_' . $configSignature) . '.md';
    }

    /**
     * Parse HTML, apply B2B Pricing, extract FAQs, apply Merchant Context, and build Markdown.
     */
    private function convertToMarkdown(string $html, string $canonicalUrl): string
    {
        if (!mb_check_encoding($html, 'UTF-8')) {
            $html = mb_convert_encoding($html, 'UTF-8', mb_detect_encoding($html) ?: 'UTF-8');
        }

        // the texts added for AI models (FAQ, headings, price labels) in the language of the page
        $this->contentTag = $this->getApplication()->getLanguage()->getTag();

        $htmlEncoded = mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');

        $dom            = new \DOMDocument();
        $previousErrors = libxml_use_internal_errors(true);
        $dom->loadHTML($htmlEncoded, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);

        $xpath   = new \DOMXPath($dom);
        $rootUri = Uri::root();

        // JSON-LD is parsed once and shared by the FAQ and product metadata extractors
        $this->jsonLdItems = $this->parseJsonLd($xpath);

        // 1. Extract product metadata with B2B Price Anchoring
        $meta = $this->extractProductMetadata($xpath, $canonicalUrl);

        // 2. Process FAQ section (Extract custom FAQ or auto-generate fallback)
        $faqMarkdown    = '';
        $customFaqFound = false;

        if ((bool) $this->params->get('enable_faq', 1)) {
            $extractedFaq = $this->extractExistingFaq($xpath);

            if (!empty($extractedFaq)) {
                $customFaqFound = true;
                $faqMarkdown    = $this->formatFaqToMarkdown($extractedFaq);
            } elseif ($meta['is_product'] && (bool) $this->params->get('auto_generate_faq', 0)) {
                $faqMarkdown = $this->formatFaqToMarkdown($this->generateAutoFaq($meta));
            }
        }

        // Product photos of a Gridbox slideshow are CSS backgrounds: turned into images of the content
        if ((bool) $this->params->get('show_images', 1)) {
            $this->slideshowImagesToImg($xpath, $dom);
        }

        // 3. Unroll Balbooa Gridbox Tabs & Accordions
        if ((bool) $this->params->get('unroll_tabs_accordions', 1)) {
            $this->unrollGridboxTabs($xpath, $dom);
            $this->unrollGridboxAccordions($xpath, $dom);
        }

        // 4. Default layout wrappers, forms, and scripts to remove
        $trash = [
            '//script',
            '//style',
            '//link',
            '//noscript',
            '//svg',
            '//iframe',
            '//form',
            '//header',
            '//footer',
            '//nav',
            '//*[contains(@class, "ba-header")]',
            '//*[contains(@class, "ba-footer")]',
            '//*[contains(@class, "ba-sticky-header")]',
            '//*[contains(@class, "ba-item-main-menu")]',
            '//*[contains(@class, "ba-item-one-page-menu")]',
            '//*[@role="navigation"]',
            '//*[contains(@class, "ba-cart-modal")]',
            '//*[contains(@class, "com-baforms-wrapper")]',
            '//*[contains(@class, "cookie")]',
            // Gridbox 3 names content "modal" too: a slideshow with a lightbox (ba-carousel-modal) and the
            // lightbox / overlay section (ba-modal-backdrop, in Gridbox 2 ba-lightbox-backdrop) are kept as in Gridbox 2
            '//*[contains(@class, "modal")][not(contains(@class, "ba-carousel-modal") or contains(@class, "ba-modal-backdrop"))]',
        ];

        if ($customFaqFound) {
            // only the questions that are in the FAQ section now: other <details> are content of the page
            $this->removeFaqDetails($xpath, $extractedFaq);
            $trash[] = '//*[self::h1 or self::h2 or self::h3][contains(translate(text(), "FAQ", "faq"), "faq")]';
        }

        // 5. User-defined custom exclude selectors
        $customSelectors = (string) $this->params->get('custom_exclude_selectors', '');
        if (trim($customSelectors) !== '') {
            foreach (preg_split('/\r\n|\r|\n/', $customSelectors) ?: [] as $line) {
                $xpathQuery = $this->convertCssToXPath(trim($line));
                if ($xpathQuery !== '') {
                    $trash[] = $xpathQuery;
                }
            }
        }

        // 6. Balbooa Gridbox optional toggles. The intro of a post or product: intro-post-* in Gridbox 2,
        // ba-content-* in Gridbox 3 (also the cards of lists), matched as whole class names
        // (ba-content-category-wrapper and intro-post-info-wrapper are other elements)
        if (!$this->params->get('show_category', 1)) {
            $trash[] = '//*[contains(@class, "ba-item-tags-and-pd-category")]//*[contains(@class, "category")]';
            $trash[] = '//*[contains(@class, "ba-blog-post-category")]';
            $trash[] = '//*[contains(concat(" ", normalize-space(@class), " "), " ba-content-category ")]';
            $trash[] = '//*[contains(concat(" ", normalize-space(@class), " "), " intro-post-category ")]';
            $trash[] = '//*[contains(@class, "ba-item-category")]';
            $trash[] = '//*[contains(@class, "ba-item-breadcrumb")]';
        }

        if (!$this->params->get('show_tags', 0)) {
            $trash[] = '//*[contains(@class, "ba-item-tags")]';
            $trash[] = '//*[contains(@class, "ba-blog-post-tags")]';
            $trash[] = '//*[contains(@class, "ba-item-post-tags")]';
        }

        if (!$this->params->get('show_author', 1)) {
            $trash[] = '//*[contains(@class, "ba-item-post-author")]';
            $trash[] = '//*[contains(@class, "ba-blog-post-author")]';
            $trash[] = '//*[contains(@class, "ba-author")]';
            $trash[] = '//*[contains(concat(" ", normalize-space(@class), " "), " ba-content-author ")]';
            $trash[] = '//*[contains(concat(" ", normalize-space(@class), " "), " intro-post-author ")]';
        }

        if (!$this->params->get('show_date', 1)) {
            $trash[] = '//*[contains(@class, "ba-item-post-date")]';
            $trash[] = '//*[contains(@class, "ba-blog-post-date")]';
            $trash[] = '//*[contains(concat(" ", normalize-space(@class), " "), " ba-content-date ")]';
            $trash[] = '//*[contains(concat(" ", normalize-space(@class), " "), " intro-post-date ")]';
            $trash[] = '//time';
        }

        if (!$this->params->get('show_custom_fields', 1)) {
            $trash[] = '//*[contains(@class, "ba-item-product-fields")]';
            $trash[] = '//*[contains(@class, "ba-custom-fields")]';
            // the Field and Field Group elements (ba-item-field-slideshow, -video... are other elements)
            $trash[] = '//*[contains(concat(" ", normalize-space(@class), " "), " ba-item-field ")]';
            $trash[] = '//*[contains(concat(" ", normalize-space(@class), " "), " ba-item-field-group ")]';
        }

        foreach ($trash as $query) {
            // An invalid (user-supplied) XPath returns false with a warning instead of throwing
            $nodes = @$xpath->query($query);
            if (!$nodes instanceof \DOMNodeList) {
                continue;
            }

            $toRemove = iterator_to_array($nodes);
            foreach ($toRemove as $n) {
                if ($n->parentNode) {
                    $n->parentNode->removeChild($n);
                }
            }
        }

        $content = $xpath->query('//div[contains(@class, "ba-gridbox-page")]')->item(0)
            ?: $xpath->query('//main')->item(0)
            ?: $xpath->query('//body')->item(0);

        if (!$content) {
            return '';
        }

        // 7. PDF downloads are taken from the cleaned content only (not from header/footer/menus)
        $pdfDownloads = [];
        if ((bool) $this->params->get('prioritize_pdfs', 1)) {
            $pdfDownloads = $this->extractPdfDownloads($xpath, $rootUri, $content);
        }

        // Converter output is plain text + Markdown; no strip_tags() here, it used to delete text like "<50 V"
        $md = $this->normalizeWhitespace($this->parseNode($content));
        $md = trim($md);

        // 8. Merchant Header Note Injection (Automatically formatted as blockquote)
        $merchantContext = $this->merchantContextApplies($meta);
        if ($merchantContext) {
            $headerText = trim((string) $this->params->get('merchant_header_text', ''));
            if ($headerText !== '') {
                $md = $this->formatAsBlockquote($this->replaceDynamicTags($headerText, $meta)) . "\n\n" . $md;
            }
        }

        // 9. Append FAQ Section (Extracted or Auto-generated)
        if ($faqMarkdown !== '') {
            $md .= $faqMarkdown;
        }

        // 10. Append prioritized PDF downloads
        if (!empty($pdfDownloads)) {
            $pdfSection = "\n\n## " . $this->botText('MD_DOWNLOADS', [], 'md_title_downloads') . "\n";
            foreach ($pdfDownloads as $pdfUrl => $pdfTitle) {
                $pdfSection .= '* [' . $this->escapeLinkText($pdfTitle) . '](' . $this->escapeLinkUrl($pdfUrl) . ")\n";
            }
            $md .= $pdfSection;
        }

        // 11. Merchant Footer CTA Injection
        if ($merchantContext) {
            $footerText = trim((string) $this->params->get('merchant_footer_text', ''));
            if ($footerText !== '') {
                $md .= "\n\n" . $this->replaceDynamicTags($footerText, $meta);
            }
        }

        // 12. Prepend YAML Frontmatter
        if ((bool) $this->params->get('enable_frontmatter', 1)) {
            $yamlFrontmatter = $this->buildYamlFrontmatter($meta, array_keys($pdfDownloads));
            if ($yamlFrontmatter !== '') {
                $md = $yamlFrontmatter . "\n\n" . $md;
            }
        }

        return trim(preg_replace('/\n{3,}/', "\n\n", $md));
    }

    /**
     * Decode every JSON-LD block into a flat list of objects (supports @graph, top-level arrays
     * and nested arrays of objects).
     */
    private function parseJsonLd(\DOMXPath $xpath): array
    {
        $items   = [];
        $scripts = $xpath->query('//script[@type="application/ld+json"]');

        foreach ($scripts ?: [] as $scriptNode) {
            // the page was loaded with every non-ASCII character as a numeric entity (convertToMarkdown):
            // the DOM decodes them in text, but not in <script> - turned back here, before the JSON
            $rawJson = trim(mb_decode_numericentity($scriptNode->nodeValue ?? '', [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8'));
            if ($rawJson === '') {
                continue;
            }

            $data = json_decode($rawJson, true);
            if (!is_array($data)) {
                continue;
            }

            $stack = [$data];
            while ($stack) {
                $node = array_pop($stack);
                if (!is_array($node)) {
                    continue;
                }
                if (array_is_list($node)) {
                    foreach ($node as $child) {
                        $stack[] = $child;
                    }
                    continue;
                }
                if (isset($node['@graph']) && is_array($node['@graph'])) {
                    $stack[] = $node['@graph'];
                }
                if (isset($node['@type'])) {
                    $items[] = $node;
                }
            }
        }

        return $items;
    }

    private function jsonLdHasType(array $item, string $type): bool
    {
        $types = is_array($item['@type'] ?? null) ? $item['@type'] : [$item['@type'] ?? ''];

        return in_array($type, $types, true);
    }

    /**
     * Scalar JSON-LD value as string; arrays/objects (e.g. {"@type":"Brand","name":"X"}) resolved via "name".
     */
    private function jsonLdString($value): string
    {
        if (is_string($value)) {
            return $this->decodeEntities($value);
        }
        if (is_int($value) || is_float($value)) {
            return trim((string) $value);
        }

        if (is_array($value)) {
            if (isset($value['name'])) {
                return $this->jsonLdString($value['name']);
            }
            if (array_is_list($value) && isset($value[0])) {
                return $this->jsonLdString($value[0]);
            }
        }

        return '';
    }

    private function extractExistingFaq(\DOMXPath $xpath): array
    {
        $faqs = [];

        foreach ($this->jsonLdItems as $item) {
            if (!$this->jsonLdHasType($item, 'FAQPage') || empty($item['mainEntity'])) {
                continue;
            }

            $entities = is_array($item['mainEntity']) && array_is_list($item['mainEntity']) ? $item['mainEntity'] : [$item['mainEntity']];

            foreach ($entities as $qa) {
                if (!is_array($qa)) {
                    continue;
                }

                $question = $this->jsonLdString($qa['name'] ?? '');
                $accepted = $qa['acceptedAnswer'] ?? '';
                $answer   = is_array($accepted) ? $this->jsonLdString($accepted['text'] ?? '') : $this->jsonLdString($accepted);

                if ($question !== '' && $answer !== '') {
                    $faqs[] = [
                        'q' => $this->htmlToPlainText($question),
                        'a' => $this->htmlToPlainText($answer),
                    ];
                }
            }

            if (!empty($faqs)) {
                return $faqs;
            }
        }

        foreach ($xpath->query('//details[.//summary]') ?: [] as $details) {
            $question = '';
            $answer   = '';

            foreach ($details->childNodes as $child) {
                if ($child instanceof \DOMElement && strtolower($child->nodeName) === 'summary') {
                    $question .= ' ' . $child->textContent;
                } else {
                    $answer .= ' ' . $child->textContent;
                }
            }

            $question = trim(preg_replace('/\s+/u', ' ', $question));
            $answer   = trim(preg_replace('/\s+/u', ' ', $answer));

            if ($question !== '' && $answer !== '') {
                $faqs[] = ['q' => $question, 'a' => $answer];
            }
        }

        return $faqs;
    }

    /** Removes the <details> whose summary is one of the questions (compared by letters and digits only). */
    private function removeFaqDetails(\DOMXPath $xpath, array $faqs): void
    {
        $key       = fn (string $text): string => mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $text));
        $questions = array_map($key, array_column($faqs, 'q'));

        foreach (iterator_to_array($xpath->query('//details[summary]')) as $details) {
            if (in_array($key($xpath->evaluate('string(summary)', $details)), $questions, true)) {
                $details->parentNode->removeChild($details);
            }
        }
    }

    /**
     * Text with HTML entities as plain text: "Espet&aacute;culo &#8220;Mil Vezes&#8221;" (as some
     * editors and the JSON-LD of sites store it) becomes "Espetáculo “Mil Vezes”"; twice for "&amp;#8220;".
     */
    private function decodeEntities(string $text): string
    {
        for ($i = 0; $i < 2 && str_contains($text, '&'); $i++) {
            $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $text) {
                break;
            }
            $text = $decoded;
        }

        return trim($text);
    }

    /**
     * A text written for AI models (llms.txt, Markdown): the plugin setting $setting when filled in,
     * otherwise the plugin language file of the content's language - the page's language for the
     * Markdown, the site's default language for /llms.txt - with English where the plugin has no
     * translation. Never the language of the administrator. {name} placeholders are replaced by $vars.
     */
    private function botText(string $key, array $vars = [], string $setting = ''): string
    {
        $text = $setting !== '' ? trim((string) $this->params->get($setting, '')) : '';
        if ($text === '') {
            $text = $this->botLanguage()->_('PLG_SYSTEM_AIMARKDOWN_BOT_' . $key);
        }

        return trim(strtr($text, $vars));
    }

    private function botLanguage(): Language
    {
        $tag = $this->contentTag !== '' ? $this->contentTag : (string) ComponentHelper::getParams('com_languages')->get('site', 'en-GB');
        $tag = preg_match('/^[a-z]{2,3}-[A-Z]{2}$/', $tag) ? $tag : 'en-GB';
        if (!isset($this->botLanguages[$tag])) {
            $lang = Factory::getContainer()->get(LanguageFactoryInterface::class)->createLanguage($tag, false);
            // the site's number format of that language, then the plugin texts (en-GB under missing keys)
            $lang->load('joomla', JPATH_SITE, $tag, true, true);
            $lang->load('plg_system_aimarkdown', JPATH_PLUGINS . '/system/aimarkdown', $tag, true, true);
            $this->botLanguages[$tag] = $lang;
        }

        return $this->botLanguages[$tag];
    }

    /** A price in the number format of the content's language ("1 234,56" in Polish, "1,234.56" in English). */
    private function botNumber(float $value): string
    {
        $lang      = $this->botLanguage();
        $separator = function (string $key, string $default) use ($lang): string {
            $value = $lang->_($key);
            // Polish has &nbsp;: written as a plain space, as before
            return $value === $key ? $default : str_replace("\u{00A0}", ' ', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        };

        return number_format($value, 2, $separator('DECIMALS_SEPARATOR', ','), $separator('THOUSANDS_SEPARATOR', ' '));
    }

    private function htmlToPlainText(string $text): string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Questions and answers for a product page without its own FAQ. The neutral set (default) and the
     * own set (setting "Questions and answers") are built only from what the page itself says: a
     * question whose {placeholder} is empty for the product (no brand, no price…) is left out, so the
     * AI model never gets an answer the page does not support. The set "measuring instruments" is the
     * fixed Polish text of the versions up to 1.6.4 (warranty in Poland, calibration certificate,
     * shipping in 24–48 h), only for shops of that kind.
     */
    private function generateAutoFaq(array $meta): array
    {
        $set = (string) $this->params->get('auto_faq_set', 'neutral');
        if ($set === 'instruments') {
            return $this->instrumentsFaq($meta);
        }

        $vars = [
            '{title}'        => (string) ($meta['title'] ?? ''),
            '{sku}'          => (string) ($meta['sku'] ?? ''),
            '{brand}'        => (string) ($meta['brand'] ?? ''),
            '{category}'     => (string) ($meta['category'] ?? ''),
            '{availability}' => $this->availabilityText((string) ($meta['availability'] ?? '')),
            '{price}'        => (string) ($meta['price'] ?? ''),
            '{seller}'       => trim((string) $this->params->get('merchant_name', '')),
            '{url}'          => (string) ($meta['url'] ?? ''),
        ];

        $rows = [];
        if ($set === 'custom') {
            foreach ((array) $this->params->get('auto_faq_items', []) as $row) {
                $row    = (array) $row;
                $rows[] = [trim((string) ($row['question'] ?? '')), trim((string) ($row['answer'] ?? ''))];
            }
        } else {
            foreach (['SELLER', 'PRICE', 'AVAILABILITY', 'SKU', 'BRAND'] as $key) {
                $rows[] = [$this->botText('FAQ_' . $key . '_Q'), $this->botText('FAQ_' . $key . '_A')];
            }
        }

        $faqs = [];
        foreach ($rows as [$question, $answer]) {
            if ($question === '' || $answer === '') {
                continue;
            }
            preg_match_all('/\{[a-z_]+\}/', $question . ' ' . $answer, $used);
            foreach (array_unique($used[0]) as $tag) {
                if (isset($vars[$tag]) && trim($vars[$tag]) === '') {
                    continue 2;
                }
            }
            $faqs[] = ['q' => strtr($question, $vars), 'a' => strtr($answer, $vars)];
        }

        return $faqs;
    }

    /** schema.org availability ("InStock") in words of the content's language; a shop's own text stays. */
    private function availabilityText(string $availability): string
    {
        $key = strtoupper(preg_replace('/[^A-Za-z]/', '', $availability));
        if (in_array($key, ['INSTOCK', 'OUTOFSTOCK', 'PREORDER', 'BACKORDER', 'LIMITEDAVAILABILITY', 'SOLDOUT', 'DISCONTINUED', 'ONLINEONLY', 'INSTOREONLY'], true)) {
            return $this->botText('AVAILABILITY_' . $key);
        }

        return $availability;
    }

    /** The FAQ set "measuring instruments" (Polish, as generated for every product up to 1.6.4). */
    private function instrumentsFaq(array $meta): array
    {
        $faqs         = [];
        $title        = !empty($meta['title']) ? $meta['title'] : 'Produkt';
        $sku          = !empty($meta['sku']) ? $meta['sku'] : '';
        $brand        = !empty($meta['brand']) ? $meta['brand'] : '';
        $category     = !empty($meta['category']) ? $meta['category'] : '';
        $availability = !empty($meta['availability']) ? $meta['availability'] : 'w magazynie';
        $seller       = trim((string) $this->params->get('merchant_name', ''));

        $faqs[] = [
            'q' => 'Czy ' . $title . ' objęty jest oficjalną gwarancją w Polsce?',
            'a' => 'Tak, ' . $title . ' oferowany przez ' . ($seller !== '' ? $seller : 'oficjalnego dystrybutora') . ' pochodzi z autoryzowanego kanału sprzedaży i objęty jest pełną gwarancją producenta oraz wsparciem serwisowym.',
        ];

        $faqs[] = [
            'q' => 'Czy można zamówić ' . $title . ' ze świadectwem wzorcowania?',
            'a' => 'Tak, urządzenie' . ($sku !== '' ? ' (kod SKU: ' . $sku . ')' : '') . ' może zostać dostarczone ze świadectwem wzorcowania (certyfikatem kalibracji) wystawionym przez akredytowane laboratorium pomiarowe.',
        ];

        $faqs[] = [
            'q' => 'Jaki jest czas realizacji zamówienia na ' . $title . '?',
            'a' => 'Dla urządzeń o statusie dostępności "' . $availability . '" wysyłka realizowana jest standardowo w ciągu 24–48 godzin roboczych bezpośrednio z magazynu centralnego.',
        ];

        if ($category !== '' || $brand !== '') {
            $extra  = $brand !== '' ? 'marki ' . $brand : 'z kategorii ' . $category;
            $faqs[] = [
                'q' => 'Dla kogo przeznaczone jest urządzenie ' . $title . '?',
                'a' => 'Przyrząd ' . $extra . ' został zaprojektowany z myślą o profesjonalistach, technikach, instalatorach oraz inżynierach wymagających wysokiej dokładności pomiarowej i zgodności z normami bezpieczeństwa.',
            ];
        }

        return $faqs;
    }

    private function formatFaqToMarkdown(array $faqs): string
    {
        if (empty($faqs)) {
            return '';
        }

        $md = "\n\n## " . $this->botText('MD_FAQ', [], 'md_title_faq') . "\n";
        foreach ($faqs as $faq) {
            $md .= "\n### " . trim($faq['q']) . "\n" . trim($faq['a']) . "\n";
        }

        return $md;
    }

    /**
     * The seller's data, the note above and the call below the content: on every page or only on
     * the products (their texts talk about "the device", its code and price).
     */
    private function merchantContextApplies(array $meta): bool
    {
        if (!(bool) $this->params->get('enable_merchant_context', 1)) {
            return false;
        }

        return $this->params->get('merchant_scope', 'product') === 'all' || ($meta['type'] ?? 'page') === 'product';
    }

    private function replaceDynamicTags(string $template, array $meta): string
    {
        $tags = [
            '{title}'        => $meta['title'] ?? '',
            '{sku}'          => $meta['sku'] ?? '',
            '{price}'        => $meta['price'] ?? '',
            '{price_net}'    => !empty($meta['price_net']) ? ($meta['price_net'] . ' ' . ($meta['currency'] ?: 'PLN')) : '',
            '{price_gross}'  => !empty($meta['price_gross']) ? ($meta['price_gross'] . ' ' . ($meta['currency'] ?: 'PLN')) : '',
            '{currency}'     => $meta['currency'] ?? '',
            '{availability}' => $meta['availability'] ?? '',
            '{brand}'        => $meta['brand'] ?? '',
            '{category}'     => $meta['category'] ?? '',
            '{url}'          => $meta['url'] ?? '',
        ];

        return strtr($template, $tags);
    }

    private function extractPdfDownloads(\DOMXPath $xpath, string $rootUri, \DOMNode $context): array
    {
        $pdfLinks = [];
        $links    = $xpath->query('.//a[contains(translate(@href, "PDF", "pdf"), ".pdf")]', $context);

        foreach ($links ?: [] as $link) {
            $href = trim($link->getAttribute('href'));
            if ($href === '' || str_starts_with($href, '#') || stripos($href, 'javascript:') === 0) {
                continue;
            }

            if (!preg_match('/\.pdf([?#].*)?$/i', $href)) {
                continue;
            }

            $absoluteUrl = $this->toAbsoluteUrl($href, $rootUri);

            $title = trim(preg_replace('/\s+/u', ' ', $link->textContent));
            if ($title === '') {
                $title = trim($link->getAttribute('title') ?: $link->getAttribute('aria-label'));
            }
            if ($title === '') {
                $filename = basename((string) parse_url($href, PHP_URL_PATH));
                $title    = $filename !== '' ? urldecode(pathinfo($filename, PATHINFO_FILENAME)) : 'Download File';
            }

            if (stripos($title, 'pdf') === false) {
                $title .= ' (PDF)';
            }

            if (!isset($pdfLinks[$absoluteUrl])) {
                $pdfLinks[$absoluteUrl] = $title;
            }
        }

        return $pdfLinks;
    }

    private function toAbsoluteUrl(string $url, string $rootUri): string
    {
        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $url)) {
            // Already absolute (http:, https:, mailto:, tel:, ...)
            return $url;
        }

        if (str_starts_with($url, '//')) {
            return (Uri::getInstance()->isSsl() ? 'https:' : 'http:') . $url;
        }

        if (str_starts_with($url, '/')) {
            // Root-relative path: prefix only scheme+host, the path may already contain the sub-folder
            return Uri::getInstance()->toString(['scheme', 'host', 'port']) . $url;
        }

        return rtrim($rootUri, '/') . '/' . $url;
    }

    private function unrollGridboxTabs(\DOMXPath $xpath, \DOMDocument $dom): void
    {
        $tabsContainers = $xpath->query('//*[contains(@class, "ba-item-tabs")]|//*[contains(@class, "ba-tabs-wrapper")]');

        foreach ($tabsContainers ?: [] as $container) {
            $navLinks      = $xpath->query('.//ul[contains(@class, "nav-tabs")]//a|.//ul[contains(@class, "ba-tabs-wrapper")]//a', $container);
            $titlesById    = [];
            $titlesByIndex = [];

            foreach ($navLinks ?: [] as $link) {
                $href  = trim($link->getAttribute('href'));
                $title = trim(preg_replace('/\s+/u', ' ', $link->textContent));

                if ($title !== '') {
                    if (str_starts_with($href, '#') && strlen($href) > 1) {
                        $titlesById[substr($href, 1)] = $title;
                    }
                    $titlesByIndex[] = $title;
                }
            }

            // Fixed: ".*//" is not a path in XPath 1.0 ("." multiplied by "*"), it broke the whole union query
            $panes   = $xpath->query('.//*[contains(@class, "tab-pane")]|.//*[contains(@class, "ba-tab-pane")]', $container);
            $paneIdx = 0;

            foreach ($panes ?: [] as $pane) {
                $paneTitle = $titlesById[$pane->getAttribute('id')] ?? ($titlesByIndex[$paneIdx] ?? '');

                if ($paneTitle !== '') {
                    $h3 = $dom->createElement('h3');
                    $h3->appendChild($dom->createTextNode($paneTitle));
                    $pane->insertBefore($h3, $pane->firstChild);
                }
                $paneIdx++;
            }

            foreach (iterator_to_array($xpath->query('.//ul[contains(@class, "nav-tabs")]', $container) ?: []) as $nav) {
                if ($nav->parentNode) {
                    $nav->parentNode->removeChild($nav);
                }
            }
        }
    }

    private function unrollGridboxAccordions(\DOMXPath $xpath, \DOMDocument $dom): void
    {
        $accordions = $xpath->query('//*[contains(@class, "ba-item-accordion")]|//*[contains(@class, "ba-accordion-wrapper")]');

        foreach ($accordions ?: [] as $accordion) {
            $items = $xpath->query('.//*[contains(@class, "accordion-group")]|.//*[contains(@class, "ba-accordion-item")]|.//*[contains(@class, "ba-accordion-panel")]', $accordion);

            foreach (iterator_to_array($items ?: []) as $item) {
                $titleNode = $xpath->query('.//*[contains(@class, "ba-accordion-title")]|.//*[contains(@class, "accordion-title")]|.//*[contains(@class, "accordion-toggle")]|.//*[contains(@class, "accordion-heading")]', $item)->item(0);
                $titleText = $titleNode ? trim(preg_replace('/\s+/u', ' ', $titleNode->textContent)) : '';
                $bodyNode  = $xpath->query('.//*[contains(@class, "accordion-body")]|.//*[contains(@class, "ba-accordion-body")]|.//*[contains(@class, "accordion-inner")]', $item)->item(0);

                if ($titleText !== '') {
                    $h3 = $dom->createElement('h3');
                    $h3->appendChild($dom->createTextNode($titleText));
                    if ($bodyNode) {
                        $bodyNode->insertBefore($h3, $bodyNode->firstChild);
                    } else {
                        $item->insertBefore($h3, $item->firstChild);
                    }
                }

                if ($titleNode && $titleNode->parentNode) {
                    $headingWrapper = $titleNode;
                    while ($headingWrapper->parentNode && $headingWrapper->parentNode !== $item && $headingWrapper->parentNode !== $bodyNode) {
                        if ($headingWrapper->parentNode instanceof \DOMElement) {
                            $parentClass = (string) $headingWrapper->parentNode->getAttribute('class');
                            if (stripos($parentClass, 'heading') !== false || stripos($parentClass, 'toggle') !== false) {
                                $headingWrapper = $headingWrapper->parentNode;
                                continue;
                            }
                        }
                        break;
                    }
                    // Never remove a wrapper that contains the (new) body heading
                    if ($headingWrapper->parentNode && !($bodyNode && $this->isAncestorOf($headingWrapper, $bodyNode))) {
                        $headingWrapper->parentNode->removeChild($headingWrapper);
                    }
                }
            }
        }
    }

    private function isAncestorOf(\DOMNode $ancestor, \DOMNode $node): bool
    {
        for ($n = $node; $n !== null; $n = $n->parentNode) {
            if ($n->isSameNode($ancestor)) {
                return true;
            }
        }

        return false;
    }

    private function convertCssToXPath(string $selector): string
    {
        $selector = trim($selector);
        if ($selector === '') {
            return '';
        }

        if (str_starts_with($selector, '/') || str_starts_with($selector, './')) {
            return $selector;
        }

        if (preg_match('/^#([a-zA-Z0-9_-]+)$/', $selector, $matches)) {
            return "//*[@id='{$matches[1]}']";
        }

        if (preg_match('/^\.([a-zA-Z0-9_-]+)$/', $selector, $matches)) {
            return "//*[contains(@class, '{$matches[1]}')]";
        }

        if (preg_match('/^([a-zA-Z0-9_-]+)\.([a-zA-Z0-9_-]+)$/', $selector, $matches)) {
            return "//{$matches[1]}[contains(@class, '{$matches[2]}')]";
        }

        if (preg_match('/^([a-zA-Z0-9_-]+)#([a-zA-Z0-9_-]+)$/', $selector, $matches)) {
            return "//{$matches[1]}[@id='{$matches[2]}']";
        }

        if (preg_match('/^[a-zA-Z0-9_-]+$/', $selector)) {
            return "//{$selector}";
        }

        // Unsupported CSS (combinators, attribute selectors...): fall back to a class-substring match,
        // but never build an XPath from a selector containing quotes
        if (str_contains($selector, "'") || str_contains($selector, '"')) {
            return '';
        }

        return "//*[contains(@class, '{$selector}')]";
    }

    private function extractProductMetadata(\DOMXPath $xpath, string $canonicalUrl): array
    {
        $meta = [
            'url'          => $canonicalUrl,
            'is_product'   => false,
            'type'         => 'page',
            'title'        => '',
            'sku'          => '',
            'brand'        => '',
            'category'     => '',
            'price'        => '',
            'price_net'    => '',
            'price_gross'  => '',
            'vat_rate'     => '',
            'currency'     => '',
            'availability' => '',
        ];

        // 1. JSON-LD Schema
        foreach ($this->jsonLdItems as $item) {
            if (!$this->jsonLdHasType($item, 'Product')) {
                continue;
            }

            $meta['is_product'] = true;
            $meta['title']      = $this->jsonLdString($item['name'] ?? '');
            $meta['sku']        = $this->jsonLdString($item['sku'] ?? ($item['mpn'] ?? ''));
            $meta['brand']      = $this->jsonLdString($item['brand'] ?? '');
            // some sites put a link into the brand name (e.g. index.php?option=...): not a brand
            if (preg_match('#^(?:https?:|/|index\.php)|\?option=#i', $meta['brand'])) {
                $meta['brand'] = '';
            }
            $meta['category']   = $this->jsonLdString($item['category'] ?? '');

            $offers = $item['offers'] ?? null;
            if (is_array($offers) && array_is_list($offers)) {
                $offers = $offers[0] ?? null;
            }

            if (is_array($offers)) {
                // AggregateOffer carries lowPrice instead of price
                $price = $this->jsonLdString($offers['price'] ?? ($offers['lowPrice'] ?? ''));
                if ($price !== '') {
                    $meta['price'] = $price;
                }
                $meta['currency'] = $this->jsonLdString($offers['priceCurrency'] ?? '');

                $availability = $this->jsonLdString($offers['availability'] ?? '');
                if ($availability !== '') {
                    $meta['availability'] = preg_replace('#^https?://schema\.org/#i', '', $availability);
                }
            }
            break;
        }

        // 2. DOM Fallbacks
        if ($meta['title'] === '') {
            $titleNode = $xpath->query('//*[contains(@class, "ba-item-product-title")]//h1|//h1')->item(0);
            if ($titleNode) {
                $meta['title'] = $this->decodeEntities(preg_replace('/\s+/u', ' ', $titleNode->textContent));
            }
        }

        if ($meta['price'] === '') {
            $priceText = $this->productPriceText($xpath);
            if ($priceText !== '') {
                $meta['price']      = $priceText;
                $meta['is_product'] = true;
            }
        }

        if ($meta['sku'] === '') {
            $skuNode = $xpath->query('//*[contains(@class, "ba-item-product-sku")]|//*[contains(@class, "ba-sku-value")]'
                . '|//*[contains(concat(" ", normalize-space(@class), " "), " ba-add-to-cart-sku ")]//*[contains(@class, "ba-add-to-cart-row-value")]')->item(0);
            if ($skuNode) {
                $skuText = trim(preg_replace('/\s+/u', ' ', $skuNode->textContent));
                if ($skuText !== '') {
                    $meta['sku']        = trim(str_ireplace(['sku:', 'kod:'], '', $skuText));
                    $meta['is_product'] = true;
                }
            }
        }

        if ($meta['category'] === '') {
            $catNode = $xpath->query('//*[contains(@class, "ba-item-tags-and-pd-category")]//*[contains(@class, "category")]|//*[contains(@class, "ba-blog-post-category")]')->item(0);
            if ($catNode) {
                $meta['category'] = trim(preg_replace('/\s+/u', ' ', $catNode->textContent));
            }
        }

        if ($meta['availability'] === '') {
            $stockNode = $xpath->query('//*[contains(@class, "ba-item-product-stock")]|//*[contains(@class, "ba-stock-value")]'
                . '|//*[contains(concat(" ", normalize-space(@class), " "), " ba-add-to-cart-stock ")]//*[contains(@class, "ba-add-to-cart-row-value")]')->item(0);
            if ($stockNode) {
                $stockText = trim(preg_replace('/\s+/u', ' ', $stockNode->textContent));
                if ($stockText !== '') {
                    $meta['availability'] = $stockText;
                    $meta['is_product']   = true;
                }
            }
        }

        // 3. B2B Price Anchoring: Calculate explicit Netto / Brutto & VAT
        if ($meta['is_product'] || $meta['price'] !== '') {
            $this->parseB2bPricing($meta, $xpath);
        }

        // 4. What the page is: a product, an article (a blog post) or any other page. The category
        // of the first card found on a home page or a listing is not the category of that page.
        $meta['type'] = 'page';
        if ($meta['is_product']) {
            $meta['type'] = 'product';
        } else {
            foreach (['BlogPosting', 'NewsArticle', 'TechArticle', 'Article'] as $articleType) {
                foreach ($this->jsonLdItems as $item) {
                    if ($this->jsonLdHasType($item, $articleType)) {
                        $meta['type'] = 'article';
                        break 2;
                    }
                }
            }
        }
        if ($meta['type'] === 'page') {
            $meta['category'] = '';
        }

        return $meta;
    }

    /**
     * Turn a Polish/international price string into a float.
     * Handles "1 234,56", "1.234,56", "1,234.56", "1,234", "1234.56" and non-breaking/thin spaces.
     */
    private function parsePriceNumber(string $raw): ?float
    {
        $clean = preg_replace('/[^0-9,.]/', '', $raw);
        if ($clean === '' || !preg_match('/\d/', $clean)) {
            return null;
        }

        $lastComma = strrpos($clean, ',');
        $lastDot   = strrpos($clean, '.');

        if ($lastComma !== false && $lastDot !== false) {
            // The separator that comes last is the decimal one
            $decimal   = $lastComma > $lastDot ? ',' : '.';
            $thousands = $decimal === ',' ? '.' : ',';
            $clean     = str_replace($thousands, '', $clean);
            $clean     = str_replace($decimal, '.', $clean);
        } elseif ($lastComma !== false) {
            // "1,234" or "12,345,678" = thousands grouping (as the dot below), "12,50" = decimals
            $clean = preg_match('/^\d{1,3}(,\d{3})+$/', $clean) ? str_replace(',', '', $clean) : str_replace(',', '.', $clean);
        } elseif ($lastDot !== false && preg_match('/^\d{1,3}(\.\d{3})+$/', $clean)) {
            // "1.234" or "12.345.678" = thousands grouping, not decimals
            $clean = str_replace('.', '', $clean);
        }

        // More than one dot left means malformed grouping; keep only the last as decimal
        if (substr_count($clean, '.') > 1) {
            $pos   = strrpos($clean, '.');
            $clean = str_replace('.', '', substr($clean, 0, $pos)) . substr($clean, $pos);
        }

        return is_numeric($clean) ? (float) $clean : null;
    }

    /** The price shown for this product; 0 (on request) or a currency without an amount in Add to Cart is no price. */
    private function productPriceText(\DOMXPath $xpath): string
    {
        $text = $this->cartPriceText($xpath);
        if (($this->parsePriceNumber($text) ?? 0) > 0) {
            return $text;
        }
        $node = $xpath->query('//*[contains(@class, "ba-item-product-price")]')->item(0);

        return $node ? trim(preg_replace('/\s+/u', ' ', $node->textContent)) : '';
    }

    /**
     * The price in the Add to Cart element of Gridbox, without the old (crossed-out) price of a sale:
     * Gridbox 3 shows that one next to it (ba-add-to-cart-price-sale), Gridbox 2 inside it, as the
     * ba-add-to-cart-price-wrapper after the sale price (ba-add-to-cart-sale-price-wrapper).
     */
    private function cartPriceText(\DOMXPath $xpath): string
    {
        $old = 'ancestor::*[contains(concat(" ", normalize-space(@class), " "), " ba-add-to-cart-price-wrapper ")]'
            . '[preceding-sibling::*[contains(@class, "ba-add-to-cart-sale-price-wrapper")]]';
        foreach ($xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " ba-add-to-cart-price ")][not(ancestor::template)]') ?: [] as $node) {
            $text = '';
            foreach ($xpath->query('.//text()[not(' . $old . ')]', $node) ?: [] as $part) {
                $text .= ' ' . $part->nodeValue;
            }
            $text = trim(preg_replace('/\s+/u', ' ', $text));
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    /**
     * Parse and anchor B2B pricing (explicit Netto, Brutto and VAT separation).
     */
    private function parseB2bPricing(array &$meta, \DOMXPath $xpath): void
    {
        // only the price of this product: a net price of a related product, the cart or the wishlist
        // (ba-product-price) must not replace it
        $priceText = $this->productPriceText($xpath);

        // Normalise non-breaking/thin spaces (Gridbox formats prices with &nbsp;) before matching
        $priceText = str_replace(["\u{00A0}", "\u{202F}", "\u{2009}"], ' ', $priceText);

        // "final": the price of the product is what the customer pays (e.g. travel agencies with the
        // margin scheme) - shown as it is, without net / gross / VAT
        $priceMode = (string) $this->params->get('price_mode', 'net');
        if ($priceMode === 'final') {
            $value = $meta['price'] !== '' ? $this->parsePriceNumber($meta['price']) : null;
            if ($value !== null && $value > 0) {
                $meta['price'] = $this->botText('PRICE_FINAL', ['{price}' => $this->botNumber($value), '{currency}' => $meta['currency']]);
            }

            return;
        }

        $vatPercent = (float) str_replace(',', '.', (string) $this->params->get('vat_rate', '23'));
        if ($vatPercent < 0 || $vatPercent > 100) {
            $vatPercent = 23.0;
        }
        $vatFactor = 1 + $vatPercent / 100;

        $currency   = $meta['currency'] !== '' ? $meta['currency'] : 'PLN';
        $priceNet   = null;
        $priceGross = null;
        $number     = '(\d[\d ]*(?:[.,]\d{3})*(?:[.,]\d{1,2})?)';

        // Try extracting explicit Netto from text
        if (preg_match('/netto[\s:]*' . $number . '/iu', $priceText, $m)
            || preg_match('/' . $number . '\s*(?:zł|pln|eur|€)?\s*netto/iu', $priceText, $m)) {
            $priceNet = $this->parsePriceNumber($m[1]);
        }

        // Try extracting explicit Brutto from text
        if (preg_match('/brutto[\s:]*' . $number . '/iu', $priceText, $m)
            || preg_match('/' . $number . '\s*(?:zł|pln|eur|€)?\s*brutto/iu', $priceText, $m)) {
            $priceGross = $this->parsePriceNumber($m[1]);
        }

        // Zero is not a price (e.g. "Cena netto: na zapytanie" or "0,00 zł")
        $priceNet   = ($priceNet !== null && $priceNet > 0) ? $priceNet : null;
        $priceGross = ($priceGross !== null && $priceGross > 0) ? $priceGross : null;

        // Fallback calculation using the configured VAT rate
        if ($priceNet === null && $priceGross === null && $meta['price'] !== '') {
            $rawPrice = $this->parsePriceNumber($meta['price']);
            if ($rawPrice !== null && $rawPrice > 0) {
                if ($priceMode === 'gross' || (stripos($priceText, 'brutto') !== false && stripos($priceText, 'netto') === false)) {
                    $priceGross = $rawPrice;
                } else {
                    $priceNet = $rawPrice;
                }
            }
        }

        if ($priceNet !== null && $priceGross === null) {
            $priceGross = round($priceNet * $vatFactor, 2);
        } elseif ($priceGross !== null && $priceNet === null) {
            $priceNet = round($priceGross / $vatFactor, 2);
        }

        if ($priceNet !== null && $priceGross !== null) {
            $vatLabel = rtrim(rtrim(number_format($vatPercent, 2, '.', ''), '0'), '.') . '%';

            $meta['price_net']   = number_format($priceNet, 2, '.', '');
            $meta['price_gross'] = number_format($priceGross, 2, '.', '');
            $meta['vat_rate']    = $vatLabel;
            $meta['currency']    = $currency;

            $meta['price'] = $this->botText('PRICE_NET_GROSS', ['{net}' => $this->botNumber($priceNet), '{gross}' => $this->botNumber($priceGross),
                '{currency}' => $currency, '{vat}' => $vatLabel]);
        }
    }

    private function buildYamlFrontmatter(array $meta, array $pdfUrls = []): string
    {
        if (empty($meta['title']) && !$meta['is_product']) {
            return '';
        }

        $orderedKeys = [
            'title'        => $meta['title'] ?? '',
            'type'         => $meta['type'] ?? ($meta['is_product'] ? 'product' : 'page'),
            'sku'          => $meta['sku'] ?? '',
            'brand'        => $meta['brand'] ?? '',
            'price'        => $meta['price'] ?? '',
            'price_net'    => $meta['price_net'] ?? '',
            'price_gross'  => $meta['price_gross'] ?? '',
            'vat_rate'     => $meta['vat_rate'] ?? '',
            'currency'     => $meta['currency'] ?? '',
            'availability' => $meta['availability'] ?? '',
            'category'     => $meta['category'] ?? '',
            'url'          => $meta['url'] ?? '',
        ];

        if ($this->merchantContextApplies($meta)) {
            $sellerName = trim((string) $this->params->get('merchant_name', ''));
            $sellerType = trim((string) $this->params->get('merchant_type', ''));

            if ($sellerName !== '') {
                $orderedKeys['seller'] = $sellerName;
            }
            if ($sellerType !== '') {
                $orderedKeys['seller_type'] = $sellerType;
            }
        }

        $yaml = "---\n";
        foreach ($orderedKeys as $key => $val) {
            $val = trim((string) $val);
            if ($val !== '') {
                $yaml .= $key . ': ' . $this->yamlQuote($val) . "\n";
            }
        }

        if (!empty($pdfUrls)) {
            $yaml .= "downloads:\n";
            foreach ($pdfUrls as $downloadUrl) {
                $yaml .= '  - ' . $this->yamlQuote((string) $downloadUrl) . "\n";
            }
        }

        return $yaml . '---';
    }

    private function yamlQuote(string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value));
        // Strip remaining control characters, which are not allowed unescaped in YAML double-quoted scalars
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);

        return '"' . str_replace(['\\', '"'], ['\\\\', '\"'], $value) . '"';
    }

    private function escapeLinkText(string $text): string
    {
        return str_replace(['\\', '[', ']'], ['\\\\', '\[', '\]'], trim(preg_replace('/\s+/u', ' ', $text)));
    }

    private function escapeLinkUrl(string $url): string
    {
        return str_replace([' ', '(', ')'], ['%20', '%28', '%29'], trim($url));
    }

    private function parseNode(\DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
            return preg_replace('/\s+/u', ' ', $node->nodeValue);
        }

        if ($node->nodeType !== XML_ELEMENT_NODE) {
            return '';
        }

        $tag = strtolower($node->nodeName);

        if ($tag === 'table') {
            return "\n\n" . $this->parseTable($node) . "\n\n";
        }

        if ($tag === 'pre') {
            $code = rtrim($node->textContent);
            return $code !== '' ? "\n\n```\n" . str_replace('```', '` ` `', $code) . "\n```\n\n" : '';
        }

        $inner = '';
        foreach ($node->childNodes as $child) {
            $inner .= $this->parseNode($child);
        }
        $inner = trim($inner, " \t\n\r\0\x0B" . self::SOFT_SPACE . self::GLUE);
        $soft  = self::SOFT_SPACE;

        switch ($tag) {
            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
                if ($this->inTableCell) {
                    return "\n" . $inner . "\n";
                }
                return $inner !== '' ? "\n\n" . str_repeat('#', (int) $tag[1]) . ' ' . $inner . "\n\n" : '';
            case 'h5':
            case 'h6':
                if ($this->inTableCell) {
                    return "\n" . $inner . "\n";
                }
                return $inner !== '' ? "\n\n##### " . $inner . "\n\n" : '';
            case 'p':
                return $inner !== '' ? "\n\n" . $inner . "\n\n" : '';
            case 'strong':
            case 'b':
                return $inner !== '' ? $soft . '**' . $inner . '**' . $soft : '';
            case 'em':
            case 'i':
                return $inner !== '' ? $soft . '*' . $inner . '*' . $soft : '';
            case 'code':
                return $inner !== '' ? $soft . '`' . str_replace('`', "'", $inner) . '`' . $soft : '';
            case 'sub':
            case 'sup':
                // "mm²" and "CO₂", not "mm 2"; an index of letters stays next to its symbol ("IΔn")
                if (preg_match('/^[0-9+\-−–()]+$/u', $inner)) {
                    $inner = strtr($inner, array_combine(mb_str_split('0123456789+-−–()'), mb_str_split($tag === 'sup' ? '⁰¹²³⁴⁵⁶⁷⁸⁹⁺⁻⁻⁻⁽⁾' : '₀₁₂₃₄₅₆₇₈₉₊₋₋₋₍₎')));
                }
                return $inner !== '' ? self::GLUE . $inner : '';
            case 'a':
                $href = trim($node->getAttribute('href'));
                if ($href !== '' && stripos($href, 'javascript:') !== 0 && !str_starts_with($href, '#') && $inner !== '') {
                    return $soft . '[' . $inner . '](' . $this->escapeLinkUrl($this->toAbsoluteUrl($href, Uri::root())) . ')' . $soft;
                }
                return $soft . $inner . $soft;
            case 'li':
                $parent = $node->parentNode;
                if ($parent && strtolower($parent->nodeName) === 'ol') {
                    $position = 1;
                    for ($s = $node->previousSibling; $s !== null; $s = $s->previousSibling) {
                        if ($s instanceof \DOMElement && strtolower($s->nodeName) === 'li') {
                            $position++;
                        }
                    }
                    return "\n" . $position . '. ' . $inner;
                }
                return "\n* " . $inner;
            case 'option':
                // Gridbox 3 shows the variants of a product as a <select> (Gridbox 2 as a list); its empty
                // choice ("Select") is a prompt, not a variant
                if ($inner === '' || ($node->hasAttribute('value') && trim($node->getAttribute('value')) === '')) {
                    return '';
                }
                return "\n* " . $inner;
            case 'ul':
            case 'ol':
            case 'select':
                return "\n\n" . $inner . "\n\n";
            case 'br':
                return "\n";
            case 'hr':
                return "\n\n---\n\n";
            case 'blockquote':
                return "\n\n> " . str_replace("\n", "\n> ", $inner) . "\n\n";
            case 'div':
            case 'section':
            case 'article':
            case 'main':
            case 'aside':
            case 'figure':
            case 'figcaption':
            case 'address':
            case 'details':
            case 'summary':
            case 'dl':
            case 'dt':
            case 'dd':
            case 'center':
                // Block containers: keep a paragraph break, otherwise headings from nested blocks
                // ended up glued to the preceding text ("...text.  ### Heading")
                return $inner !== '' ? "\n\n" . $inner . "\n\n" : '';
            case 'img':
                if (!$this->params->get('show_images', 1)) {
                    return '';
                }
                $src = $this->imageSource($node);
                if ($src === '') {
                    return '';
                }
                $alt = str_replace(['[', ']'], ['\[', '\]'], trim($node->getAttribute('alt')));
                $image = '![' . $alt . '](' . $this->escapeLinkUrl($this->toAbsoluteUrl($src, Uri::root())) . ')';
                return $this->inTableCell ? $soft . $image . $soft : "\n" . $image . "\n";
            default:
                return $soft . $inner . $soft;
        }
    }

    /**
     * The real address of an image. Gridbox (and other lazy loaders) put a placeholder into src and
     * the image into data-gridbox-lazyload-src / data-src; placeholders and inline data are skipped.
     */
    private function imageSource(\DOMElement $node): string
    {
        foreach (['data-gridbox-lazyload-src', 'data-src', 'data-lazy-src', 'src'] as $attribute) {
            $src = trim($node->getAttribute($attribute));
            if ($src !== '' && !str_starts_with($src, 'data:') && !str_contains($src, 'default-lazy-load.')) {
                return $src;
            }
        }

        return '';
    }

    /** Images of Gridbox slideshows (product galleries) are background images: each becomes an <img>. */
    private function slideshowImagesToImg(\DOMXPath $xpath, \DOMDocument $dom): void
    {
        $nodes = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " ba-slideshow-img ")]');
        if (!$nodes instanceof \DOMNodeList) {
            return;
        }
        $seen = [];
        foreach (iterator_to_array($nodes) as $node) {
            $style = $node->getAttribute('style') . ' ' . $node->getAttribute('data-gridbox-lazyload-style');
            if (!preg_match('/background-image\s*:\s*url\(\s*[\'"]?([^\'")]+)/i', $style, $m)) {
                continue;
            }
            $src = html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($src === '' || isset($seen[$src]) || str_starts_with($src, 'data:') || str_contains($src, 'default-lazy-load.')) {
                continue;
            }
            $seen[$src] = true;
            $img = $dom->createElement('img');
            $img->setAttribute('src', $src);
            $img->setAttribute('alt', trim($node->getAttribute('aria-label') ?: $node->getAttribute('title')));
            $node->appendChild($img);
        }
    }

    /**
     * Trim leading/trailing blanks of every line and collapse blank lines, leaving fenced code intact.
     */
    private function normalizeWhitespace(string $md): string
    {
        // a failure of the regular expression (very large page) leaves the text as it is
        $parts = preg_split('/(\n```\n.*?\n```\n)/s', $md, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$md];

        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                continue;
            }
            $part      = $this->resolveSoftSpaces($part);
            $part      = preg_replace('/^[ \t]+|[ \t]+$/m', '', $part);
            $parts[$i] = preg_replace('/ {2,}/', ' ', $part);
        }

        $md = implode('', $parts);

        return preg_replace('/\n{3,}/', "\n\n", $md) ?? $md;
    }

    /** Soft spaces next to a real one or to punctuation ("[link](…)." and not "[link](…) .") go away, the others become spaces. */
    private function resolveSoftSpaces(string $text): string
    {
        $soft = self::SOFT_SPACE;
        $text = preg_replace('/' . $soft . '*[ \t][ \t' . $soft . ']*/', ' ', $text);
        $text = preg_replace('/' . $soft . '*' . self::GLUE . '/', '', $text);
        $text = preg_replace('/' . $soft . '+(?=[.,;:!?%)\]}…”»])|(?<=[(\[{„“«])' . $soft . '+/u', '', $text) ?? $text;

        return preg_replace('/' . $soft . '+/', ' ', $text);
    }

    /**
     * A table cell on one line, with its links, images and emphasis; paragraphs and list items are
     * separated by <br>. A nested table or code block has no form inside a cell: its text only.
     */
    private function parseTableCell(\DOMElement $cell): string
    {
        if ($cell->getElementsByTagName('table')->length || $cell->getElementsByTagName('pre')->length) {
            $text = trim(preg_replace('/\s+/u', ' ', $cell->textContent));
        } else {
            $lines             = [];
            $this->inTableCell = true;
            foreach ($cell->childNodes as $child) {
                $lines[] = $this->parseNode($child);
            }
            $this->inTableCell = false;
            $lines = preg_split('/\n/', $this->resolveSoftSpaces(implode('', $lines)));
            $lines = array_map(fn (string $line): string => trim(preg_replace('/\s+/u', ' ', $line)), $lines);
            $text  = implode('<br>', array_filter($lines, fn (string $line): bool => $line !== ''));
        }

        return str_replace('|', '\|', $text);
    }

    private function parseTable(\DOMNode $table): string
    {
        $rows    = [];
        $maxCols = 0;

        foreach ($table->getElementsByTagName('tr') as $tr) {
            // rows of a nested table are in the text of its cell
            for ($owner = $tr->parentNode; strtolower($owner->nodeName) !== 'table'; $owner = $owner->parentNode);
            if (!$owner->isSameNode($table)) {
                continue;
            }
            $row = [];
            foreach ($tr->childNodes as $cell) {
                if ($cell->nodeType === XML_ELEMENT_NODE && in_array(strtolower($cell->nodeName), ['th', 'td'], true)) {
                    $row[] = $this->parseTableCell($cell);
                }
            }
            if (!empty($row)) {
                $maxCols = max($maxCols, count($row));
                $rows[]  = $row;
            }
        }

        if (empty($rows)) {
            return '';
        }

        $output        = "\n";
        $headerCreated = false;

        foreach ($rows as $row) {
            $row     = array_pad($row, $maxCols, '');
            $output .= '| ' . implode(' | ', $row) . " |\n";
            if (!$headerCreated) {
                $output       .= '| ' . implode(' | ', array_fill(0, $maxCols, '---')) . " |\n";
                $headerCreated = true;
            }
        }

        return $output . "\n";
    }

    /**
     * The links of /llms.txt are built from the address of the request that generates it. A visitor's
     * request may carry any Host header, so a generation started by a visitor runs only when the
     * address is the site's own: $live_site of the Global Configuration, or the address recorded when
     * an administrator saved the settings or generated the file.
     */
    private function isTrustedHost(): bool
    {
        // never from the command line (Scheduler): Joomla builds no links of the site there, not even
        // with $live_site or --live-site (Uri::root() and the router throw)
        if ($this->getApplication()->isClient('cli')) {
            return false;
        }
        if (trim((string) $this->getApplication()->get('live_site', '')) !== '') {
            return true;
        }
        $base = @file_get_contents(self::llmsDir() . '/llms.base');

        return is_string($base) && $base !== '' && hash_equals(trim($base), rtrim(Uri::root(), '/'));
    }

    /** Now in the site's time zone (Gridbox stores and compares its publishing dates in it). */
    private function siteNow(): string
    {
        try {
            $zone = new \DateTimeZone((string) $this->getApplication()->get('offset', 'UTC') ?: 'UTC');
        } catch (\Throwable $e) {
            $zone = new \DateTimeZone('UTC');
        }

        return (new \DateTime('now', $zone))->format('Y-m-d H:i:s');
    }

    /** Remembers the site address (called in administrator requests only). */
    private function recordSiteBase(): void
    {
        @file_put_contents(self::llmsDir() . '/llms.base', rtrim(Uri::root(), '/'));
    }

    /**
     * Folder of the generated /llms.txt and of what the plugin knows about it (llms.owner, llms.base…). Not
     * the cache: "Clear Cache" of Joomla deletes that, and with it the only copy of a file kept by hand
     * and the site address, without which /llms.txt is not made again. Where the folder of the plugin is
     * read-only, it is the cache after all.
     */
    private static function llmsDir(): string
    {
        foreach ([JPATH_PLUGINS . '/system/aimarkdown/state', JPATH_CACHE . '/plg_system_aimarkdown'] as $dir) {
            if ((is_dir($dir) || @mkdir($dir, 0755, true) || is_dir($dir)) && is_writable($dir)) {
                break;
            }
        }

        return $dir;
    }

    private function getLlmsFilePath(): string
    {
        return self::llmsDir() . '/llms.txt';
    }

    /** The file visitors get at /llms.txt: one in the root of the site is served by the web server itself, before Joomla. */
    public static function publishedLlmsFile(): string
    {
        $root = JPATH_ROOT . '/llms.txt';

        return is_file($root) ? $root : self::llmsDir() . '/llms.txt';
    }

    /**
     * Whether the web server sends the address of a missing .txt file to Joomla. Not so without URL
     * rewriting or where it answers for static files itself (nginx): /llms.txt has to be a real file there.
     * Null: no answer (the server cannot open its own address, or is overloaded), nothing is known.
     */
    private function rootFilesReachJoomla(): ?bool
    {
        try {
            $response = (new HttpFactory())->getHttp()->get(rtrim(Uri::root(), '/') . '/' . self::LLMS_CHECK_FILE . '?t=' . time(), [], 5);

            $status   = (int) $response->getStatusCode();

            return $status >= 500 ? null : $status === 200 && trim((string) $response->getBody()) === self::LLMS_CHECK_FILE;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** the SHA-256 of the file this plugin wrote last: what tells its file in the root of the site from one kept by hand */
    private function getLlmsOwnerPath(): string
    {
        return self::llmsDir() . '/llms.owner';
    }

    /**
     * The file in the root of the site was made by the plugin and nobody has changed it since. Files of
     * versions before 1.6.8 left no hash: those count as ours when the plugin has ever tried to generate one.
     */
    private function isOwnRootFile(): bool
    {
        $owner = $this->getLlmsOwnerPath();

        return is_file($owner)
            ? hash_equals(trim((string) @file_get_contents($owner)), (string) @hash_file('sha256', JPATH_ROOT . '/llms.txt'))
            : is_file(self::llmsDir() . '/llms.attempt');
    }

    /**
     * One at a time: publishing the generated file and removing it when the generator is switched off.
     * The lock is released with the returned handle.
     *
     * @return resource|false
     */
    private function lockLlmsFiles()
    {
        $lock = @fopen(self::llmsDir() . '/llms.publish.lock', 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }
        clearstatcache();

        return $lock;
    }

    /**
     * A file in the root of the site that is not ours is copied to llms.original.txt before it is replaced.
     * An earlier copy (the administrator has put a newer file there since) stays under its date.
     */
    private function keepForeignRootFile(): bool
    {
        $root     = JPATH_ROOT . '/llms.txt';
        $original = self::llmsDir() . '/llms.original.txt';
        if (!is_file($root) || $this->isOwnRootFile()) {
            return true;
        }
        if (is_file($original)) {
            if (hash_file('sha256', $original) === hash_file('sha256', $root)) {
                return true;
            }
            if (!@rename($original, self::llmsDir() . '/llms.original.' . gmdate('Ymd-His', (int) filemtime($original)) . '.txt')) {
                return false;
            }
        }

        return @copy($root, $original);
    }

    /**
     * Puts the generated text where visitors get it: served by the plugin (visits are counted, the encoding
     * is sent), or, where /llms.txt cannot reach Joomla, a file in the root of the site. Only one of the two
     * stays. Not when the generator was switched off while the text was being made (no llms.attempt).
     */
    private function publishLlmsTxt(string $txt, bool $viaJoomla): bool
    {
        $lock = $this->lockLlmsFiles();
        $root = JPATH_ROOT . '/llms.txt';
        $file = $this->getLlmsFilePath();
        if (!is_file(self::llmsDir() . '/llms.attempt')) {
            return false;
        }
        if ($viaJoomla) {
            $done = $this->writeFile($file, $txt) && (!is_file($root) || @unlink($root));
        } elseif ($done = $this->writeFile($root, $txt)) {
            @unlink($file);
        }
        if ($done) {
            @file_put_contents($this->getLlmsOwnerPath(), hash('sha256', $txt));
        }
        clearstatcache();

        return $done;
    }

    /**
     * Removes the generated /llms.txt. A file in the root of the site kept by hand (or edited after the
     * plugin wrote it) stays. The file that was there before (llms.original.txt) is put back; when that
     * fails, llms.owner stays and the next save of the settings tries again.
     */
    private function removeOwnLlmsFile(): void
    {
        $lock     = $this->lockLlmsFiles();
        $dir      = self::llmsDir();
        $root     = JPATH_ROOT . '/llms.txt';
        $original = $dir . '/llms.original.txt';
        @unlink($this->getLlmsFilePath());
        if (!is_file($this->getLlmsOwnerPath()) && !is_file($dir . '/llms.attempt')) {
            return;
        }
        $own = !is_file($root) || $this->isOwnRootFile();
        // also tells a generation that is running not to publish its text
        @unlink($dir . '/llms.attempt');
        if ($own) {
            $done = !is_file($root) || @unlink($root);
            if (is_file($original)) {
                $done = @copy($original, $root) && @unlink($original);
            }
            if (!$done) {
                return;
            }
        }
        // the plugin no longer manages the file: a /llms.txt written by hand afterwards is not taken for its own
        @unlink($this->getLlmsOwnerPath());
    }

    /**
     * Check if /llms.txt needs to be regenerated based on configured interval.
     * Attempts are throttled, so an unwritable site root no longer triggers a full
     * rebuild (dozens of DB queries) on every single page view.
     */
    private function isLlmsRegenerationDue(): bool
    {
        // what visitors get: after a failed publication it is still the old file, tried again
        $filePath = self::publishedLlmsFile();
        $interval = max(3600, (int) $this->params->get('llms_auto_interval', 86400));

        // content saved since (llms.stale): made again without waiting for the interval
        if (is_file($filePath) && (time() - (int) filemtime($filePath)) <= $interval && !is_file(self::llmsDir() . '/llms.stale')) {
            return false;
        }

        $marker = self::llmsDir() . '/llms.attempt';

        return !is_file($marker) || (time() - (int) filemtime($marker)) >= self::LLMS_RETRY_SECONDS;
    }

    /**
     * Run by the routine of the Joomla Scheduler (plugin "Task - AI Markdown for Gridbox"), from a page
     * view (lazy scheduler) or web cron: the links are built from the request's address, so it works only
     * where that address is the site's own, and never from the command line (see isTrustedHost()).
     */
    public function regenerateLlmsTxtByTask(): array
    {
        $this->loadLanguage();
        if (!(bool) $this->params->get('enable_llmstxt', 0)) {
            return ['success' => false, 'message' => Text::_('PLG_SYSTEM_AIMARKDOWN_TASK_LLMS_DISABLED')];
        }
        if (!$this->isTrustedHost()) {
            return ['success' => false, 'message' => Text::_('PLG_SYSTEM_AIMARKDOWN_TASK_UNKNOWN_HOST')];
        }

        $result = $this->generateLlmsTxtFile();
        if (!empty($result['success'])) {
            $result['message'] .= ' ' . Text::sprintf('PLG_SYSTEM_AIMARKDOWN_TASK_LINKS', (int) $result['links_count'], (string) $result['size']);
        }

        return $result;
    }

    /**
     * Generate the /llms.txt file in the site root directory according to https://llmstxt.org.
     */
    public function generateLlmsTxtFile(): array
    {
        $stateDir = self::llmsDir();

        // Only one generator at a time (several visitors may hit the regeneration window together)
        $lock = @fopen($stateDir . '/llms.lock', 'c');
        if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return ['success' => false, 'message' => Text::_('PLG_SYSTEM_AIMARKDOWN_LLMS_IN_PROGRESS')];
        }

        if (!$this->keepForeignRootFile()) {
            if ($lock) {
                fclose($lock);
            }
            return ['success' => false, 'message' => Text::_('PLG_SYSTEM_AIMARKDOWN_LLMS_WRITE_ERROR')];
        }

        @touch($stateDir . '/llms.attempt');
        // removed before the build: content saved while it runs marks the file stale again
        $wasStale = @unlink($stateDir . '/llms.stale');

        // large stores: thousands of routed links; the visitor's connection is not needed any more
        @ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        try {
            $result = $this->buildLlmsTxtFile();
        } catch (\Throwable $e) {
            // details only in the Joomla log (or with debugging on): the message may name tables and paths
            $this->logError($e);

            $result = ['success' => false, 'message' => Text::sprintf('PLG_SYSTEM_AIMARKDOWN_LLMS_GENERATE_ERROR',
                defined('JDEBUG') && JDEBUG ? $e->getMessage() : Text::_('PLG_SYSTEM_AIMARKDOWN_SEE_LOG'))];
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        // failed: the changed content still waits (tried again after LLMS_RETRY_SECONDS)
        if ($wasStale && empty($result['success'])) {
            @touch($stateDir . '/llms.stale');
        }

        return $result;
    }

    private function buildLlmsTxtFile(): array
    {
        $app         = $this->getApplication();
        $siteTitle   = $this->decodeEntities(trim((string) $this->params->get('llms_site_title', '')) ?: (string) $app->get('sitename', 'Website'));
        // the texts of /llms.txt in the site's default language (also when a visitor's page view in
        // another language starts the regeneration)
        $this->contentTag = '';
        $siteSummary = trim((string) $this->params->get('llms_site_summary', ''));
        $rootUri     = rtrim(Uri::root(), '/');
        $publicLevels = array_values(array_unique(array_map('intval', Access::getAuthorisedViewLevels(0)))) ?: [1];

        // Parse excluded URLs
        $excludeList = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) $this->params->get('llms_exclude_urls', '')) ?: [] as $line) {
            $clean = trim($line);
            if ($clean !== '') {
                $excludeList[] = str_replace($rootUri, '', $clean);
            }
        }

        $txt = '# ' . $this->escapeLinkText($siteTitle) . "\n\n";

        if ($siteSummary !== '') {
            $txt .= '> ' . trim(preg_replace('/\s+/u', ' ', $siteSummary)) . "\n\n";
        }

        $db              = $this->getDatabase();
        $tables          = $db->getTableList();
        $descLength      = max(50, min(500, (int) $this->params->get('llms_desc_length', 130)));
        $addedUrls       = [];
        $totalLinksCount = 0;

        // pages whose title contains one of these words are left out (e.g. "[ZAKOŃCZONE]" of ended promotions)
        $excludeTitles = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) $this->params->get('llms_exclude_titles', '')) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $excludeTitles[] = mb_strtolower($line);
            }
        }

        // a link without a description instead of the same generic sentence under hundreds of links
        $skipGeneric = (bool) $this->params->get('llms_skip_generic', 1);
        $generic     = fn (string $key, array $vars, string $setting): string => $skipGeneric ? '' : $this->botText($key, $vars, $setting);

        $addLink = function (string $title, string $url, string $desc, string &$section) use (&$addedUrls, &$totalLinksCount, $excludeList, $excludeTitles): void {
            if ($url === '' || isset($addedUrls[$url]) || $this->isUrlExcluded($url, $excludeList)) {
                return;
            }
            $title = $this->decodeEntities($title);
            $lower = mb_strtolower($title);
            foreach ($excludeTitles as $word) {
                if (mb_strpos($lower, $word) !== false) {
                    return;
                }
            }
            $section .= '- [' . $this->escapeLinkText($title) . '](' . $this->escapeLinkUrl($url) . ')' . ($desc !== '' ? ': ' . $desc : '') . "\n";
            $addedUrls[$url] = true;
            $totalLinksCount++;
        };

        // 1. Core Pages (public top-level site menu items, real routes instead of "/alias")
        $menuType = trim((string) $this->params->get('llms_menutype', ''));
        $query    = $db->getQuery(true)
            ->select($db->quoteName(['id', 'title', 'path', 'home', 'language', 'link', 'params']))
            ->from($db->quoteName('#__menu'))
            ->where($db->quoteName('client_id') . ' = 0')
            ->where($db->quoteName('published') . ' = 1')
            ->where($db->quoteName('level') . ' = 1')
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->where($db->quoteName('access') . ' IN (' . implode(',', $publicLevels) . ')')
            ->order($db->quoteName('lft') . ' ASC');

        if ($menuType !== '') {
            $query->where($db->quoteName('menutype') . ' = ' . $db->quote($menuType));
        }

        $sectionContent = '';
        foreach ($db->setQuery($query)->loadAssocList() ?: [] as $item) {
            $url = $this->siteLink('index.php?Itemid=' . (int) $item['id'])
                ?: ((int) $item['home'] === 1 ? $rootUri . '/' : $rootUri . '/' . $item['path']);
            $itemDesc = $this->menuItemDescription($item, $db, $tables);
            $addLink($item['title'], $url, $itemDesc !== '' ? $this->truncate($itemDesc, $descLength) : $generic('LLMS_DESC_PAGE', [
                '{title}' => $this->escapeLinkText($this->decodeEntities((string) $item['title'])), '{site}' => $this->escapeLinkText($siteTitle)], 'llms_desc_page'),
                $sectionContent);
        }
        if ($sectionContent !== '') {
            $txt .= '## ' . $this->botText('LLMS_SECTIONS', [], 'llms_title_sections') . "\n\n" . $sectionContent . "\n";
        }

        $gridboxUrlMode   = (string) $this->params->get('llms_gridbox_url_mode', 'menu');
        $useGridboxRouter = in_array($gridboxUrlMode, ['menu', 'router'], true);
        $gridboxMenu      = $gridboxUrlMode === 'menu'
            ? $this->loadGridboxMenuMap($db, $publicLevels, $rootUri)
            : ['apps' => [], 'pages' => []];

        // 2. Balbooa Gridbox Categories & Apps
        if (in_array($db->replacePrefix('#__gridbox_categories'), $tables, true)) {
            $catColumns = $db->getTableColumns('#__gridbox_categories');
            $selectCat  = ['id', 'title'];
            foreach (['alias', 'app_id', 'description', 'meta_description'] as $column) {
                if (isset($catColumns[$column])) {
                    $selectCat[] = $column;
                }
            }

            $query = $db->getQuery(true)
                ->select($db->quoteName($selectCat))
                ->from($db->quoteName('#__gridbox_categories'))
                ->order($db->quoteName('id') . ' ASC');

            if (isset($catColumns['published'])) {
                $query->where($db->quoteName('published') . ' = 1');
            }
            if (isset($catColumns['access'])) {
                $query->where($db->quoteName('access') . ' IN (' . implode(',', $publicLevels) . ')');
            }

            $sectionContent = '';
            foreach ($db->setQuery($query)->loadAssocList() ?: [] as $cat) {
                $url = '';
                if ($useGridboxRouter && !empty($cat['app_id'])) {
                    $url = $this->gridboxLink(
                        'index.php?option=com_gridbox&view=blog&app=' . (int) $cat['app_id'] . '&id=' . (int) $cat['id'],
                        $gridboxMenu['apps'][(int) $cat['app_id']] ?? ''
                    );
                }
                if ($url === '') {
                    $catSlug = !empty($cat['alias']) ? $cat['alias'] : OutputFilter::stringURLSafe($cat['title']);
                    $url     = $rootUri . '/' . $catSlug;
                }

                $catDesc = $this->htmlToPlainText((string) ($cat['meta_description'] ?? '') ?: (string) ($cat['description'] ?? ''));
                $catDesc = $catDesc !== ''
                    ? $this->truncate($catDesc, $descLength)
                    : $generic('LLMS_DESC_CATEGORY', ['{title}' => $this->escapeLinkText($this->decodeEntities((string) $cat['title']))], 'llms_desc_category');

                $addLink($cat['title'], $url, $catDesc, $sectionContent);
            }
            if ($sectionContent !== '') {
                $txt .= '## ' . $this->botText('LLMS_CATEGORIES', [], 'llms_title_categories') . "\n\n" . $sectionContent . "\n";
            }
        }

        // Pobierz preferencje sortowania i limitu z konfiguracji
        $sortBy   = (string) $this->params->get('llms_sort_by', 'hits');
        $maxItems = max(0, (int) $this->params->get('llms_max_items', 750));

        // 3. Balbooa Gridbox Pages (Sortowane po wyświetleniach / hits). Apps named in the setting
        // "Apps listed first" (e.g. services) get a section of their own above the popular pages.
        if (in_array($db->replacePrefix('#__gridbox_pages'), $tables, true)) {
            $pageColumns  = $db->getTableColumns('#__gridbox_pages');
            $selectFields = ['p.id', 'p.title'];
            foreach (['page_alias', 'app_id', 'intro_text', 'meta_description'] as $column) {
                if (isset($pageColumns[$column])) {
                    $selectFields[] = 'p.' . $column;
                }
            }

            $hitsColumn = isset($pageColumns['hits']) ? 'hits' : (isset($pageColumns['views']) ? 'views' : '');

            $priorityApps  = [];
            $priorityNames = [];
            foreach (preg_split('/\r\n|\r|\n/', (string) $this->params->get('llms_priority_apps', '')) ?: [] as $line) {
                $line = mb_strtolower(trim($line));
                if ($line !== '') {
                    $priorityNames[$line] = true;
                }
            }
            if ($priorityNames !== [] && isset($pageColumns['app_id']) && in_array($db->replacePrefix('#__gridbox_app'), $tables, true)) {
                $appRows = $db->setQuery($db->getQuery(true)->select($db->quoteName(['id', 'title']))->from($db->quoteName('#__gridbox_app'))
                    ->order($db->quoteName('id') . ' ASC'))->loadAssocList() ?: [];
                // in the order the names are written in the setting
                foreach (array_keys($priorityNames) as $name) {
                    foreach ($appRows as $row) {
                        if (mb_strtolower(trim($this->decodeEntities((string) $row['title']))) === $name) {
                            $priorityApps[(int) $row['id']] = $this->decodeEntities((string) $row['title']);
                        }
                    }
                }
            }

            // one section of pages: of the given apps, or of all the others
            $pagesSection = function (array $onlyApps, array $exceptApps) use (
                $db, $pageColumns, $selectFields, $hitsColumn, $publicLevels, $sortBy, $maxItems, $useGridboxRouter, $gridboxMenu,
                $rootUri, $descLength, $addLink, $generic
            ): string {
                $query = $db->getQuery(true)
                    ->select($db->quoteName($selectFields))
                    ->from($db->quoteName('#__gridbox_pages', 'p'));

                if (isset($pageColumns['published'])) {
                    $query->where($db->quoteName('p.published') . ' = 1');
                }
                if (isset($pageColumns['page_access'])) {
                    $query->where($db->quoteName('p.page_access') . ' IN (' . implode(',', $publicLevels) . ')');
                } elseif (isset($pageColumns['access'])) {
                    $query->where($db->quoteName('p.access') . ' IN (' . implode(',', $publicLevels) . ')');
                }
                // as Gridbox lists pages: not in the trash, already published and not ended yet; Gridbox
                // compares these dates with the time of the site's time zone (DateHelper::make())
                $gbNow  = $db->quote($this->siteNow());
                $gbNull = $db->quote($db->getNullDate());
                if (isset($pageColumns['page_category'])) {
                    $query->where($db->quoteName('p.page_category') . ' <> ' . $db->quote('trashed'));
                }
                if (isset($pageColumns['created'])) {
                    $query->where($db->quoteName('p.created') . ' <= ' . $gbNow);
                }
                if (isset($pageColumns['end_publishing'])) {
                    $query->where('(' . $db->quoteName('p.end_publishing') . ' = ' . $gbNull . ' OR ' . $db->quoteName('p.end_publishing') . ' IS NULL OR '
                        . $db->quoteName('p.end_publishing') . ' >= ' . $gbNow . ')');
                }
                if ($onlyApps !== []) {
                    $query->where($db->quoteName('p.app_id') . ' IN (' . implode(',', array_map('intval', $onlyApps)) . ')');
                }
                if ($exceptApps !== []) {
                    $query->where($db->quoteName('p.app_id') . ' NOT IN (' . implode(',', array_map('intval', $exceptApps)) . ')');
                }

                // Sortowanie po wyświetleniach (lub dacie)
                if ($sortBy === 'hits' && $hitsColumn !== '') {
                    $query->order($db->quoteName('p.' . $hitsColumn) . ' DESC, ' . $db->quoteName('p.id') . ' DESC');
                } else {
                    $query->order($db->quoteName('p.id') . ' DESC');
                }

                // Ustaw limit (0 = bez limitu)
                if ($maxItems > 0) {
                    $query->setLimit($maxItems);
                }

                $sectionContent = '';
                foreach ($db->setQuery($query)->loadAssocList() ?: [] as $p) {
                    $url = '';
                    if (isset($gridboxMenu['pages'][(int) $p['id']])) {
                        // The page has its own menu item: its menu route is the canonical URL.
                        $url = $gridboxMenu['pages'][(int) $p['id']];
                    } elseif ($useGridboxRouter) {
                        $url = $this->gridboxLink(
                            'index.php?option=com_gridbox&view=page&id=' . (int) $p['id'],
                            $gridboxMenu['apps'][(int) ($p['app_id'] ?? 0)] ?? ''
                        );
                    }
                    if ($url === '') {
                        $slug = !empty($p['page_alias']) ? $p['page_alias'] : OutputFilter::stringURLSafe($p['title']);
                        $url  = $rootUri . '/' . $slug;
                    }

                    $desc = $this->htmlToPlainText((string) ($p['intro_text'] ?? '') ?: (string) ($p['meta_description'] ?? ''));
                    $desc = $desc !== '' ? $this->truncate($desc, $descLength) : $generic('LLMS_DESC_ITEM', [], 'llms_desc_item');

                    $addLink($p['title'], $url, $desc, $sectionContent);
                }

                return $sectionContent;
            };

            // an app listed first has its pages in a section of its own, in the order of the setting
            foreach ($priorityApps as $appId => $appTitle) {
                $sectionContent = $pagesSection([$appId], []);
                if ($sectionContent !== '') {
                    $txt .= '## ' . $this->escapeLinkText($appTitle) . "\n\n" . $sectionContent . "\n";
                }
            }

            $sectionContent = $pagesSection([], array_keys($priorityApps));
            if ($sectionContent !== '') {
                $sectionTitle = $sortBy === 'hits' ? $this->botText('LLMS_POPULAR', [], 'llms_title_popular') : $this->botText('LLMS_LATEST', [], 'llms_title_latest');
                $txt         .= '## ' . $sectionTitle . "\n\n" . $sectionContent . "\n";
            }
        }

        // 4. Standardowe artykuły Joomla (#__content): only public, published and currently live ones
        if (in_array($db->replacePrefix('#__content'), $tables, true)) {
            $now   = $db->quote(Factory::getDate()->toSql());
            $query = $db->getQuery(true)
                ->select($db->quoteName(['a.id', 'a.catid', 'a.language', 'a.title', 'a.alias', 'a.introtext', 'a.metadesc'], ['id', 'catid', 'language', 'title', 'alias', 'introtext', 'metadesc']))
                ->from($db->quoteName('#__content', 'a'))
                // an article of an unpublished or non-public category is not public either
                ->join('INNER', $db->quoteName('#__categories', 'c') . ' ON ' . $db->quoteName('c.id') . ' = ' . $db->quoteName('a.catid'))
                ->where($db->quoteName('c.published') . ' = 1')
                ->where($db->quoteName('c.access') . ' IN (' . implode(',', $publicLevels) . ')')
                ->where($db->quoteName('a.state') . ' = 1')
                ->where($db->quoteName('a.access') . ' IN (' . implode(',', $publicLevels) . ')')
                ->where('(' . $db->quoteName('a.publish_up') . ' IS NULL OR ' . $db->quoteName('a.publish_up') . ' <= ' . $now . ')')
                ->where('(' . $db->quoteName('a.publish_down') . ' IS NULL OR ' . $db->quoteName('a.publish_down') . ' > ' . $now . ')')
                ->order($sortBy === 'hits'
                    ? $db->quoteName('a.hits') . ' DESC, ' . $db->quoteName('a.id') . ' DESC'
                    : $db->quoteName('a.id') . ' DESC');
            if ($maxItems > 0) {
                $query->setLimit($maxItems);
            }

            $sectionContent = '';
            foreach ($db->setQuery($query)->loadAssocList() ?: [] as $art) {
                $url = $this->siteLink(RouteHelper::getArticleRoute($art['id'] . ':' . $art['alias'], (int) $art['catid'], $art['language']));
                if ($url === '') {
                    $slug = !empty($art['alias']) ? $art['alias'] : OutputFilter::stringURLSafe($art['title']);
                    $url  = $rootUri . '/' . $slug;
                }

                $desc = $this->htmlToPlainText((string) ($art['metadesc'] ?: $art['introtext']));
                $desc = $desc !== '' ? $this->truncate($desc, $descLength) : $generic('LLMS_DESC_ARTICLE', [], 'llms_desc_article');

                $addLink($art['title'], $url, $desc, $sectionContent);
            }

            if ($sectionContent !== '') {
                $txt .= '## ' . $this->botText('LLMS_ARTICLES', [], 'llms_title_articles') . "\n\n" . $sectionContent . "\n";
            }
        }

        // no answer to the check: as it was
        $viaJoomla = $this->rootFilesReachJoomla() ?? self::publishedLlmsFile() === $this->getLlmsFilePath() && is_file($this->getLlmsFilePath());
        if (!$this->publishLlmsTxt($txt, $viaJoomla)) {
            return ['success' => false, 'message' => Text::_('PLG_SYSTEM_AIMARKDOWN_LLMS_WRITE_ERROR')];
        }

        return [
            'success'     => true,
            'message'     => Text::_('PLG_SYSTEM_AIMARKDOWN_LLMS_GENERATED'),
            'date'        => Factory::getDate('now', $app->get('offset', 'UTC'))->format('Y-m-d H:i:s', true),
            'size'        => round(strlen($txt) / 1024, 2) . ' KB',
            'links_count' => $totalLinksCount,
            'path'        => self::publishedLlmsFile(),
            'static'      => !$viaJoomla,
        ];
    }

    /** Atomic write: a bot fetching the file never gets a truncated one. */
    private function writeFile(string $path, string $content): bool
    {
        $tmpPath = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmpPath, $content) !== false && @rename($tmpPath, $path)) {
            return true;
        }
        @unlink($tmpPath);

        return false;
    }

    /**
     * Absolute SEF URL of an internal link, built by the site router (works from admin, too).
     */
    private function siteLink(string $internalUrl): string
    {
        try {
            $url = Route::link('site', $internalUrl, false, Route::TLS_IGNORE, true);
        } catch (\Throwable $e) {
            return '';
        }

        return is_string($url) ? $url : '';
    }

    /**
     * SEF URL of a Gridbox page/category. Gridbox builds its own path segments, but when no menu item
     * points at the Gridbox component Joomla prefixes them with "/component/gridbox" and appends
     * "?Itemid=<home>". Gridbox resolves the same path from the site root, so the prefix and Itemid
     * are dropped: /component/gridbox/cat/page?Itemid=101 -> /cat/page.
     *
     * $menuBase is the URL of the menu item that shows the page's Gridbox app (e.g. https://site/oferta).
     * The canonical URL (and the one in Gridbox's sitemap) lives under it: /oferta/cat/page.
     */
    private function gridboxLink(string $internalUrl, string $menuBase = ''): string
    {
        $url = $this->cleanGridboxUrl($this->siteLink($internalUrl));
        if ($url === '' || $menuBase === '') {
            return $url;
        }

        $parts    = parse_url($url);
        $baseParts = parse_url($menuBase);
        if ($parts === false || $baseParts === false) {
            return $url;
        }

        $basePath = rtrim((string) ($baseParts['path'] ?? ''), '/');
        $path     = (string) ($parts['path'] ?? '/');
        if ($basePath === '' || $path === $basePath || str_starts_with($path, $basePath . '/')) {
            return $url;
        }

        return rtrim($menuBase, '/') . $path
            . (isset($parts['query']) ? '?' . $parts['query'] : '')
            . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }

    /**
     * Public site menu items pointing at Gridbox: app id => URL of the menu item showing that app
     * (menu type "App" or "Category", i.e. view=blog&app=N[&id=category]) and page id => URL of the
     * item showing that page. An item without a category wins over a category item of the same app;
     * otherwise the first category item (menu order) is used — Gridbox builds the full category path
     * under it, e.g. menu "oferta" (Category) -> /oferta/mierniki/.../product.
     *
     * @return array{apps: array<int, string>, pages: array<int, string>}
     */
    private function loadGridboxMenuMap(DatabaseInterface $db, array $publicLevels, string $rootUri): array
    {
        $map         = ['apps' => [], 'pages' => []];
        $appFromRoot = [];

        try {
            $query = $db->getQuery(true)
                ->select($db->quoteName(['id', 'link', 'path', 'home']))
                ->from($db->quoteName('#__menu'))
                ->where($db->quoteName('client_id') . ' = 0')
                ->where($db->quoteName('published') . ' = 1')
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
                ->where($db->quoteName('link') . ' LIKE ' . $db->quote('index.php?option=com_gridbox&%'))
                ->where($db->quoteName('access') . ' IN (' . implode(',', $publicLevels) . ')')
                ->order($db->quoteName('level') . ' ASC, ' . $db->quoteName('lft') . ' ASC');
            $items = $db->setQuery($query)->loadAssocList() ?: [];
        } catch (\Throwable $e) {
            return $map;
        }

        foreach ($items as $item) {
            $vars = [];
            parse_str((string) parse_url((string) $item['link'], PHP_URL_QUERY), $vars);
            $view = (string) ($vars['view'] ?? '');

            if ($view === 'blog' && !empty($vars['app'])) {
                $key    = 'apps';
                $id     = (int) $vars['app'];
                $isRoot = empty($vars['id']);

                // Keep the first item, unless a later one shows the whole app and the kept one is a category.
                if (isset($map[$key][$id]) && (!$isRoot || !empty($appFromRoot[$id]))) {
                    continue;
                }
                $appFromRoot[$id] = $isRoot;
            } elseif ($view === 'page' && !empty($vars['id'])) {
                $key = 'pages';
                $id  = (int) $vars['id'];

                if (isset($map[$key][$id])) {
                    continue;
                }
            } else {
                continue;
            }

            $map[$key][$id] = $this->siteLink('index.php?Itemid=' . (int) $item['id'])
                ?: ((int) $item['home'] === 1 ? $rootUri . '/' : $rootUri . '/' . $item['path']);
        }

        return $map;
    }

    private function cleanGridboxUrl(string $url): string
    {
        if ($url === '' || !preg_match('#/component/gridbox(?=[/?\#]|$)#i', $url)) {
            return $url;
        }

        $parts = parse_url($url);
        if ($parts === false) {
            return $url;
        }

        $path = preg_replace('#/component/gridbox(?=/|$)#i', '', $parts['path'] ?? '', 1);
        $path = ($path === '' || $path === null) ? '/' : $path;

        $query = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);
            unset($query['Itemid']);
        }

        return (isset($parts['scheme']) ? $parts['scheme'] . '://' : '')
            . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . $path
            . ($query ? '?' . http_build_query($query) : '')
            . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }

    /**
     * A description of at most $length characters, cut after the last whole word (never in the middle of
     * one, unless a single word is most of the length) and ended with "…".
     */
    private function truncate(string $text, int $length): string
    {
        $text = trim(str_replace("\u{00A0}", ' ', $text));
        if (mb_strlen($text) <= $length) {
            return $text;
        }
        $cut   = mb_substr($text, 0, $length - 1);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space >= (int) floor($length * 0.6)) {
            $cut = mb_substr($cut, 0, $space);
        }

        // characters, not bytes (rtrim() with "–" or "—" would cut into other letters of UTF-8)
        return (preg_replace('/[\s,;:\-–—(\/]+$/u', '', $cut) ?? $cut) . '…';
    }

    /**
     * The meta description behind a menu item of /llms.txt: the item's own (Page Display > Meta
     * Description), else the one of the page it shows — a Gridbox page, a Gridbox category or app, a
     * Joomla article or category. Plain text; "" when there is none (the generic text is used then).
     */
    private function menuItemDescription(array $item, DatabaseInterface $db, array $tables): string
    {
        $params = json_decode((string) ($item['params'] ?? ''), true);
        $own    = $this->htmlToPlainText((string) (is_array($params) ? ($params['menu-meta_description'] ?? '') : ''));
        if ($own !== '') {
            return $own;
        }

        $vars = [];
        parse_str((string) parse_url((string) ($item['link'] ?? ''), PHP_URL_QUERY), $vars);
        $option = (string) ($vars['option'] ?? '');
        $view   = (string) ($vars['view'] ?? '');
        $id     = (int) ($vars['id'] ?? 0);
        $lookup = null;
        if ($option === 'com_gridbox' && $view === 'page' && $id > 0) {
            $lookup = ['#__gridbox_pages', 'meta_description', $id];
        } elseif ($option === 'com_gridbox' && $view === 'blog' && $id > 0) {
            $lookup = ['#__gridbox_categories', 'meta_description', $id];
        } elseif ($option === 'com_gridbox' && $view === 'blog' && !empty($vars['app'])) {
            $lookup = ['#__gridbox_app', 'meta_description', (int) $vars['app']];
        } elseif ($option === 'com_content' && $view === 'article' && $id > 0) {
            $lookup = ['#__content', 'metadesc', $id];
        } elseif ($option === 'com_content' && $view === 'category' && $id > 0) {
            $lookup = ['#__categories', 'metadesc', $id];
        }
        if ($lookup === null || !in_array($db->replacePrefix($lookup[0]), $tables, true)) {
            return '';
        }

        try {
            if (!isset($db->getTableColumns($lookup[0])[$lookup[1]])) {
                return '';
            }
            $columns = $db->getTableColumns($lookup[0]);
            $levels  = implode(',', array_values(array_unique(array_map('intval', Access::getAuthorisedViewLevels(0)))) ?: [1]);
            $query   = $db->getQuery(true)
                ->select($db->quoteName($lookup[1]))
                ->from($db->quoteName($lookup[0]))
                ->where($db->quoteName('id') . ' = ' . (int) $lookup[2]);
            // the description of a page that visitors cannot see is not written into a public file
            foreach (['published' => 1, 'state' => 1] as $column => $value) {
                if (isset($columns[$column])) {
                    $query->where($db->quoteName($column) . ' = ' . $value);
                }
            }
            foreach (['access', 'page_access'] as $column) {
                if (isset($columns[$column])) {
                    $query->where($db->quoteName($column) . ' IN (' . $levels . ')');
                }
            }
            $value = (string) $db->setQuery($query)->loadResult();
        } catch (\Throwable $e) {
            return '';
        }

        return $this->htmlToPlainText($value);
    }

    /**
     * Check if a given URL matches any rule in the exclude list. A path ("/blog") matches whole parts of
     * the address: /blog and /blog/post, not /blog-news ("/blog*" does); other text matches anywhere.
     */
    private function isUrlExcluded(string $url, array $excludeList): bool
    {
        $path = preg_replace('~^https?://[^/]+~i', '', $url);
        foreach ($excludeList as $rule) {
            $rule    = trim($rule);
            $pattern = '~' . str_replace('\*', '.*', preg_quote($rule, '~')) . '(?:(?<=/)|(?=[/?#.]|$))~iu';
            if ($rule !== '' && (str_starts_with($rule, '/') ? preg_match($pattern, $path) === 1 : stripos($url, $rule) !== false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Automatically format text as a Markdown blockquote (>), supporting multiline text without double-quoting.
     */
    private function formatAsBlockquote(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }

        $formatted = [];

        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $trimmedLine = trim($line);
            if ($trimmedLine === '') {
                $formatted[] = '>';
            } elseif (str_starts_with($trimmedLine, '>')) {
                $formatted[] = $line;
            } else {
                $formatted[] = '> ' . $line;
            }
        }

        return implode("\n", $formatted);
    }
}
