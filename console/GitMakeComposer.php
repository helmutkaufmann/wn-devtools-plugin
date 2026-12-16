<?php namespace Mercator\DevTools\Console;

use FilesystemIterator;
use Illuminate\Console\Command;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class GitMakeComposer extends Command
{
    protected $signature = 'git:make-composer
        {plugins?* : Plugin folder names}
        {--all : All plugins of the author}
        {--update : Add missing packages and the original author to composer.json files that already exist}
        {--license=proprietary : License written into new files}
        {--author= : Author folder in plugins/, e.g. mercator (default: GIT_PLUGIN_AUTHOR from .env)}
        {--dry-run : Show what would be written, change nothing}';

    protected $description = 'Create composer.json files for plugins, including the Composer packages their code uses';

    /** Whether the plugins being processed belong to the author in GIT_PLUGIN_AUTHOR */
    protected bool $ownPlugins = false;
    /** Installed packages by name */
    protected array $installed = [];
    /** Namespace prefix => package */
    protected array $prefixes = [];
    /** Class without namespace (lowercase) => package */
    protected array $classes = [];
    /** Packages that come with Winter and need no declaring */
    protected array $core = [];

    public function handle(): int
    {
        $author = strtolower($this->option('author') ?: config('mercator.devtools::author', 'PLEASE_DEFINE'));
        if ($author === 'please_define') {
            $this->error('No plugin author defined. Add GIT_PLUGIN_AUTHOR=yourauthor to .env, or pass --author=yourauthor');
            return 1;
        }
        $root = plugins_path($author);
        if (!preg_match('/^[a-z0-9_-]+$/', $author) || !is_dir($root)) {
            $this->error("No folder plugins/$author");
            return 1;
        }
        $names = $this->argument('plugins');
        if ($this->option('all') === (bool) $names) {
            $this->error('Give either one or more plugin names, or --all.');
            return 1;
        }
        if ($this->option('all')) {
            $names = array_map('basename', glob($root . '/*', GLOB_ONLYDIR));
        }

        // The original author is only ours to set in our own plugins
        $this->ownPlugins = $author === strtolower(config('mercator.devtools::author', 'PLEASE_DEFINE'));
        if ($this->ownPlugins && $this->originalAuthor() === null) {
            $this->warn('No original author defined, so none is written. Add GIT_PLUGIN_AUTHOR_NAME and GIT_PLUGIN_AUTHOR_EMAIL to .env.');
        }

        $rootRequire = (array) ($this->json(base_path('composer.json'))['require'] ?? []);
        $failed = 0;

        foreach ($names as $name) {
            $dir = "$root/$name";
            if (basename($name) !== $name || !is_file("$dir/Plugin.php")) {
                $this->line("<error>$name</error>  no plugin in this folder");
                $failed++;
                continue;
            }
            $file = "$dir/composer.json";
            $exists = is_file($file);
            $data = $exists ? json_decode(file_get_contents($file)) : null;
            if ($exists && !is_object($data)) {
                $this->line(sprintf('<error>%-26s composer.json is not valid JSON, not touching it</error>', $name));
                $failed++;
                continue;
            }

            $this->loadPackages($dir);
            $needed = [];
            foreach ($this->usedPackages($dir) as $package) {
                $needed[$package] = $rootRequire[$package] ?? $this->constraint($this->installed[$package]['version'] ?? '');
            }
            ksort($needed);
            $declared = array_change_key_case((array) ($data->require ?? []));
            $missing = array_diff_key($needed, $declared);

            if ($exists) {
                $authors = $this->withOriginalAuthor($data->authors ?? []);
                if (!$missing && $authors === null) {
                    $this->line(sprintf('%-26s has composer.json, nothing missing', $name));
                    continue;
                }
                $verb = !$this->option('update') ? 'is missing (add with --update):'
                    : ($this->option('dry-run') ? 'would add:' : 'added:');
                $this->line(sprintf('%-26s %s', $name, $verb));
                if ($authors !== null) {
                    $this->line('      original author');
                }
                if (!$this->option('update')) {
                    $this->listPackages($missing);
                    continue;
                }
                if ($authors !== null) {
                    $data->authors = $authors;
                }
                if ($missing) {
                    $data->require ??= new \stdClass;
                    foreach ($missing as $package => $version) {
                        $data->require->$package = $version;
                    }
                }
            } else {
                $slug = str_replace('.', '-', strtolower($name));
                $data = [
                    'name' => "$author/wn-$slug-plugin",
                    'type' => 'winter-plugin',
                    'description' => $this->description($dir, $name),
                    'license' => $this->option('license'),
                    ...(($authors = $this->withOriginalAuthor([])) ? ['authors' => $authors] : []),
                    'require' => ['php' => $rootRequire['php'] ?? '^8.2', 'composer/installers' => '~1.11 || ~2.0'] + $needed,
                    'extra' => ['installer-name' => $name],
                ];
                $this->line(sprintf('%-26s %s', $name, $this->option('dry-run') ? 'would create composer.json' : 'created composer.json'));
            }

            $this->listPackages($missing);
            foreach ($this->pluginDependencies($dir) as $plugin) {
                $this->line("      note: needs the plugin $plugin (from \$require in Plugin.php), add its package if it has one");
            }
            if (!$this->option('dry-run')) {
                file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            }
        }

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing was changed.');
        }
        return $failed ? 1 : 0;
    }

    protected function originalAuthor(): ?array
    {
        $name = config('mercator.devtools::author_name', 'PLEASE_DEFINE');
        $email = config('mercator.devtools::author_email', 'PLEASE_DEFINE');
        if ($name === 'PLEASE_DEFINE') {
            return null;
        }
        return ['name' => $name] + ($email === 'PLEASE_DEFINE' ? [] : ['email' => $email]);
    }

    /**
     * The authors list with the configured original author first, or null if nothing has to change.
     * Other authors are kept. If somebody else is already credited as original author, the role says
     * that the configured author is the one of the Winter CMS plugin.
     */
    protected function withOriginalAuthor(array $authors): ?array
    {
        $me = $this->ownPlugins ? $this->originalAuthor() : null;
        if ($me === null) {
            return null;
        }
        $mine = [];
        $others = [];
        $role = 'Original Author';
        foreach ($authors as $author) {
            $author = (array) $author;
            if (strcasecmp($author['name'] ?? '', $me['name']) === 0) {
                $mine += $author;
            } else {
                $others[] = $author;
                if (stripos($author['role'] ?? '', 'original author') !== false) {
                    $role = 'Original Author of the Winter CMS plugin';
                }
            }
        }
        unset($mine['name'], $mine['email'], $mine['role']);
        $new = [$me + ['role' => $role] + $mine, ...$others];
        return $new == array_map(fn ($a) => (array) $a, $authors) ? null : $new;
    }

    protected function listPackages(array $packages): void
    {
        foreach ($packages as $package => $version) {
            $this->line("      $package  $version");
        }
    }

    protected function json(string $path): array
    {
        return is_file($path) ? (json_decode(file_get_contents($path), true) ?: []) : [];
    }

    /**
     * Index the site's installed packages, plus those in the plugin's own vendor folder.
     */
    protected function loadPackages(string $dir): void
    {
        $this->installed = $this->prefixes = $this->classes = [];
        foreach ([base_path('vendor'), "$dir/vendor"] as $vendor) {
            $json = $this->json("$vendor/composer/installed.json");
            $paths = [];
            foreach ($json['packages'] ?? $json as $p) {
                if (!isset($p['name']) || in_array($p['type'] ?? '', ['winter-plugin', 'winter-module', 'october-plugin', 'composer-plugin'])) {
                    continue;
                }
                $this->installed[$p['name']] = $p;
                foreach (['psr-4', 'psr-0'] as $standard) {
                    foreach (array_keys($p['autoload'][$standard] ?? []) as $prefix) {
                        if ($prefix !== '') {
                            $this->prefixes[strtolower(rtrim($prefix, '\\_')) . '\\'] = $p['name'];
                        }
                    }
                }
                if ($path = realpath("$vendor/composer/" . ($p['install-path'] ?? "../{$p['name']}"))) {
                    $paths[$path . DIRECTORY_SEPARATOR] = $p['name'];
                }
            }
            if (is_file($map = "$vendor/composer/autoload_classmap.php")) {
                foreach (require $map as $class => $path) {
                    if (str_contains($class, '\\') || !($real = realpath($path))) {
                        continue;
                    }
                    foreach ($paths as $prefix => $package) {
                        if (str_starts_with($real, $prefix)) {
                            $this->classes[strtolower($class)] = $package;
                            break;
                        }
                    }
                }
            }
        }

        // Everything Winter and Laravel pull in themselves is always available
        $this->core = [];
        $queue = ['winter/storm', 'laravel/framework'];
        foreach ($this->json(base_path('vendor/composer/installed.json'))['packages'] ?? [] as $p) {
            if (($p['type'] ?? '') === 'winter-module') {
                $queue = array_merge($queue, array_keys($p['require'] ?? []));
            }
        }
        while ($package = array_pop($queue)) {
            if (isset($this->core[$package])) {
                continue;
            }
            $this->core[$package] = true;
            $queue = array_merge($queue, array_keys($this->installed[$package]['require'] ?? []));
        }
    }

    protected function usedPackages(string $dir): array
    {
        $skip = ['vendor', 'node_modules', 'tests', '.git'];
        $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            fn ($f) => $f->isDir() ? !in_array($f->getFilename(), $skip) && !$f->isLink() : $f->getExtension() === 'php'
        ));

        $found = [];
        $files = iterator_to_array($files, false);
        // Classes the plugin declares itself are not dependencies, whatever their name
        $own = [];
        foreach ($files as $file) {
            preg_match_all('/^\s*(?:abstract\s+|final\s+)?(?:class|interface|trait)\s+(\w+)/mi', file_get_contents($file->getPathname()), $m);
            $own += array_fill_keys(array_map('strtolower', $m[1]), true);
        }
        foreach ($files as $file) {
            $tokens = array_values(array_filter(
                token_get_all(file_get_contents($file->getPathname())),
                fn ($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])
            ));
            // A short name can only mean a global class if the file has no namespace and does not import that name
            $namespaced = false;
            $imported = [];
            foreach ($tokens as $i => $t) {
                if (!is_array($t)) {
                    continue;
                }
                if ($t[0] === T_NAMESPACE) {
                    $namespaced = true;
                } elseif ($t[0] === T_USE && is_array($n = $tokens[$i + 1] ?? null) && $n[0] === T_NAME_QUALIFIED) {
                    $alias = is_array($tokens[$i + 2] ?? null) && $tokens[$i + 2][0] === T_AS ? $tokens[$i + 3][1] : basename(str_replace('\\', '/', $n[1]));
                    $imported[strtolower($alias)] = true;
                }
            }
            foreach ($tokens as $i => $t) {
                if (!is_array($t)) {
                    continue;
                }
                if (in_array($t[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                    $name = strtolower(ltrim($t[1], '\\'));
                    $best = null;
                    foreach ($this->prefixes as $prefix => $package) {
                        if (str_starts_with($name . '\\', $prefix) && (!$best || strlen($prefix) > strlen($best))) {
                            $best = $prefix;
                        }
                    }
                    if ($best) {
                        $found[$this->prefixes[$best]] = true;
                    } elseif (!str_contains($name, '\\') && isset($this->classes[$name])) {
                        $found[$this->classes[$name]] = true;
                    }
                } elseif ($t[0] === T_STRING && isset($this->classes[$key = strtolower($t[1])])) {
                    $prev = $tokens[$i - 1] ?? null;
                    $next = $tokens[$i + 1] ?? null;
                    $isImport = is_array($prev) && $prev[0] === T_USE;
                    $isGlobal = !$namespaced && !isset($imported[$key]) && !isset($own[$key])
                        && ((is_array($prev) && in_array($prev[0], [T_NEW, T_EXTENDS])) || (is_array($next) && $next[0] === T_DOUBLE_COLON));
                    if ($isImport || $isGlobal) {
                        $found[$this->classes[$key]] = true;
                    }
                }
            }
        }
        return array_keys(array_diff_key($found, $this->core));
    }

    protected function constraint(string $version): string
    {
        if (preg_match('/^v?(\d+)\.(\d+)/', $version, $m)) {
            return "^{$m[1]}.{$m[2]}";
        }
        return $version !== '' ? $version : '*';
    }

    protected function description(string $dir, string $name): string
    {
        if (preg_match('/[\'"]description[\'"]\s*=>\s*([\'"])((?:(?!\1).)+)\1/', file_get_contents("$dir/Plugin.php"), $m) && !str_contains($m[2], '::')) {
            return $m[2];
        }
        return "$name plugin for Winter CMS";
    }

    protected function pluginDependencies(string $dir): array
    {
        if (!preg_match('/\$require\s*=\s*\[(.*?)\]/s', file_get_contents("$dir/Plugin.php"), $m)) {
            return [];
        }
        preg_match_all('/[\'"]([\w]+\.[\w]+)[\'"]/', $m[1], $all);
        return $all[1];
    }
}
