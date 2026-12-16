<?php namespace Mercator\DevTools\Console;

use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Process\Process;

class GitLink extends Command
{
    protected $signature = 'git:link
        {plugins?* : Plugin folder names, e.g. blocks sun}
        {--all : All plugins of the author}
        {--owner= : GitHub account that owns the repositories (default: GIT_OWNER from .env)}
        {--https : Use an HTTPS remote instead of SSH}
        {--keep-files : Keep the files as they are and only attach the repository to them}
        {--author= : Author folder in plugins/, e.g. mercator (default: GIT_PLUGIN_AUTHOR from .env)}
        {--dry-run : Show what would happen, change nothing}';

    protected $description = 'Remove plugins from Composer and replace them with a git clone from GitHub';

    protected string $backupDir;

    protected function owner(): string
    {
        return $this->option('owner') ?: config('mercator.devtools::owner', 'PLEASE_DEFINE');
    }

    public function handle(): int
    {
        $author = strtolower($this->option('author') ?: config('mercator.devtools::author', 'PLEASE_DEFINE'));
        if ($author === 'please_define') {
            $this->error('No plugin author defined. Add GIT_PLUGIN_AUTHOR=yourauthor to .env, or pass --author=yourauthor');
            return 1;
        }
        if ($this->owner() === 'PLEASE_DEFINE') {
            $this->error('No GitHub account defined. Add GIT_OWNER=youraccount to .env, or pass --owner=youraccount');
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

        $this->backupDir = storage_path('git-link-backups/' . date('Y-m-d_His'));
        $dry = $this->option('dry-run');
        $packages = [];
        $failed = 0;

        foreach ($names as $name) {
            $dir = "$root/$name";
            if (basename($name) !== $name || !is_dir($dir)) {
                $this->line("<error>$name</error>  no such folder");
                $failed++;
                continue;
            }
            try {
                $own = $this->packageNames($dir, $author, $name);
                $this->line(sprintf('%-26s %s', $name, $this->link($dir, $name, $own)));
                $packages = array_merge($packages, $own);
            } catch (RuntimeException $e) {
                $this->line(sprintf('<error>%-26s %s</error>', $name, $e->getMessage()));
                $failed++;
            }
        }

        $this->removeFromComposer(array_unique($packages));

        if ($dry) {
            $this->info('Dry run: nothing was changed.');
        } elseif (is_dir($this->backupDir)) {
            $this->info('Backups: ' . $this->backupDir);
        }
        return $failed ? 1 : 0;
    }

    protected function link(string $dir, string $name, array $packages): string
    {
        $repo = 'wn-' . str_replace('.', '-', strtolower($name)) . '-plugin';
        $path = $this->owner() . '/' . $repo;
        $url = $this->option('https') ? "https://github.com/$path.git" : "git@github.com:$path.git";

        if (is_dir("$dir/.git")) {
            return 'already a git repository, not touching it';
        }
        $this->run_(['git', 'ls-remote', $url], null, "cannot reach $path");
        if ($this->option('dry-run')) {
            return $this->option('keep-files')
                ? "would link the existing files to $path"
                : "would remove the package and clone $path";
        }

        $this->ensureBackupDir();
        $this->run_(['tar', '-czf', "{$this->backupDir}/$name.tar.gz", '-C', dirname($dir), $name], null, 'backup failed');

        // Clone next to the plugins folder first: if this fails, nothing has been removed
        $files = new \Illuminate\Filesystem\Filesystem;
        $tmp = storage_path('git-link-tmp-' . uniqid());
        try {
            $this->run_(['git', 'clone', '-q', $url, $tmp], null, "cannot clone $path");

            if ($this->option('keep-files')) {
                if (!rename("$tmp/.git", "$dir/.git")) {
                    throw new RuntimeException('could not add .git to the folder');
                }
                return $this->attach($dir, $path);
            }

            $kept = $this->carryOver($dir, $tmp);

            $this->removeFromComposer($packages);
            if (!$files->deleteDirectory($dir) || !rename($tmp, $dir)) {
                throw new RuntimeException("could not replace the folder, the old one is in {$this->backupDir}/$name.tar.gz");
            }
            $branch = trim($this->git($dir, 'symbolic-ref', '--short', 'HEAD'));
            return "cloned from $path ($branch)" . ($kept ? ", kept $kept file(s) that are not on GitHub" : '');
        } finally {
            if (is_dir($tmp)) {
                $files->deleteDirectory($tmp);
            }
        }
    }

    /**
     * Copies everything that exists locally but not in the clone into the clone,
     * so that replacing the folder never removes a file.
     */
    protected function carryOver(string $dir, string $clone): int
    {
        file_put_contents("$clone/.git/info/exclude", "\n.DS_Store\nnode_modules/\n.env\n.env.*\nauth.json\n", FILE_APPEND);

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        $kept = 0;
        foreach ($items as $item) {
            $relative = $items->getSubPathname();
            $target = "$clone/$relative";
            if (file_exists($target) || is_link($target)) {
                if (($item->isDir() && !$item->isLink()) !== (is_dir($target) && !is_link($target))) {
                    throw new RuntimeException("$relative is a file on one side and a folder on the other, not touching this plugin");
                }
                continue;
            }
            if ($item->isLink()) {
                $ok = symlink(readlink($item->getPathname()), $target);
            } elseif ($item->isDir()) {
                $ok = mkdir($target, 0755, true);
            } else {
                $ok = copy($item->getPathname(), $target) && chmod($target, $item->getPerms() & 0777);
                $kept++;
            }
            if (!$ok) {
                throw new RuntimeException("could not keep $relative, not touching this plugin");
            }
        }
        return $kept;
    }

    protected function attach(string $dir, string $path): string
    {
        $this->git($dir, 'config', 'core.fileMode', 'false');
        file_put_contents("$dir/.git/info/exclude", "\n.DS_Store\nnode_modules/\n", FILE_APPEND);

        $tracked = array_filter(explode("\0", $this->git($dir, 'ls-files', '-z')), 'strlen');
        $missing = array_values(array_filter($tracked, fn ($f) => !file_exists("$dir/$f") && !is_link("$dir/$f")));
        $this->index($dir, '--skip-worktree', $missing);
        $changed = count(array_filter(explode("\n", $this->git($dir, 'status', '--porcelain'))));

        $notes = [];
        if ($changed) {
            $notes[] = "$changed file(s) differ, see git status";
        }
        if ($missing) {
            $notes[] = count($missing) . ' only on GitHub';
        }
        return "linked to $path, files kept" . ($notes ? ', ' . implode(', ', $notes) : ', identical');
    }

    protected function index(string $dir, string $flag, array $files): void
    {
        foreach (array_chunk($files, 500) as $chunk) {
            $this->git($dir, 'update-index', $flag, '--', ...$chunk);
        }
    }

    protected function packageNames(string $dir, string $author, string $name): array
    {
        $names = ["$author/wn-" . str_replace('.', '-', strtolower($name)) . '-plugin'];
        $json = is_file("$dir/composer.json") ? json_decode(file_get_contents("$dir/composer.json")) : null;
        if (!empty($json->name)) {
            $names[] = strtolower($json->name);
        }
        return $names;
    }

    protected function removeFromComposer(array $packages): void
    {
        $owner = preg_quote($this->owner(), '~');
        $is = fn ($p) => in_array(strtolower($p->name ?? ''), $packages, true);
        $without = fn (array $list) => array_values(array_filter($list, fn ($p) => !$is($p)));
        $deps = [];

        foreach (['composer.json', 'composer.lock', 'vendor/composer/installed.json'] as $file) {
            if (!$packages || !is_file($path = base_path($file))) {
                continue;
            }
            // Decoded as objects, so that empty {} stay {} when written back
            $data = json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
            $before = json_encode($data);

            if ($file === 'composer.json') {
                foreach (['require', 'require-dev'] as $section) {
                    foreach ($packages as $package) {
                        unset($data->$section->$package);
                    }
                }
                if (isset($data->repositories) && is_array($data->repositories)) {
                    $repos = array_map(fn ($p) => preg_quote(explode('/', $p)[1], '~'), $packages);
                    $pattern = "~[:/]$owner/(" . implode('|', $repos) . ')(\.git)?/?$~i';
                    $data->repositories = array_values(array_filter(
                        $data->repositories,
                        fn ($r) => !preg_match($pattern, $r->url ?? '')
                    ));
                }
            } else {
                foreach (['packages', 'packages-dev'] as $section) {
                    if (isset($data->$section)) {
                        foreach (array_filter($data->$section, $is) as $p) {
                            $deps += (array) ($p->require ?? []);
                        }
                        $data->$section = $without($data->$section);
                    }
                }
                if (isset($data->{'dev-package-names'})) {
                    $data->{'dev-package-names'} = array_values(array_diff($data->{'dev-package-names'}, $packages));
                }
            }

            if ($before === json_encode($data)) {
                continue;
            }
            if ($this->option('dry-run')) {
                $this->line("would remove your plugins from $file");
                continue;
            }
            $this->ensureBackupDir();
            copy($path, $this->backupDir . '/' . basename($file));
            file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $this->line("removed your plugins from $file");
        }

        $root = is_file(base_path('composer.json')) ? (array) (json_decode(file_get_contents(base_path('composer.json')))->require ?? []) : [];
        $deps = array_filter(
            array_diff_key($deps, $root),
            fn ($v, $k) => str_contains($k, '/') && !in_array($k, ['composer/installers', ...$packages]) && !str_starts_with($k, 'winter/'),
            ARRAY_FILTER_USE_BOTH
        );
        if ($deps) {
            $this->warn('These plugins need packages that your composer.json does not list. Add them, or composer update may remove them:');
            foreach ($deps as $package => $version) {
                $this->line("  composer require \"$package:$version\"");
            }
        }
    }

    protected function ensureBackupDir(): void
    {
        if (!is_dir($this->backupDir)) {
            mkdir($this->backupDir, 0700, true);
        }
    }

    protected function git(string $dir, string ...$args): string
    {
        return $this->run_(['git', ...$args], $dir, 'git ' . $args[0] . ' failed');
    }

    protected function run_(array $cmd, ?string $dir, string $error): string
    {
        $env = ['GIT_TERMINAL_PROMPT' => '0'];
        if ($dir !== null) {
            // Never let git walk up into a repository that contains the site
            $env['GIT_CEILING_DIRECTORIES'] = dirname($dir);
        }
        $p = new Process($cmd, $dir, $env, null, 300);
        $p->run();
        if (!$p->isSuccessful()) {
            throw new RuntimeException($error . ': ' . trim(strtok(trim($p->getErrorOutput()), "\n") ?: ''));
        }
        return $p->getOutput();
    }
}
