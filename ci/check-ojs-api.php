<?php

/**
 * Compares the OJS API the plugin relies on with the source code of an OJS
 * version (audit plan, 2.6 step 3): a quick list of risks before a full run
 * of the integration tests.
 *
 *   php ci/check-ojs-api.php /path/to/ojs
 *
 * The OJS folder needs lib/pkp and, for the Vue part, lib/ui-library.
 * Checks that these exist: imported PKP\ and APP\ classes, hooks, Repo::
 * facades and their methods, DAOs, Smarty layouts, pkp-* components and
 * the functions of the "workflow" store the plugin extends.
 * Exit code 1 when something is missing.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$ojs = rtrim($argv[1] ?? '', '/');
if (!is_dir("$ojs/lib/pkp/classes")) {
    fwrite(STDERR, "Usage: php ci/check-ojs-api.php /path/to/ojs (with lib/pkp)\n");
    exit(2);
}

/** @return iterable<string, string> path => contents */
function sources(string $dir, string $extensions): iterable
{
    if (!is_dir($dir)) {
        return;
    }
    $filter = new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        fn (SplFileInfo $f): bool => !in_array($f->getFilename(), ['node_modules', 'vendor', 'tests', 'cypress', '.git', 'locale'], true),
    );
    foreach (new RecursiveIteratorIterator($filter) as $file) {
        if (preg_match('/\.(' . $extensions . ')$/', (string) $file)) {
            yield (string) $file => (string) file_get_contents((string) $file);
        }
    }
}

function classFile(string $ojs, string $class): ?string
{
    [$ns, $rest] = explode('\\', ltrim($class, '\\'), 2);
    $path = str_replace('\\', '/', $rest) . '.php';
    $base = $ns === 'PKP' ? "$ojs/lib/pkp" : $ojs;
    foreach (["$base/classes/$path", "$base/$path"] as $file) {
        if (is_file($file)) {
            return $file;
        }
    }
    return null;
}

/** Whether a class or one of its parents and traits declares a method. */
function hasMethod(string $ojs, string $class, string $method): bool
{
    $file = classFile($ojs, $class);
    if ($file === null) {
        return false;
    }
    $src = (string) file_get_contents($file);
    if (preg_match('/function\s+&?' . preg_quote($method, '/') . '\s*\(/i', $src) || preg_match('/@method\s.*\b' . preg_quote($method, '/') . '\s*\(/i', $src)) {
        return true;
    }
    preg_match_all('/^use\s+((?:PKP|APP)\\\\[^;\s]+)(?:\s+as\s+(\w+))?;/m', $src, $m, PREG_SET_ORDER);
    $imports = [];
    foreach ($m as $u) {
        $imports[$u[2] ?? basename(str_replace('\\', '/', $u[1]))] = $u[1];
    }
    $related = [];
    if (preg_match('/\bclass\s+\w+\s+extends\s+([\\\\\w]+)/', $src, $e)) {
        $related[] = $e[1];
    }
    preg_match_all('/^\s+use\s+([\\\\\w, ]+);/m', $src, $t);
    foreach ($t[1] as $list) {
        array_push($related, ...array_map('trim', explode(',', $list)));
    }
    $namespace = preg_match('/^namespace\s+([^;]+);/m', $src, $n) ? $n[1] : '';
    foreach ($related as $name) {
        $full = str_starts_with($name, '\\') ? ltrim($name, '\\') : ($imports[$name] ?? "$namespace\\$name");
        if ($full !== $class && preg_match('/^(PKP|APP)\\\\/', $full) && hasMethod($ojs, $full, $method)) {
            return true;
        }
    }
    return false;
}

$used = ['class' => [], 'hook' => [], 'repo' => [], 'dao' => [], 'layout' => [], 'component' => [], 'store' => []];
$add = function (string $kind, string $name, string $file) use (&$used, $root): void {
    $used[$kind][$name][substr($file, strlen($root) + 1)] = true;
};
$pluginFiles = function () use ($root): iterable {
    yield "$root/ConferenceManagerPlugin.php" => (string) file_get_contents("$root/ConferenceManagerPlugin.php");
    yield from sources("$root/classes", 'php');
    yield from sources("$root/js", 'js');
    yield from sources("$root/templates", 'tpl');
};
foreach ($pluginFiles() as $file => $src) {
    if (str_ends_with($file, '.php')) {
        preg_match_all('/^use\s+((?:PKP|APP)\\\\[^;\s]+)/m', $src, $m);
        preg_match_all('/\\\\((?:PKP|APP)\\\\[\w\\\\]+)(?=::|\(|\s+\$)/', $src, $inline);
        foreach ([...$m[1], ...$inline[1]] as $class) {
            if (!str_contains($class, 'conferenceManager') && !str_starts_with($class, 'APP\\plugins\\')) {
                $add('class', $class, $file);
            }
        }
        preg_match_all("/Hook::add\(\s*'([^']+)'/", $src, $m);
        foreach ($m[1] as $hook) {
            $add('hook', $hook, $file);
        }
        preg_match_all('/Repo::(\w+)\(\)\s*->\s*(\w+)\(/', $src, $m, PREG_SET_ORDER);
        foreach ($m as [, $repo, $method]) {
            $add('repo', "$repo.$method", $file);
        }
        preg_match_all("/DAORegistry::getDAO\('(\w+)'/", $src, $m);
        foreach ($m[1] as $dao) {
            $add('dao', $dao, $file);
        }
    }
    preg_match_all('/(?:extends|include) file="((?:layouts|frontend|controllers)\/[^"$]+)"/', $src, $m);
    foreach ($m[1] as $tpl) {
        $add('layout', $tpl, $file);
    }
    preg_match_all('/<(pkp-[a-z-]+)/', $src, $m);
    foreach ($m[1] as $component) {
        $add('component', $component, $file);
    }
    preg_match_all("/storeExtendFn\('(\w+)',\s*'(\w+)'/", $src, $m, PREG_SET_ORDER);
    foreach ($m as [, $store, $fn]) {
        $add('store', "$store.$fn", $file);
    }
}

