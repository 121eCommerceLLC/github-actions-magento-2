<?php

declare(strict_types=1);

[, $root, $databaseDir] = $argv + [null, null, null];

if ($root === null || $databaseDir === null) {
    fail('Usage: php magevulndb.php <magento-root> <magevulndb-dir>');
}

if (!extension_loaded('yaml') || !extension_loaded('simplexml')) {
    fail('The PHP extensions yaml and simplexml are required.');
}

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(2);
}

function isAffected(string $version, string $constraint): bool
{
    if (trim($constraint) === '*') {
        return true;
    }
    $affected = false;
    foreach (explode('||', $constraint) as $range) {
        $matches = $version !== '';
        foreach (explode(',', $range) as $comparison) {
            if (!preg_match('/^(<=|>=|<|>|=)\s*(\d\S*)$/', trim($comparison), $parts)) {
                fail(sprintf('Unsupported version constraint "%s".', $constraint));
            }
            $matches = $matches && version_compare($version, $parts[2], $parts[1]);
        }
        $affected = $affected || $matches;
    }

    return $affected;
}

$modules = [];
$packages = [];

$lock = json_decode((string)file_get_contents($root . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
foreach ([...$lock['packages'], ...($lock['packages-dev'] ?? [])] as $package) {
    $installed = [$package['name'], ltrim($package['version'], 'v')];
    $packages[strtolower($package['name'])] = $installed;
    foreach (array_keys($package['autoload']['psr-4'] ?? []) as $namespace) {
        $parts = explode('\\', trim($namespace, '\\'));
        if (count($parts) === 2) {
            $modules[implode('_', $parts)] = $installed;
        }
    }
}

foreach (glob($root . '/app/code/*/*/etc/module.xml') ?: [] as $moduleXml) {
    $module = simplexml_load_file($moduleXml)->module;
    $composerJson = dirname($moduleXml, 2) . '/composer.json';
    $version = is_file($composerJson)
        ? (string)(json_decode((string)file_get_contents($composerJson), true)['version'] ?? '')
        : '';
    $modules[(string)$module['name']] = ['app/code', $version ?: (string)$module['setup_version']];
}

$files = glob($databaseDir . '/m2/*.yaml') ?: fail('Unable to load the vulnerability data.');

$checked = 0;
$vulnerable = 0;
foreach ($files as $file) {
    $entry = yaml_parse_file($file);
    if (!is_array($entry) || !isset($entry['module'], $entry['advisories'])) {
        fail(sprintf('Unable to parse %s.', basename($file)));
    }
    if ($entry['module'] === '?' || ($entry['unconfirmed'] ?? false)) {
        continue;
    }

    $name = $entry['module'];
    $installed = $modules[$name] ?? null;
    foreach ($entry['composer'] ?? [] as $packageName) {
        $installed ??= $packages[$packageName] ?? null;
    }
    if ($installed === null) {
        continue;
    }
    [$source, $version] = $installed;

    if (($entry['version_scheme'] ?? '') === 'nonstandard') {
        printf(
            "::warning title=Check module %s manually::%s %s (%s) has known vulnerabilities (%s), but its version number does not show whether it is patched. %s\n",
            $name,
            $name,
            $version ?: 'unknown version',
            $source,
            implode(', ', array_column($entry['advisories'], 'id')),
            $entry['update_url'] ?? ''
        );
        continue;
    }

    $advisories = array_filter(
        $entry['advisories'],
        static fn (array $advisory): bool => isAffected($version, $advisory['affected'])
    );
    if ($version !== '' || $advisories) {
        $checked++;
    }
    if ($advisories) {
        $vulnerable++;
    }
    foreach ($advisories as $advisory) {
        $severity = $advisory['severity'] ?? $advisory['cvss'] ?? 'unknown';
        printf(
            "::error title=Vulnerable module %s::%s %s (%s) is vulnerable: %s [%s, severity: %s]. Affected versions: %s. Reference: %s %s\n",
            $name,
            $name,
            $version ?: 'unknown version',
            $source,
            $advisory['title'],
            $advisory['id'],
            $severity,
            $advisory['affected'],
            $advisory['reference'] ?? $advisory['credit'] ?? 'none',
            $entry['update_url'] ?? ''
        );
    }
}

printf("Checked %d installed modules listed in MageVulnDB, %d vulnerable.\n", $checked, $vulnerable);

exit($vulnerable > 0 ? 1 : 0);
