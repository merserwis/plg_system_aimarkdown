<?php
/**
 * Tests of what happens to /llms.txt and to a file of that name kept by hand, run by tools/test.sh. Only the
 * classes of Joomla are used: the "site" is a temporary folder, and nothing of the real one is touched.
 */
const _JEXEC = 1;
$site = sys_get_temp_dir() . '/aimd-llms-' . bin2hex(random_bytes(4));
$dir  = "$site/plugins/system/aimarkdown/state";
define('JPATH_BASE', $site);
define('JPATH_ROOT', $site);
define('JPATH_PLUGINS', "$site/plugins");
define('JPATH_ADMINISTRATOR', "$site/administrator");
define('JPATH_CACHE', "$site/administrator/cache");
define('JPATH_LIBRARIES', getcwd() . '/libraries');
require JPATH_LIBRARIES . '/bootstrap.php';
require __DIR__ . '/source/src/Extension/AiMarkdown.php';
require __DIR__ . '/source/script.php';

use Merserwis\Plugin\System\AiMarkdown\Extension\AiMarkdown;

$plugin         = (new ReflectionClass(AiMarkdown::class))->newInstanceWithoutConstructor();
$plugin->params = new Joomla\Registry\Registry(['enable_llmstxt' => 1, 'llms_auto_interval' => 86400]);
$call           = fn (string $method, ...$args) => (new ReflectionMethod($plugin, $method))->invoke($plugin, ...$args);
$rm             = fn () => exec('chmod -R u+w ' . escapeshellarg($site) . ' 2>/dev/null; rm -rf ' . escapeshellarg($site));
$reset          = function () use ($rm, $dir): void {
    $rm();
    mkdir($dir, 0755, true);
    mkdir(JPATH_CACHE, 0755, true);
    clearstatcache();
};
$read     = fn (string $file) => is_file($file) ? file_get_contents($file) : null;
$root     = "$site/llms.txt";
// a generation as generateLlmsTxtFile() does it, without the database
$generate = function (string $text, bool $viaJoomla) use ($call, $dir): bool {
    return $call('keepForeignRootFile') && touch("$dir/llms.attempt") && $call('publishLlmsTxt', $text, $viaJoomla);
};
$old      = function (string ...$files): void {
    foreach ($files as $file) {
        touch($file, time() - 90000);
    }
    clearstatcache();
};
$failed = 0;
$check  = function (string $name, $actual, $expected) use (&$failed): void {
    $ok = $actual === $expected;
    $failed += $ok ? 0 : 1;
    echo ($ok ? 'ok   ' : 'FAIL ') . "llms: $name\n" . ($ok ? '' : '     expected: ' . var_export($expected, true) . "\n     actual:   " . var_export($actual, true) . "\n");
};

foreach ([true, false] as $viaJoomla) {
    $mode = $viaJoomla ? 'by the plugin' : 'file in the root';
    $reset();
    file_put_contents($root, 'HAND 1');
    $check("$mode: published", [$generate('NEW', $viaJoomla), $read($root), $read("$dir/llms.txt"), $read(AiMarkdown::publishedLlmsFile())],
        [true, $viaJoomla ? null : 'NEW', $viaJoomla ? 'NEW' : null, 'NEW']);
    file_put_contents($root, 'HAND 2');
    $generate('NEWER', $viaJoomla);
    $kept = glob("$dir/llms.original.*-*.txt");
    $check("$mode: both files kept by hand are saved", [$read("$dir/llms.original.txt"), count($kept), $read($kept[0] ?? '')], ['HAND 2', 1, 'HAND 1']);
    $call('removeOwnLlmsFile');
    $check("$mode: switched off, the file kept by hand is back", [$read($root), is_file("$dir/llms.txt"), is_file("$dir/llms.owner")], ['HAND 2', false, false]);
    $call('removeOwnLlmsFile');
    $check("$mode: the next save leaves it", $read($root), 'HAND 2');
}

// switched off while the text is being made (the check of the web server takes seconds)
$reset();
file_put_contents($root, 'HAND');
$generate('NEW', true);
$call('keepForeignRootFile');
touch("$dir/llms.attempt");
$call('removeOwnLlmsFile');
$check('switched off during a generation', [$call('publishLlmsTxt', 'LATE', true), $read($root), is_file("$dir/llms.txt")], [false, 'HAND', false]);

// a file put into the root of the site and left there when the generator is switched off
$reset();
$generate('NEW', true);
file_put_contents($root, 'HAND');
$call('removeOwnLlmsFile');
$check('switched off, a newer file by hand stays', $read($root), 'HAND');

// a failed publication is tried again after an hour, not after the interval; so is a file somebody deleted
foreach ([true, false] as $viaJoomla) {
    $reset();
    $generate('OLD', false);
    $old($root, "$dir/llms.attempt");
    chmod($site, 0555);
    $done = $generate('NEW', $viaJoomla);
    chmod($site, 0755);
    $soon = $call('isLlmsRegenerationDue');
    $old("$dir/llms.attempt");
    $check('failed publication ' . ($viaJoomla ? '(old file not removed)' : '(not written)'), [$done, $read($root), $soon, $call('isLlmsRegenerationDue')], [false, 'OLD', false, true]);
}
$reset();
$generate('NEW', false);
$old("$dir/llms.attempt");
$fresh = $call('isLlmsRegenerationDue');
unlink($root);
clearstatcache();
$check('file in the root deleted', [$fresh, $call('isLlmsRegenerationDue')], [false, true]);

// uninstalling: the state is found also in a folder that is read-only now
foreach (['writable' => 0755, 'read-only' => 0555] as $name => $mode) {
    $reset();
    file_put_contents($root, 'HAND');
    $generate('NEW', false);
    chmod($dir, $mode);
    (new PlgSystemAimarkdownInstallerScript())->uninstall(null);
    clearstatcache();
    $check("uninstalled, state folder $name", $read($root), 'HAND');
}
$rm();

echo $failed ? "\n$failed failed\n" : "\nall passed\n";
exit($failed ? 1 : 0);
