<?php namespace Mercator\DevTools\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use PDO;
use RuntimeException;
use Symfony\Component\Process\Process;

class GitToComposer extends Command
{
    protected $signature = 'git:to-composer
        {plugin : Plugin folder name, e.g. quiz}
        {--owner= : GitHub account that owns the repository (default: GIT_OWNER from .env)}
        {--ssh : Reach the repository over SSH instead of HTTPS}
        {--url= : Use this repository URL instead of the one derived from owner and plugin}
        {--package= : Composer package name, if it is not the standard author/wn-plugin-plugin}
        {--constraint=dev-main : Version to require}
        {--composer=composer : How Composer is called on this machine}
        {--backup-dir= : Where to put the backups (default: ~/winter-backups)}
        {--no-db-backup : Continue without a database backup (needed if the database is not SQLite)}
        {--author= : Author folder in plugins/, e.g. mercator (default: GIT_PLUGIN_AUTHOR from .env)}
        {--force : Also replace a plugin that is a git clone (the clone, including .git, goes to the backup)}
        {--dry-run : Show what would happen, change nothing}';

    protected $description = 'Replace a locally copied plugin with its Composer package, keeping its data';

    protected Filesystem $files;

    protected function owner(): string
    {
        return $this->option('owner') ?: config('mercator.devtools::owner', 'PLEASE_DEFINE');
    }

    public function handle(): int
    {
        $this->files = new Filesystem;
        $author = strtolower($this->option('author') ?: config('mercator.devtools::author', 'PLEASE_DEFINE'));
        if ($author === 'please_define') {
            $this->error('No plugin author defined. Add GIT_PLUGIN_AUTHOR=yourauthor to .env, or pass --author=yourauthor');
            return 1;
        }
        if (!$this->option('url') && $this->owner() === 'PLEASE_DEFINE') {
            $this->error('No GitHub account defined. Add GIT_OWNER=youraccount to .env, or pass --owner=youraccount');
            return 1;
        }
        $name = $this->argument('plugin');
        $dir = plugins_path("$author/$name");

        if (!preg_match('/^[a-z0-9_-]+$/', $author) || basename($name) !== $name || !is_file("$dir/Plugin.php") || is_link($dir)) {
            return $this->stop("There is no plugin in plugins/$author/$name");
        }
        if (file_exists("$dir/.git")) {
            if (!$this->option('force')) {
                return $this->stop('This plugin is a git clone, so this looks like your development machine. Not touching it. Add --force to replace it anyway.');
            }
            $this->reportLocalWork($dir);
        }

        $repo = 'wn-' . str_replace('.', '-', strtolower($name)) . '-plugin';
        $path = $this->owner() . "/$repo";
        $url = $this->option('url') ?: ($this->option('ssh') ? "git@github.com:$path.git" : "https://github.com/$path");
        $meta = is_file("$dir/composer.json") ? json_decode(file_get_contents("$dir/composer.json")) : null;
        // The composer.json in a hand-copied folder may be old, so its name is only the second guess
        $candidates = $this->option('package')
            ? [strtolower($this->option('package'))]
            : array_values(array_unique(array_filter(["$author/$repo", strtolower($meta->name ?? '')])));
        $package = $candidates[0];

        $lock = json_decode((string) @file_get_contents(base_path('composer.lock')), true) ?: [];
        foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $p) {
            if (in_array(strtolower($p['name']), $candidates, true)) {
                return $this->stop($p['name'] . ' is already installed with Composer.');
            }
        }

        $composer = preg_split('/\s+/', trim($this->option('composer')));
        if (!$this->exec_([...$composer, '--version'], false)) {
            return $this->stop('Composer cannot be run. Pass how to call it, e.g. --composer="php83 composer.phar"');
        }

        $db = config('database.connections.' . config('database.default'));
        $sqlite = ($db['driver'] ?? '') === 'sqlite';
        if (!$sqlite && !$this->option('no-db-backup')) {
            return $this->stop('The database is not SQLite, so I cannot back it up. Back it up yourself, then add --no-db-backup.');
        }

        $base = $this->option('backup-dir') ?: (getenv('HOME') ?: dirname(base_path())) . '/winter-backups';
        $backup = $base . '/' . date('Y-m-d_His') . "-$name";

        if ($this->option('dry-run')) {
            $this->line('This would happen:');
            $this->line($sqlite ? "  1. back up the database to $backup/" : '  1. (no database backup)');
            $this->line("  2. move plugins/$author/$name to $backup/plugin");
            $this->line("  3. add the repository $url to composer.json");
            $this->line("  4. composer require $package:" . $this->option('constraint'));
            $this->line('  5. php artisan winter:up');
            $this->info('Dry run: nothing was changed.');
            return 0;
        }

        if (file_exists($backup) || !@mkdir($backup, 0700, true)) {
            return $this->stop("Cannot create the backup folder $backup");
        }
        $before = [];
        if ($sqlite) {
            $pdo = app('db')->connection()->getPdo();
            $pdo->exec('VACUUM INTO ' . $pdo->quote("$backup/database.sqlite"));
            $before = $this->rowCounts($pdo);
            $this->line('database backed up');
        }
        $saved = [];
        foreach (['composer.json', 'composer.lock'] as $file) {
            if (is_file(base_path($file))) {
                copy(base_path($file), "$backup/$file");
                $saved[] = $file;
            }
        }
        // A real copy first: the backup may be on another disk, where a folder cannot simply be renamed
        if (!$this->files->copyDirectory($dir, "$backup/plugin") || !$this->files->deleteDirectory($dir)) {
            return $this->stop("Could not move the plugin folder away. A copy may be in $backup/plugin");
        }
        $this->line("local copy moved to $backup/plugin");

