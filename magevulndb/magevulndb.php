<?php

declare(strict_types=1);

const ANNOTATION_LIMIT = 10;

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

function calculateSeverity(string $vector): string
{
    if (!preg_match_all('/([A-Z]+):([A-Z])(?=\/|$)/', $vector, $parts) || strpos($vector, 'CVSS:3.1/') !== 0) {
        return 'unknown';
    }
    $metrics = array_combine($parts[1], $parts[2]);
    $changed = $metrics['S'] === 'C';
    $impacts = ['H' => 0.56, 'L' => 0.22, 'N' => 0.0];
    $base = 1 - (1 - $impacts[$metrics['C']]) * (1 - $impacts[$metrics['I']]) * (1 - $impacts[$metrics['A']]);
    $impact = $changed ? 7.52 * ($base - 0.029) - 3.25 * ($base - 0.02) ** 15 : 6.42 * $base;
    if ($impact <= 0) {
        return 'low';
    }
    $privileges = $changed ? ['N' => 0.85, 'L' => 0.68, 'H' => 0.5] : ['N' => 0.85, 'L' => 0.62, 'H' => 0.27];
    $exploitability = 8.22
        * ['N' => 0.85, 'A' => 0.62, 'L' => 0.55, 'P' => 0.2][$metrics['AV']]
        * ['L' => 0.77, 'H' => 0.44][$metrics['AC']]
        * $privileges[$metrics['PR']]
        * ['N' => 0.85, 'R' => 0.62][$metrics['UI']];
    $score = ceil(round(min(($changed ? 1.08 : 1) * ($impact + $exploitability), 10) * 10, 4)) / 10;

    return $score >= 9 ? 'critical' : ($score >= 7 ? 'high' : ($score >= 4 ? 'medium' : 'low'));
}

function annotate(string $level, string $title, array $lines): void
{
    $message = strtr(implode("\n", $lines), ['%' => '%25', "\r" => '%0D', "\n" => '%0A']);
    printf("::%s title=%s::%s\n", $level, $title, $message);
}

function tableRow(array $cells): string
{
    return '| ' . implode(' | ', str_replace(['|', "\n"], ['\|', ' '], $cells)) . " |\n";
}

function markdownLink(string $label, string $url): string
{
    return sprintf('[%s](<%s>)', $label, $url);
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
$findings = [];
$unverified = [];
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
    $module = [
        'module' => $name,
        'source' => $source,
        'version' => $version ?: 'unknown version',
        'update_url' => $entry['update_url'] ?? '',
    ];

    if (($entry['version_scheme'] ?? '') === 'nonstandard') {
        $unverified[] = $module + ['ids' => implode(', ', array_column($entry['advisories'], 'id'))];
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
        $findings[] = $module + [
            'id' => $advisory['id'],
            'title' => $advisory['title'],
            'severity' => $advisory['severity'] ?? calculateSeverity($advisory['cvss'] ?? ''),
            'cvss' => $advisory['cvss'] ?? '',
            'affected' => trim($advisory['affected']) === '*' ? 'all versions' : $advisory['affected'],
            'reference' => $advisory['reference'] ?? '',
            'credit' => $advisory['credit'] ?? '',
        ];
    }
}

$severities = [
    'critical' => '🔴 Critical',
    'high' => '🟠 High',
    'medium' => '🟡 Medium',
    'unknown' => '⚪ Unknown',
    'low' => '🔵 Low',
];
$ranks = array_flip(array_keys($severities));
usort(
    $findings,
    static fn (array $a, array $b): int => [$ranks[$a['severity']], $a['module'], $a['id']]
        <=> [$ranks[$b['severity']], $b['module'], $b['id']]
);

$visible = array_reverse(array_slice($findings, 0, ANNOTATION_LIMIT));
foreach ([...$visible, ...array_slice($findings, ANNOTATION_LIMIT)] as $finding) {
    $url = $finding['update_url'] ?: $finding['reference'];
    annotate('error', sprintf('%s: %s', $finding['severity'] === 'unknown' ? 'Unknown severity' : ucfirst($finding['severity']), $finding['module']), array_filter([
        sprintf('%s %s: %s', $finding['module'], $finding['version'], $finding['title']),
        sprintf('Affected: %s (%s)', $finding['affected'], $finding['id']),
        $url ? ($finding['update_url'] ? 'Update: ' : 'Reference: ') . $url : '',
    ]));
}
foreach ($unverified as $module) {
    annotate('warning', sprintf('Check module %s manually', $module['module']), array_filter([
        sprintf('%s %s has known vulnerabilities: %s', $module['module'], $module['version'], $module['ids']),
        'Its version number does not show whether it is patched.',
        $module['update_url'] ? 'Update: ' . $module['update_url'] : '',
    ]));
}

$result = sprintf('Checked %d installed modules listed in MageVulnDB, %d vulnerable.', $checked, $vulnerable);
echo $result, "\n";

$summary = "## MageVulnDB\n\n" . ($vulnerable > 0 ? '❌ ' : '✅ ') . $result . "\n";
if ($findings) {
    $summary .= "\n" . tableRow(['Severity', 'Module', 'Installed', 'Affected', 'Issue', 'Links'])
        . tableRow(array_fill(0, 6, ':--'));
    foreach ($findings as $finding) {
        $summary .= tableRow([
            $severities[$finding['severity']],
            sprintf('`%s`<br>%s', $finding['module'], $finding['source']),
            $finding['version'],
            sprintf('`%s`', $finding['affected']),
            sprintf('%s<br>%s', htmlspecialchars($finding['title']), trim($finding['id'] . ' ' . $finding['cvss'])),
            implode('<br>', array_filter([
                $finding['reference'] ? markdownLink('Advisory', $finding['reference']) : $finding['credit'],
                $finding['update_url'] ? markdownLink('Update', $finding['update_url']) : '',
            ])),
        ]);
    }
}
if ($unverified) {
    $summary .= "\n### Check manually\n\nThe version number of these modules does not show whether they are patched.\n\n"
        . tableRow(['Module', 'Installed', 'Advisories', 'Links']) . tableRow(array_fill(0, 4, ':--'));
    foreach ($unverified as $module) {
        $summary .= tableRow([
            sprintf('`%s`<br>%s', $module['module'], $module['source']),
            $module['version'],
            $module['ids'],
            $module['update_url'] ? markdownLink('Update', $module['update_url']) : '',
        ]);
    }
}
$summaryFile = getenv('GITHUB_STEP_SUMMARY');
if ($summaryFile) {
    file_put_contents($summaryFile, $summary, FILE_APPEND);
}

exit($vulnerable > 0 ? 1 : 0);
