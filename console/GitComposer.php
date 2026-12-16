<?php namespace Mercator\DevTools\Console;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class GitComposer extends Command
{
    protected $signature = 'git:composer
        {plugins?* : Only these plugin folders}
        {--owner= : GitHub account that owns the repositories (default: GIT_OWNER from .env)}
        {--author= : Author folder in plugins/, e.g. mercator (default: GIT_PLUGIN_AUTHOR from .env)}
        {--public : Also list plugins whose repository is public}
        {--composer=composer : How Composer is called on the target machine}';

    protected $description = 'Print the Composer commands that install your plugins from their (private) GitHub repositories';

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

        $owner = $this->owner();
        $json = $this->gh(['repo', 'list', $owner, '--limit', '1000', '--json', 'name,visibility']);
        if ($json === null) {
            $this->error('Could not list the repositories. Is the GitHub CLI installed and signed in? (gh auth login)');
            return 1;
        }
        $visibility = [];
        foreach (json_decode($json, true) as $repo) {
            $visibility[strtolower($repo['name'])] = $repo['visibility'];
        }

        $names = $this->argument('plugins') ?: array_map('basename', glob($root . '/*', GLOB_ONLYDIR));
        $composer = $this->option('composer');
        $repositories = $packages = $skipped = [];

        foreach ($names as $name) {
            $repo = 'wn-' . str_replace('.', '-', strtolower($name)) . '-plugin';
            $v = $visibility[$repo] ?? null;
            if ($v === null) {
                $skipped[$name] = "no repository $owner/$repo";
                continue;
            }
            if ($v === 'PUBLIC' && !$this->option('public')) {
                continue;
            }
            // Development only: never suggested for production unless asked for by name
            if ($repo === 'wn-devtools-plugin' && !$this->argument('plugins')) {
                continue;
            }
            $file = "$root/$name/composer.json";
            $meta = is_file($file) ? json_decode(file_get_contents($file)) : null;
            if (empty($meta->name)) {
                $skipped[$name] = is_file($file) ? 'composer.json is invalid or has no "name"' : 'has no composer.json';
                continue;
            }
            if (($meta->type ?? '') !== 'winter-plugin') {
                $skipped[$name] = 'composer.json needs "type": "winter-plugin"';
                continue;
            }
            $tags = $this->gh(['api', "repos/$owner/$repo/tags", '--jq', 'length']);
            $repositories[] = sprintf('%s config repositories.%s vcs https://github.com/%s/%s', $composer, $repo, $owner, $repo);
            $packages[] = '"' . $meta->name . (trim((string) $tags) > 0 ? ':*' : ':dev-main') . '"';
        }

        if ($packages) {
            $this->line('# 1. Tell Composer where the repositories are');
            foreach ($repositories as $line) {
                $this->line($line);
            }
            $this->line('');
            $this->line('# 2. Install all of them');
            $this->line($composer . " require \\\n  " . implode(" \\\n  ", $packages));
            $this->line('');
            $this->line('# 3. Create their tables');
            $this->line('php artisan winter:up');
        } else {
            $this->line('# Nothing to add.');
        }

        if ($skipped) {
            $this->line('');
            $this->line('# Left out:');
            foreach ($skipped as $name => $reason) {
                $this->line(sprintf('#   %-26s %s', $name, $reason));
            }
        }
        return 0;
    }

    protected function gh(array $args): ?string
    {
        $p = new Process(['gh', ...$args], null, null, null, 60);
        $p->run();
        return $p->isSuccessful() ? $p->getOutput() : null;
    }
}
