<?php

/**
 * Builds the release ZIP and checks what is in it.
 *
 * The commands are read out of .github/workflows/release.yml, so this tests the ZIP a release
 * would publish. They run in a temporary folder, which is removed at the end.
 *
 * Run: php tests/zip-test.php   (needs bash, zip and PHP's zip extension; exit code 0 = passed)
 */

$root     = dirname(__DIR__);
$failures = 0;
$check    = static function (string $name, bool $ok, string $detail = '') use (&$failures): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : " - {$detail}") . "\n";
    $failures += $ok ? 0 : 1;
};
$read = static fn (string $file): string => str_replace("\r\n", "\n", (string) file_get_contents($file));

preg_match("/protected \\\$version = '([^']+)'/", $read("{$root}/modules/servers/paneldns/class.paneldns.php"), $m);
$version = $m[1] ?? '';
$check('the module has a version', $version !== '');

// A release: the tag is the version (v2.6.0, or v2.6.0-rc1 before it).
if (getenv('GITHUB_REF_TYPE') === 'tag') {
    $tag = (string) getenv('GITHUB_REF_NAME');
    $check('the tag is the module version', preg_replace('/-.*$/', '', $tag) === "v{$version}", "{$tag} and {$version}");
}

if (preg_match('/- name: Build ZIP\n +env:\n +VERSION: .*\n +run: \|\n((?:          .*\n|\n)+)/', $read("{$root}/.github/workflows/release.yml"), $step) !== 1) {
    echo "FAIL release.yml has no \"Build ZIP\" step\n";
    exit(1);
}
$script = (string) preg_replace('/^          /m', '', $step[1]);
$check('the build step needs nothing else from the workflow', !str_contains($script, '${{'));

$work = sys_get_temp_dir() . '/paneldns-zip-' . bin2hex(random_bytes(4));
mkdir($work);
try {
    $own = ['class.paneldns.php', 'admin/class.paneldns_controller.php', 'billing/metered.yml', 'cron/class.paneldns_controller.php',
        'lang/english.php', 'lang/french.php', 'lang/german.php', 'lang/portuguese-br.php', 'lang/portuguese-pt.php', 'lang/spanish.php',
        'lib/PanelDnsEmailSetupHb.php', 'lib/PanelDnsLangHb.php', 'lib/PanelDnsLookupHb.php', 'lib/PanelDnsRecordHb.php', 'lib/PanelDnsRecordPagesHb.php',
        'lib/PanelDnsSetupPagesHb.php', 'lib/PanelDnsStaffHb.php', 'lib/PanelDnsTextHb.php', 'lib/PanelDnsZonePagesHb.php',
        'templates/account.tpl', 'templates/dns.css', 'templates/dns.js', 'templates/service.tpl',
        'widgets/dns_manager/big.png', 'widgets/dns_manager/small.png', 'widgets/dns_manager/widget.dns_manager.php'];
    $shared = ['shared/LicenceCheck.php', 'shared/PanelDnsApi.php'];
    foreach (array_merge(array_map(static fn (string $f): string => "modules/servers/paneldns/{$f}", $own), $shared) as $file) {
        @mkdir(dirname("{$work}/{$file}"), 0777, true);
        copy("{$root}/{$file}", "{$work}/{$file}");
    }
    file_put_contents("{$work}/build.sh", $script);
    putenv("VERSION=v{$version}");
    $process = proc_open(['bash', '-e', 'build.sh'], [1 => ['file', "{$work}/build.log", 'w'], 2 => ['redirect', 1]], $pipes, $work);
    $exit    = is_resource($process) ? proc_close($process) : 1;
    $check('the build step works', $exit === 0, trim((string) file_get_contents("{$work}/build.log")));

    $zip  = new ZipArchive();
    $name = "paneldns-hostbill-v{$version}.zip";
    if ($zip->open("{$work}/dist/{$name}") !== true) {
        $check("{$name} was built", false);
    } else {
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = (string) $zip->getNameIndex($i);
            if (!str_ends_with($entry, '/')) {
                $entries[] = $entry;
            }
        }
        sort($entries);
        $module = 'paneldns-hostbill/includes/modules/Hosting/paneldns';
        $wanted = array_map(static fn (string $f): string => "{$module}/{$f}", array_merge($own, $shared));
        sort($wanted);
        $check('it holds the module\'s files and nothing else', $entries === $wanted, implode(', ', $entries));
        // The list above has to be complete, or a new file would be missing from both.
        $here = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/modules/servers/paneldns", FilesystemIterator::SKIP_DOTS)) as $item) {
            $here[] = str_replace('\\', '/', substr($item->getPathname(), strlen("{$root}/modules/servers/paneldns/")));
        }
        sort($here);
        sort($own);
        $check('and that is every file of the module', $here === $own, implode(', ', array_merge(array_diff($here, $own), array_diff($own, $here))));

        // The module has to load from where the ZIP puts it.
        $zip->extractTo("{$work}/hostbill");
        $zip->close();
        file_put_contents("{$work}/load.php", "<?php class HostingModule {} require '{$work}/hostbill/{$module}/class.paneldns.php'; echo PanelDnsApiHb::MODULE_VERSION, ' ', (new ReflectionClass('paneldns'))->getDefaultProperties()['version'], ' ', PanelDnsLicenceCheckHb::CACHE_TTL;");
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("{$work}/load.php"), $out, $exit);
        $check('the module loads from it, with its version', $exit === 0 && trim((string) end($out)) === "{$version} {$version} 86400", implode(' ', $out));
        foreach (['admin/class.paneldns_controller.php' => 'paneldns_controller', 'cron/class.paneldns_controller.php' => 'paneldns_controller',
            'widgets/dns_manager/widget.dns_manager.php' => 'widget_dns_manager'] as $file => $class) {
            file_put_contents("{$work}/load.php", "<?php class HBController {} class HostingWidget {} require '{$work}/hostbill/{$module}/{$file}'; echo get_class(new {$class}());");
            $out = [];
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("{$work}/load.php"), $out, $exit);
            $check("so does {$file}", $exit === 0 && trim((string) end($out)) === $class, implode(' ', $out));
        }
    }
} finally {
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    unset($items, $item);
    rmdir($work);
}

echo $failures === 0 ? "\nAll passed.\n" : "\n{$failures} failed.\n";
exit($failures === 0 ? 0 : 1);
