<?php
declare(strict_types=1);

$exchangeRoot = dirname(__DIR__, 4);
$nativeRoot = $exchangeRoot . '/artifacts/chim4-beta1-research/host-proof/source-copy/server';
$nativeAutoload = $nativeRoot . '/vendor/autoload.php';
$pluginRoot = dirname(__DIR__) . '/CHIM/Plugins/mind-poisoning';
$pluginSource = $pluginRoot . '/src';

if (!is_file($nativeAutoload)) {
    throw new RuntimeException('Pinned CHIM 4 Composer autoload is missing.');
}
require_once $nativeAutoload;

spl_autoload_register(static function (string $class) use ($pluginSource): void {
    $prefix = 'DramaLlama\\MindPoisoning4\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
    $file = $pluginSource . DIRECTORY_SEPARATOR . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
