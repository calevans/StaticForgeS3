<?php

declare(strict_types=1);

// Runs without tests/bootstrap.php, so the gallery's event class does not exist. Prints "ok" if the
// feature registers and handles a GALLERY_COLLECT_IMAGES event without ever asking to autoload it.

use Calevans\StaticForgeS3\Build\BuildState;
use Calevans\StaticForgeS3\Console\InvocationContext;
use Calevans\StaticForgeS3\Feature;
use Calevans\StaticForgeS3\Offload\SiteSetup;
use Calevans\StaticForgeS3\Tests\Support\DeployApplication;
use Calevans\StaticForgeS3\Tests\Support\InMemoryObjectStore;
use EICC\StaticForge\Core\EventManager;
use EICC\StaticForge\Core\Events\Event;
use EICC\Utils\Container;
use EICC\Utils\Log;
use Symfony\Component\Console\Output\BufferedOutput;

require __DIR__ . '/../../vendor/autoload.php';

$requested = [];
spl_autoload_register(static function (string $class) use (&$requested): void {
    if (str_starts_with($class, 'Calevans\\Gallery\\')) {
        $requested[] = $class;
    }
}, true, true);

$root = sys_get_temp_dir() . '/sf3-absent-' . bin2hex(random_bytes(6));
$removeTree = static function (string $dir) use (&$removeTree): void {
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
        $path = $dir . '/' . $entry;
        is_dir($path) && !is_link($path) ? $removeTree($path) : unlink($path);
    }
    rmdir($dir);
};
register_shutdown_function(static function () use ($root, $removeTree): void {
    if (is_dir($root)) {
        $removeTree($root);
    }
});
mkdir($root . '/content', 0755, true);
mkdir($root . '/public', 0755, true);
$_ENV['S3_BUCKET'] = 'bucket';

$container = new Container();
$container->setVariable('app_root', $root);
$container->setVariable('SOURCE_DIR', $root . '/content');
$container->setVariable('OUTPUT_DIR', $root . '/public');
$container->setVariable('SITE_BASE_URL', 'https://site.test');
$container->setVariable('site_config', ['s3_offload' => ['extensions' => ['jpg'], 'prefix' => 'site']]);

$invocation = new InvocationContext(['staticforge', 'site:render']);
$invocation->attach(DeployApplication::create());
$feature = new Feature(
    $container,
    new Log('absent', $root . '/test.log'),
    new SiteSetup($container, new InMemoryObjectStore()),
    new BuildState(),
    $invocation,
    new BufferedOutput(),
);
$feature->setContainer($container);
$manager = new EventManager();
$feature->register($manager);
$manager->fire('PRE_LOOP', new Event('PRE_LOOP'));
$manager->fire('GALLERY_COLLECT_IMAGES', new Event('GALLERY_COLLECT_IMAGES'));

if ($requested !== []) {
    fwrite(STDERR, 'autoload attempted: ' . implode(', ', $requested));
    exit(1);
}
echo 'ok';
