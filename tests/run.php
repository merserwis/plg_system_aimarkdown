<?php
/**
 * Tests of AI Markdown for Gridbox, run inside a Joomla 5/6 site with Gridbox (the code of this repository,
 * not the installed copy):
 *   docker cp tests <container>:/tmp/aimd-tests && docker cp source <container>:/tmp/aimd-tests/source
 *   docker exec -w /var/www/html -u www-data <container> php /tmp/aimd-tests/run.php [--update]
 * (as the web server's user, like the site). Nothing of the site is changed.
 * --update writes the expected Markdown of the fixtures again (check the diff before committing it).
 */
const _JEXEC = 1;
$site = getcwd();
define('JPATH_BASE', $site);
require JPATH_BASE . '/includes/defines.php';
require JPATH_BASE . '/includes/framework.php';

use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;

$_SERVER['HTTP_HOST']   = 'www.example.com';
$_SERVER['HTTPS']       = 'on';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['REQUEST_URI'] = '/sklep/mi-3107';

$container = Factory::getContainer();
foreach (['session.web', 'session', 'JSession', \Joomla\CMS\Session\Session::class, \Joomla\Session\Session::class, \Joomla\Session\SessionInterface::class] as $alias) {
    $container->alias($alias, 'session.web.site');
}
$app = $container->get(SiteApplication::class);
Factory::$application = $app;
$app->loadLanguage();

// the code of the repository, not the installed plugin
JLoader::registerNamespace('Merserwis\\Plugin\\System\\AiMarkdown', __DIR__ . '/source/src');

$params = json_encode(['enable_cache' => 0, 'enable_analytics' => 0, 'enable_llmstxt' => 1, 'merchant_name' => 'Merserwis',
    'merchant_header_text' => 'Oficjalny dystrybutor: {title} ({sku}).', 'merchant_footer_text' => 'Zamów: {url}']);
$config = ['name' => 'aimarkdown', 'type' => 'system', 'params' => $params];
$first  = (new ReflectionMethod(CMSPlugin::class, '__construct'))->getParameters()[0] ?? null;
$plugin = $first && (string) $first->getType() === DispatcherInterface::class
    ? new Merserwis\Plugin\System\AiMarkdown\Extension\AiMarkdown($container->get(DispatcherInterface::class), $config)
    : new Merserwis\Plugin\System\AiMarkdown\Extension\AiMarkdown($config);
$plugin->setApplication($app);
$plugin->setDatabase($container->get(DatabaseInterface::class));

$call = fn (string $method, ...$args) => (new ReflectionMethod($plugin, $method))->invoke($plugin, ...$args);

$failed = 0;
$check  = function (string $name, $actual, $expected) use (&$failed): void {
    if ($actual === $expected) {
        echo "ok   $name\n";
        return;
    }
    $failed++;
    echo "FAIL $name\n     expected: " . var_export($expected, true) . "\n     actual:   " . var_export($actual, true) . "\n";
};

// content negotiation (RFC 9110: q=0 means "not acceptable")
$check('accept markdown', $call('acceptsMarkdown', 'text/markdown'), true);
$check('accept markdown among others', $call('acceptsMarkdown', 'text/html, text/markdown;q=0.9'), true);
$check('accept markdown q=0', $call('acceptsMarkdown', 'text/html, text/markdown;q=0'), false);
$check('accept html only', $call('acceptsMarkdown', 'text/html,*/*'), false);

// prices
$check('price 4890.00', $call('parsePriceNumber', '4890.00'), 4890.0);
$check('price 1 234,56', $call('parsePriceNumber', '1 234,56'), 1234.56);
$check('price 1,234 (English grouping)', $call('parsePriceNumber', '1,234'), 1234.0);
$check('price 1.234,50 zł', $call('parsePriceNumber', '1.234,50 zł'), 1234.5);