$php = $templates = $ui = '';
foreach (["$ojs/classes", "$ojs/pages", "$ojs/controllers", "$ojs/api", "$ojs/lib/pkp/classes", "$ojs/lib/pkp/pages", "$ojs/lib/pkp/controllers", "$ojs/lib/pkp/api"] as $dir) {
    foreach (sources($dir, 'php') as $src) {
        $php .= $src;
    }
}
foreach (["$ojs/templates", "$ojs/lib/pkp/templates"] as $dir) {
    foreach (sources($dir, 'tpl') as $src) {
        $templates .= $src;
    }
}
foreach (["$ojs/js", "$ojs/lib/ui-library/src", "$ojs/lib/pkp/js"] as $dir) {
    foreach (sources($dir, 'js|ts|vue') as $src) {
        $ui .= $src;
    }
}
$hasUi = is_dir("$ojs/lib/ui-library/src");

/** Hooks whose name is put together from a class or schema name: the file that has to exist. */
$dynamicHooks = [
    'issueform::execute' => 'controllers/grid/issues/form/IssueForm.php',
    'Schema::get::publication' => 'lib/pkp/schemas/publication.json',
];

$facade = fn (string $repo): ?string => (function () use ($ojs, $repo): ?string {
    foreach (["$ojs/classes/facades/Repo.php", "$ojs/lib/pkp/classes/facades/Repo.php"] as $file) {
        $src = (string) @file_get_contents($file);
        if (preg_match('/function\s+' . preg_quote($repo, '/') . '\(\)\s*:\s*([\\\\\w]+)/', $src, $m)) {
            if (str_starts_with($m[1], '\\')) {
                return ltrim($m[1], '\\');
            }
            return preg_match('/^use\s+([^;\s]+)\s+as\s+' . preg_quote($m[1], '/') . ';/m', $src, $u) ? $u[1] : null;
        }
    }
    return null;
})();

$exists = [
    'class' => fn (string $n): bool => classFile($ojs, $n) !== null,
    'hook' => fn (string $n): bool => isset($dynamicHooks[$n])
        ? is_file("$ojs/{$dynamicHooks[$n]}")
        : (bool) preg_match('/(["\'])' . preg_quote($n, '/') . '\1/', $php . $templates),
    'repo' => function (string $n) use ($ojs, $facade): bool {
        [$repo, $method] = explode('.', $n);
        $class = $facade($repo);
        return $class !== null && hasMethod($ojs, $class, $method);
    },
    'dao' => fn (string $n): bool => (bool) preg_match('/\b' . $n . "'\s*=>/", $php),
    'layout' => fn (string $n): bool => is_file("$ojs/templates/$n") || is_file("$ojs/lib/pkp/templates/$n"),
    'component' => fn (string $n): bool => (bool) preg_match('/(["\'])(' . $n . '|' . str_replace(' ', '', ucwords(str_replace('-', ' ', $n))) . ')\1/', $ui),
    'store' => fn (string $n): bool => (bool) preg_match('/\b' . explode('.', $n)[1] . '\b/', $ui),
];

$missing = 0;
foreach ($used as $kind => $names) {
    if (!$hasUi && in_array($kind, ['component', 'store'], true)) {
        echo "SKIP $kind: no lib/ui-library in $ojs\n";
        continue;
    }
    ksort($names);
    $gone = array_filter($names, fn (string $n): bool => !$exists[$kind]($n), ARRAY_FILTER_USE_KEY);
    printf("%-10s %3d used, %d missing\n", $kind, count($names), count($gone));
    foreach ($gone as $name => $files) {
        $missing++;
        echo "  MISSING $name (" . implode(', ', array_keys($files)) . ")\n";
    }
}
exit($missing ? 1 : 0);
