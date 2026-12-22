<?php
/**
 * Tests of AI Markdown for Gridbox, run inside a Joomla 5/6 site with Gridbox (the code of this repository,
 * not the installed copy): tools/test.sh [container] [--update]
 * (it copies tests/ and source/ into the container anew each time and runs this file as www-data,
 * like the site). Nothing of the site is changed.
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
    ['guest saves', 0, 'POST', 'editor.saveGridbox', true],
    ['editor looks up', $superUser, 'POST', 'editor.getItems', true],
    ['list filter without task', $superUser, 'POST', '', true],
    ['editor saves by GET', $superUser, 'GET', 'editor.saveGridbox', true],
    ['editor saves', $superUser, 'POST', 'editor.saveGridbox', false],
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

// the category, date and author of a post or product (Gridbox 2: intro-post-*, Gridbox 3: ba-content-*)
// and the custom fields are left out when switched off; the rest of the page stays
foreach ([
    'gridbox 3' => ['product-v3', 'Kamera termowizyjna do diagnostyki', ['show_category' => 'Kamery termowizyjne', 'show_date' => '12 maja 2025', 'show_author' => 'Jan Nowak']],
    'gridbox 2' => ['product-v2', 'Tester akumulatorów do 60 V', ['show_category' => 'Testery baterii', 'show_date' => '2 wrzesień 2019', 'show_author' => 'Jan Nowak',
        'show_custom_fields' => 'Hioki E.E. Corporation']],
] as $version => [$fixture, $kept, $settings]) {
    $html = file_get_contents(__DIR__ . "/fixtures/$fixture.html");
    foreach ($settings as $setting => $text) {
        $plugin->params->set($setting, 0);
        $markdown = $call('convertToMarkdown', $html, "https://www.example.com/$fixture");
        $plugin->params->set($setting, 1);
        $check("$version: $setting off", [str_contains($markdown, $text), str_contains($markdown, $kept)], [false, true]);
    }
}

// the price in Gridbox's Add to Cart, without the crossed-out old price of a sale
foreach ([
    'gridbox 2 sale' => ['<div class="ba-add-to-cart-price"><span class="ba-add-to-cart-sale-price-wrapper"><span>zł</span> <span>1 386</span></span>'
        . '<span class="ba-add-to-cart-price-wrapper"><span>zł</span> <span>1 459</span></span></div>', 'zł 1 386'],
    'gridbox 3 sale' => ['<div class="ba-add-to-cart-price-wrapper"><div class="ba-add-to-cart-price-sale">1 459 zł</div><div class="ba-add-to-cart-price">1 386 zł</div></div>', '1 386 zł'],
    'template skipped' => ['<template><div class="ba-add-to-cart-price">0 zł</div></template><div class="ba-add-to-cart-price">9 639 zł</div>', '9 639 zł'],
] as $name => [$html, $expected]) {
    $dom = new DOMDocument();
    @$dom->loadHTML('<html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
    $check("cart price: $name", $call('cartPriceText', new DOMXPath($dom)), $expected);
}
// a price of 0 (on request) is no price of the product
$markdown = $call('convertToMarkdown', '<html><body><div class="ba-gridbox-page"><h1>X</h1><div class="ba-item-add-to-cart"><div class="ba-add-to-cart-sku">'
    . '<div class="ba-add-to-cart-row-value">X-1</div></div><div class="ba-add-to-cart-price">0 zł netto</div></div></div></body></html>', 'https://www.example.com/x');
$check('cart price 0 is no price', [str_contains($markdown, 'sku: "X-1"'), str_contains($markdown, 'price')], [true, false]);

// pages made of one body, without the frontmatter
$page = fn (string $body, array $jsonLd = []): string => $call('convertToMarkdown', '<html><head>' . ($jsonLd ? '<script type="application/ld+json">' . json_encode($jsonLd) . '</script>' : '')
    . '</head><body><div class="ba-gridbox-page">' . $body . '</div></body></html>', 'https://www.example.com/x');
$has = fn (string $markdown, string ...$texts): array => array_map(fn (string $text): bool => str_contains($markdown, $text), $texts);

// the price is the product's own, not one of a related product, the cart or the wishlist
$product = ['@type' => 'Product', 'name' => 'Miernik A', 'offers' => ['price' => '1000', 'priceCurrency' => 'PLN']];
$other   = '<div class="product-price">Kabel: 49,00 zł netto</div><div class="ba-product-price">59 zł brutto</div>';
$check('price: not of another product', $has($page("<h1>Miernik A</h1>$other", $product), 'price_net: "1000.00"', 'price_gross: "1230.00"'), [true, true]);
$check('price: own gross price', $has($page('<h1>Miernik A</h1>' . $other . '<div class="ba-add-to-cart-price">984 zł brutto</div>', $product), 'price_net: "800.00"', 'price_gross: "984.00"'), [true, true]);
$check('price: Add to Cart without an amount', $has($page('<h1>X</h1><div class="ba-add-to-cart-price">zł</div><div class="ba-item-product-price">1 230 zł brutto</div>'),
    'price_net: "1000.00"', 'price_gross: "1230.00"'), [true, true]);
$check('price: a wishlist is no product', $has($page('<h1>Lista</h1>' . $other), 'type: "page"', 'price'), [true, false]);

// <details>: only the questions that are in the FAQ section go away
$faq     = ['@type' => 'FAQPage', 'mainEntity' => [['@type' => 'Question', 'name' => 'Czy jest gwarancja?', 'acceptedAnswer' => ['text' => 'Tak, 24 miesiące.']]]];
$details = '<details><summary>Dane techniczne</summary><p>Zakres 1000 V</p></details><details><summary> Czy jest  gwarancja </summary><p>Tak, 24 miesiące.</p></details>';
$markdown = $page($details, $faq);
$check('details: content stays, a question is not doubled', [$has($markdown, 'Dane techniczne', 'Zakres 1000 V'), substr_count($markdown, '24 miesiące')], [[true, true], 1]);
$check('details: FAQ without JSON-LD once', substr_count($page($details), '24 miesiące'), 1);

// cells of a table keep links, images and emphasis on one line
foreach ([
    'link'      => ['<a href="/i.pdf">Instrukcja</a>', '| [Instrukcja](https://www.example.com/i.pdf) |'],
    'image'     => ['<img src="/a.jpg" alt="A">', '| ![A](https://www.example.com/a.jpg) |'],
    'lines'     => ['<p><b>Riso</b></p><p>0,1 Ω<br>1 Ω</p>', '| **Riso**<br>0,1 Ω<br>1 Ω |'],
    'list'      => ['<ul><li>a|b</li><li>c</li></ul>', '| * a\|b<br>* c |'],
    'icon'      => ['<img src="/ok.png" alt="OK"> Tak', '| ![OK](https://www.example.com/ok.png) Tak |'],
    'heading'   => ['<h3>Zakres</h3># 123', '| Zakres<br># 123 |'],
    'nested'    => ['<table><tr><td>x</td></tr></table>', '| x |'],
] as $name => [$cell, $expected]) {
    $markdown = $page("<p>T</p><table><tr><th>N</th></tr><tr><td>$cell</td></tr></table><p>K</p>");
    $check("table cell: $name", preg_replace('/^.*?T\n\n|\n\n(K|## ).*$/s', '', $markdown), "| N |\n| --- |\n$expected");
}

// spaces around inline elements
foreach ([
    'full stop'     => ['<a href="/k">Kontakt</a>, <b>x</b>.', '[Kontakt](https://www.example.com/k), **x**.'],
    'brackets'      => ['(<b>x</b>)', '(**x**)'],
    'neighbours'    => ['<a href="/a">A</a><a href="/b">B</a>', '[A](https://www.example.com/a) [B](https://www.example.com/b)'],
    'own space'     => ['<b>Lien</b> : oui', '**Lien** : oui'],
    'indices'       => ['5 mm<sup>2</sup>, CO<sub>2</sub>, 10<sup>-3</sup>, 5 I<sub>Δn</sub>', '5 mm², CO₂, 10⁻³, 5 IΔn'],
    'minus sign'    => ['10<sup>&minus;3</sup>', '10⁻³'],
    'index of bold' => ['<b>mm</b><sup>2</sup>, <span>CO</span><sub>2</sub>, <i>I</i><sub>Δn</sub>, x <sup>1</sup><sub></sub>', '**mm**², CO₂, *I*Δn, x ¹'],
] as $name => [$html, $expected]) {
    $check("inline: $name", $page("<p>$html</p>"), $expected);
}

// addresses left out of /llms.txt
foreach ([['/blog', '/blog', true], ['/blog', '/blog/wpis', true], ['/blog', '/pl/blog?x=1', true], ['/blog', '/blog.html', true], ['/blog', '/blog-nowosci', false],
    ['/blog*', '/blog-nowosci', true], ['/blog/', '/blog/wpis', true], ['/blog/', '/blog', false], ['promoc', '/nowe-promocje', true], ['/www', '/x', false]] as [$rule, $path, $expected]) {
    $check("exclude $rule: $path", $call('isUrlExcluded', "https://www.example.com$path", [$rule]), $expected);
}

echo $failed ? "\n$failed failed\n" : "\nall passed\n";
exit($failed ? 1 : 0);
