<?php

declare(strict_types=1);

[, $root, $csvFile] = $argv + [null, null, null];

if ($root === null || $csvFile === null) {
    fwrite(STDERR, "Usage: php magevulndb.php <magento-root> <magento2-vulnerable-extensions.csv>\n");
    exit(2);
}

$installed = [];

$lock = json_decode((string)file_get_contents($root . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
foreach ([...$lock['packages'], ...($lock['packages-dev'] ?? [])] as $package) {
    foreach (array_keys($package['autoload']['psr-4'] ?? []) as $namespace) {
        $parts = explode('\\', trim($namespace, '\\'));
        if (count($parts) === 2) {
            $installed[implode('_', $parts)] = [$package['name'], ltrim($package['version'], 'v')];
        }
    }
}

foreach (glob($root . '/app/code/*/*/etc/module.xml') ?: [] as $moduleXml) {
    $module = simplexml_load_file($moduleXml)->module;
    $composerJson = dirname($moduleXml, 2) . '/composer.json';
    $version = is_file($composerJson)
        ? (string)(json_decode((string)file_get_contents($composerJson), true)['version'] ?? '')
        : '';
    $installed[(string)$module['name']] = ['app/code', $version ?: (string)$module['setup_version']];
}

$handle = fopen($csvFile, 'r');
$header = $handle ? fgetcsv($handle, 0, ',', '"', '') : false;
if ($header === false || $header[0] !== 'Name') {
    fwrite(STDERR, "Unable to load the vulnerability data.\n");
    exit(2);
}

$checked = 0;
$vulnerable = 0;
while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
    [$name, $fixedIn, , $reference, $updateUrl] = $row + array_fill(0, 5, '');
    if (!isset($installed[$name])) {
        continue;
    }
    [$source, $version] = $installed[$name];
    if ($version === '') {
        continue;
    }
    $checked++;
    if ($fixedIn !== '' && version_compare($version, $fixedIn, '>=')) {
        continue;
    }
    $vulnerable++;
    printf(
        "::error title=Vulnerable module %s::%s %s (%s) is vulnerable, fixed in %s. Reference: %s %s\n",
        $name,
        $name,
        $version,
        $source,
        $fixedIn ?: 'unknown',
        $reference,
        $updateUrl
    );
}
fclose($handle);

printf("Checked %d installed modules listed in MageVulnDB, %d vulnerable.\n", $checked, $vulnerable);

exit($vulnerable > 0 ? 1 : 0);
