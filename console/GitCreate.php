<?php namespace Mercator\DevTools\Console;

use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Process\Process;

class GitCreate extends Command
{
    protected $signature = 'git:create
        {plugins* : Plugin folder names}
        {--owner= : GitHub account to create the repositories in (default: GIT_OWNER from .env)}
        {--public : Create public repositories (default: private)}
        {--https : Use an HTTPS remote instead of SSH}
        {--message=Initial import : Message of the first commit}
        {--author= : Author folder in plugins/, e.g. mercator (default: GIT_PLUGIN_AUTHOR from .env)}
        {--dry-run : Show what would happen, change nothing}';

    protected $description = 'Create a GitHub repository for a plugin and push the plugin to it';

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

        $failed = 0;
        foreach ($this->argument('plugins') as $name) {
            $dir = "$root/$name";
            try {
                if (basename($name) !== $name || !is_file("$dir/Plugin.php")) {
                    throw new RuntimeException('no plugin in this folder');
                }
                $this->line(sprintf('%-26s %s', $name, $this->create($dir, $name)));
            } catch (RuntimeException $e) {
                $this->line(sprintf('<error>%-26s %s</error>', $name, $e->getMessage()));
                $failed++;
            }
        }
        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing was changed.');
        }
        return $failed ? 1 : 0;
    }

    protected function create(string $dir, string $name): string
    {
        $path = $this->owner() . '/wn-' . str_replace('.', '-', strtolower($name)) . '-plugin';
        $url = $this->option('https') ? "https://github.com/$path.git" : "git@github.com:$path.git";
        $visibility = $this->option('public') ? 'public' : 'private';

        $isRepo = is_dir("$dir/.git");
        if ($isRepo && $this->try_(['git', 'remote', 'get-url', 'origin'], $dir)) {
            throw new RuntimeException('already has a remote called origin, not touching it');
        }
        if (!$this->try_(['gh', 'auth', 'status'])) {
            throw new RuntimeException('the GitHub CLI is not installed or not signed in (gh auth login)');
        }
        if ($this->try_(['gh', 'repo', 'view', $path, '--json', 'name'])) {
            throw new RuntimeException("$path already exists on GitHub. To use it: git:link");
        }
        if ($this->option('dry-run')) {
            return "would create $visibility repository $path and push";
        }

        if (!$isRepo) {
            $this->git($dir, 'init', '-q');
            $this->git($dir, 'symbolic-ref', 'HEAD', 'refs/heads/main');
        }
        // Never push these, even if the plugin has no .gitignore
        @mkdir("$dir/.git/info");
        file_put_contents("$dir/.git/info/exclude", "\n.DS_Store\nnode_modules/\n.env\n.env.*\nauth.json\n", FILE_APPEND);

        if (trim($this->git($dir, 'status', '--porcelain'))) {
            $hasCommits = $this->try_(['git', 'rev-parse', '-q', '--verify', 'HEAD'], $dir);
            $this->git($dir, 'add', '-A');
            $this->git($dir, 'commit', '-q', '-m', $hasCommits ? 'Current local code' : $this->option('message'));
        }

        // Created only now, so that a local problem does not leave an empty repository behind
        $this->run_(['gh', 'repo', 'create', $path, "--$visibility"], null, "could not create $path");
        $this->git($dir, 'remote', 'add', 'origin', $url);
        $branch = trim($this->git($dir, 'symbolic-ref', '--short', 'HEAD'));
        try {
            $this->git($dir, 'push', '-q', '-u', 'origin', $branch);
        } catch (RuntimeException $e) {
            throw new RuntimeException("$path was created, but the push failed: {$e->getMessage()}. Retry in the plugin folder with: git push -u origin $branch");
        }
        return "created $visibility repository https://github.com/$path and pushed $branch";
    }

    protected function git(string $dir, string ...$args): string
    {
        return $this->run_(['git', ...$args], $dir, 'git ' . $args[0] . ' failed');
    }

    protected function try_(array $cmd, ?string $dir = null): bool
    {
        try {
            $this->run_($cmd, $dir, '');
            return true;
        } catch (RuntimeException $e) {
            return false;
        }
    }

    protected function run_(array $cmd, ?string $dir, string $error): string
    {
        $env = ['GIT_TERMINAL_PROMPT' => '0'];
        if ($dir !== null) {
            // Never let git walk up into a repository that contains the site
            $env['GIT_CEILING_DIRECTORIES'] = dirname($dir);
        }
        $p = new Process($cmd, $dir, $env, null, 300);
        try {
            $p->run();
        } catch (\Throwable $e) {
            throw new RuntimeException($error . ': ' . $e->getMessage());
        }
        if (!$p->isSuccessful()) {
            throw new RuntimeException($error . ': ' . trim(strtok(trim($p->getErrorOutput()), "\n") ?: ''));
        }
        return $p->getOutput();
    }
}
