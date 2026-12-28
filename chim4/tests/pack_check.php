<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use Chim\Managers\PluginManager\ManifestReader;
use Chim\Managers\PluginManager\PluginHookCheck;

$manifest = (new ManifestReader())->read($pluginRoot, 'mind-poisoning');
if ($manifest->id !== 'mind-poisoning' || $manifest->version !== '0.2.0-beta.2') {
    throw new RuntimeException('The candidate manifest identity or version is incorrect.');
}

$findings = PluginHookCheck::check($manifest);
if ($findings['errors'] !== [] || $findings['warnings'] !== []) {
    $messages = [...$findings['errors'], ...$findings['warnings']];
    throw new RuntimeException("Native hook check failed:\n" . implode("\n", $messages));
}

echo "CHIM 4 manifest and native hook checks passed\n";
