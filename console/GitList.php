<?php namespace Mercator\DevTools\Console;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class GitList extends Command
{
    protected $signature = 'git:list
        {--author= : Author folder in plugins/, e.g. mercator (default: GIT_PLUGIN_AUTHOR from .env)}
        {--owner= : GitHub account that owns the repositories (default: GIT_OWNER from .env)}
        {--all : Also show plugins that have no repository on GitHub}';

    protected $description = 'List the local plugins that have a repository on GitHub, and how they are installed';

    public function handle(): int
    {
        $author = strtolower($this->option('author') ?: config('mercator.devtools::author', 'PLEASE_DEFINE'));
        if ($author === 'please_define') {
            $this->error('No plugin author defined. Add GIT_PLUGIN_AUTHOR=yourauthor to .env, or pass --author=yourauthor');
            return 1;
        }
        if (($this->option('owner') ?: config('mercator.devtools::owner', 'PLEASE_DEFINE')) === 'PLEASE_DEFINE') {
            $this->error('No GitHub account defined. Add GIT_OWNER=youraccount to .env, or pass --owner=youraccount');
            return 1;
        }
        $root = plugins_path($author);
        if (!preg_match('/^[a-z0-9_-]+$/', $author) || !is_dir($root)) {
            $this->error("No folder plugins/$author");
            return 1;
        }
        $owner = $this->option('owner') ?: config('mercator.devtools::owner', 'PLEASE_DEFINE');

        $json = $this->output_(['gh', 'repo', 'list', $owner, '--limit', '1000', '--json', 'name,visibility']);
        if ($json === null) {
            $this->error('Could not list the repositories. Is the GitHub CLI installed and signed in? (gh auth login)');
            return 1;
        }
        $visibility = [];
        foreach (json_decode($json, true) as $repo) {
            $visibility[strtolower($repo['name'])] = strtolower($repo['visibility']);
        }

        $lock = json_decode((string) @file_get_contents(base_path('composer.lock')), true) ?: [];
        $installed = array_map(
            fn ($p) => strtolower($p['name']),
            array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? [])
        );

        $rows = [];
        $without = 0;
        foreach (glob($root . '/*', GLOB_ONLYDIR) as $dir) {
            $name = basename($dir);
            $repo = 'wn-' . str_replace('.', '-', strtolower($name)) . '-plugin';
            $v = $visibility[$repo] ?? null;
            if ($v === null) {
                $without++;
                if (!$this->option('all')) {
                    continue;
                }
            }
            $meta = is_file("$dir/composer.json") ? json_decode(file_get_contents("$dir/composer.json")) : null;
            $composer = in_array(strtolower($meta->name ?? "$author/$repo"), $installed, true);
            $isGit = is_dir("$dir/.git");
            $rows[] = [
                $name,
                $v === null ? '-' : "$owner/$repo",
                $v ?? '-',
                $composer ? 'composer' : ($isGit ? 'git clone' : 'plain copy'),
                $isGit ? $this->state($dir) : '',
            ];
        }

        $this->table(['Plugin', 'GitHub', 'Visibility', 'Local', 'State'], $rows);
        if ($without && !$this->option('all')) {
            $this->line("$without folder(s) without a repository on GitHub are not shown. Add --all to see them.");
        }
        return 0;
    }

    /** Based on what git knows locally. Does not contact GitHub. */
    protected function state(string $dir): string
    {
        $status = $this->output_(['git', 'status', '--porcelain'], $dir);
        if ($status === null) {
            return 'git error';
        }
        $parts = [];
        if ($changed = count(array_filter(explode("\n", $status)))) {
            $parts[] = "$changed changed";
        }
        $counts = $this->output_(['git', 'rev-list', '--left-right', '--count', '@{upstream}...HEAD'], $dir);
        if ($counts === null) {
            $parts[] = 'no upstream';
        } else {
            [$behind, $ahead] = array_map('intval', preg_split('/\s+/', trim($counts)));
            if ($ahead) {
                $parts[] = "$ahead to push";
            }
            if ($behind) {
                $parts[] = "$behind to pull";
            }
        }
        return $parts ? implode(', ', $parts) : 'clean';
    }

    protected function output_(array $cmd, ?string $dir = null): ?string
    {
        $env = ['GIT_TERMINAL_PROMPT' => '0', 'GIT_OPTIONAL_LOCKS' => '0'];
        if ($dir !== null) {
            $env['GIT_CEILING_DIRECTORIES'] = dirname($dir);
        }
        $p = new Process($cmd, $dir, $env, null, 60);
        try {
            $p->run();
        } catch (\Throwable $e) {
            return null;
        }
        return $p->isSuccessful() ? $p->getOutput() : null;
    }
}