        try {
            $this->line('running Composer ...');
            $this->exec_([...$composer, 'config', "repositories.$repo", 'vcs', $url]);
            foreach ($candidates as $i => $package) {
                try {
                    $this->exec_([...$composer, 'require', "$package:" . $this->option('constraint'), '--no-scripts', '--no-interaction']);
                    break;
                } catch (RuntimeException $e) {
                    $next = $candidates[$i + 1] ?? null;
                    if ($next === null || !str_contains($e->getMessage(), 'could not be found')) {
                        throw $e;
                    }
                    $this->line("$package does not exist, trying $next ...");
                }
            }
            if (!is_file("$dir/Plugin.php")) {
                throw new RuntimeException("Composer finished, but did not install the plugin into plugins/$author/$name. Check \"installer-name\" in the plugin's composer.json.");
            }
        } catch (\Throwable $e) {
            $this->files->deleteDirectory($dir);
            $restored = $this->files->copyDirectory("$backup/plugin", $dir);
            foreach ($saved as $file) {
                copy("$backup/$file", base_path($file));
            }
            $this->error($e->getMessage());
            if (preg_match('/authenticat|credentials|could not read Username|Permission denied|not found|40[134]|Failed to clone/i', $e->getMessage())) {
                $this->warn("If $url is a private repository, this machine needs access to it. Either:");
                $this->line('  - set a GitHub token that can read it:  ' . $this->option('composer') . ' config --global --auth github-oauth.github.com YOUR_TOKEN');
                $this->line('  - or, if this machine has an SSH key for GitHub, run this command again with --ssh');
            }
            return $this->stop($restored
                ? 'Rolled back: your local copy and your composer files are as they were.'
                : "Could not restore the folder. Copy $backup/plugin back to $dir");
        }
        $this->line("installed $package");

        $this->exec_([PHP_BINARY, 'artisan', 'package:discover'], false);
        if (!$this->exec_([PHP_BINARY, 'artisan', 'winter:up'], false)) {
            return $this->stop("The plugin is installed, but winter:up failed. Run it yourself to see why. Backups: $backup");
        }
        $this->line('migrations run');

        if ($sqlite) {
            $after = $this->rowCounts(new PDO('sqlite:' . $this->databasePath($db['database'])));
            $lost = [];
            foreach ($before as $table => $count) {
                if (($after[$table] ?? -1) < $count) {
                    $lost[] = "  $table: $count rows before, " . ($after[$table] ?? 'table is gone');
                }
            }
            if ($lost) {
                $this->warn("These tables have less data than before, please check. The backup is $backup/database.sqlite");
                $this->line(implode("\n", $lost));
                return 1;
            }
            $this->line('data checked: no plugin table has lost rows');
        }

        $this->info("Done. $name is now installed with Composer. Backups: $backup");
        return 0;
    }

    /** Say what exists only in the clone, since the Composer version will not contain it */
    protected function reportLocalWork(string $dir): void
    {
        $checks = [
            'uncommitted changes' => ['status', '--short'],
            'commits that were never pushed' => ['log', '--oneline', '--branches', '--not', '--remotes'],
            'stashes' => ['stash', 'list'],
        ];
        foreach ($checks as $label => $args) {
            $p = new Process(['git', '-C', $dir, ...$args], null, ['GIT_OPTIONAL_LOCKS' => '0']);
            try {
                $p->run();
            } catch (\Throwable $e) {
            }
            if (!$p->isStarted() || !$p->isSuccessful()) {
                $this->warn("Could not check the clone for $label.");
                continue;
            }
            $lines = array_values(array_filter(explode("\n", rtrim($p->getOutput()))));
            if (!$lines) {
                continue;
            }
            $this->warn("This clone has $label. They will not be in the Composer version, only in the backup:");
            foreach (array_slice($lines, 0, 10) as $line) {
                $this->line("  $line");
            }
            if (count($lines) > 10) {
                $this->line('  ... and ' . (count($lines) - 10) . ' more');
            }
        }
    }

    protected function databasePath(string $path): string
    {
        return str_starts_with($path, '/') ? $path : base_path($path);
    }

    protected function rowCounts(PDO $pdo): array
    {
        $counts = [];
        $tables = $pdo->query("select name from sqlite_master where type = 'table' and (name like 'mercator\\_%' escape '\\' or name like 'vendor\\_%' escape '\\')")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $counts[$table] = (int) $pdo->query('select count(*) from "' . $table . '"')->fetchColumn();
        }
        return $counts;
    }

    protected function exec_(array $cmd, bool $throw = true): bool
    {
        $p = new Process($cmd, base_path(), null, null, null);
        try {
            $p->run();
        } catch (\Throwable $e) {
            if ($throw) {
                throw $e;
            }
            return false;
        }
        if (!$p->isSuccessful() && $throw) {
            $lines = array_filter(explode("\n", $p->getErrorOutput()), fn ($l) => trim($l) !== '' && stripos($l, 'deprecat') === false);
            throw new RuntimeException(implode("\n", array_slice($lines, -15)));
        }
        return $p->isSuccessful();
    }

    protected function stop(string $message): int
    {
        $this->error($message);
        return 1;
    }
}