// bots
$check('bot GPTBot', $call('detectAiBot', 'Mozilla/5.0 AppleWebKit/537.36; compatible; GPTBot/1.2; +https://openai.com/gptbot'), 'OpenAI GPTBot');
$check('bot Claude-User', $call('detectAiBot', 'Mozilla/5.0 (compatible; Claude-User/1.0; +Claude-User@anthropic.com)'), 'Anthropic Claude User');
$check('browser is not a known bot', str_starts_with($call('detectAiBot', 'Mozilla/5.0 (X11; Linux x86_64) Chrome/140.0 Safari/537.36'), 'Other: '), true);

// .md addresses (llmstxt.org)
foreach (['/sklep/mi-3107.md' => '/sklep/mi-3107', '/index.html.md' => '/', '/blog/index.html.md' => '/blog/',
    '/strona.html.md' => '/strona.html', '/sklep/mi-3107' => '/sklep/mi-3107'] as $path => $expected) {
    $app->getInput()->set('output', '');
    Uri::getInstance()->setPath($path);
    $call('routeMarkdownSuffix');
    $check(".md route $path", [Uri::getInstance()->getPath(), $app->getInput()->get('output')], [$expected, $path === $expected ? '' : 'markdown']);
}
Uri::getInstance()->setPath('/sklep/mi-3107');

// Gridbox saves (the editor through the site): only a POST that changes something, from a user who may
// edit in Gridbox, counts as a change (the cache is then emptied when the request ends)
$db        = $container->get(DatabaseInterface::class);
$superUser = 0;
foreach ($db->setQuery('SELECT id FROM #__users WHERE block = 0 ORDER BY id')->loadColumn() as $id) {
    if (Joomla\CMS\User\User::getInstance((int) $id)->authorise('core.admin')) {
        $superUser = (int) $id;
        break;
    }
}
foreach ([
    ['guest saves', 0, 'POST', 'editor.gridboxAjaxSave', true],
    ['editor looks up', $superUser, 'POST', 'editor.getItems', true],
    ['list filter without task', $superUser, 'POST', '', true],
    ['editor saves by GET', $superUser, 'GET', 'editor.gridboxAjaxSave', true],
    ['editor saves', $superUser, 'POST', 'editor.gridboxAjaxSave', false],
    ['administrator publishes', $superUser, 'POST', 'pages.publish', false],
] as [$name, $userId, $method, $task, $kept]) {
    $app->getInput()->server->set('REQUEST_METHOD', $method);
    $app->getInput()->set('option', 'com_gridbox');
    $app->getInput()->set('task', $task);
    $app->loadIdentity(Joomla\CMS\User\User::getInstance($userId));
    $check("gridbox: $name", $call('isGridboxChange'), !$kept);
}
$app->getInput()->server->set('REQUEST_METHOD', 'GET');
$app->getInput()->set('option', '');
$app->getInput()->set('task', '');
$app->loadIdentity(Joomla\CMS\User\User::getInstance(0));

// Joomla's page cache must not answer a Markdown request with the cached HTML page
foreach (['markdown' => [false], '' => []] as $output => $expected) {
    $app->getInput()->set('output', $output);
    $event = new Joomla\CMS\Event\PageCache\SetCachingEvent('onPageCacheSetCaching');
    $plugin->onPageCacheSetCaching($event);
    $check('page cache ' . ($output ?: 'html'), $event->getArgument('result', []), $expected);
}
$app->getInput()->set('output', '');

// conversion of the fixtures
$update = in_array('--update', $argv, true);
foreach (glob(__DIR__ . '/fixtures/*.html') as $fixture) {
    $markdown = $call('convertToMarkdown', file_get_contents($fixture), 'https://www.example.com/' . basename($fixture, '.html'));
    $expected = substr($fixture, 0, -5) . '.md';
    if ($update) {
        file_put_contents($expected, $markdown . "\n");
        echo "written " . basename($expected) . "\n";
        continue;
    }
    $check('markdown of ' . basename($fixture), $markdown . "\n", is_file($expected) ? file_get_contents($expected) : '(missing: run with --update)');
}

echo $failed ? "\n$failed failed\n" : "\nall passed\n";
exit($failed ? 1 : 0);
