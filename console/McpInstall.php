<?php namespace Mercator\DevTools\Console;

class McpInstall extends McpBase
{
    protected $signature = 'mcp:install
        {--allow-advisories : Add the two known laravel/mcp 0.5 security advisories to the Composer audit ignore list}
        {--composer=composer : How Composer is called on this machine}
        {--force : Run even though APP_ENV is production}
        {--dry-run : Show what would happen, change nothing}';

    protected $description = 'Install Laravel Boost with the Winter CMS plugin and register its MCP server in .mcp.json';

    /** Laravel Boost 1.x requires laravel/mcp 0.5, which is affected by these */
    protected const ADVISORIES = ['PKSA-dy2g-9q4m-kp74', 'PKSA-5q4v-xk3h-245g'];

    public function handle(): int
    {
        if (app()->environment('production') && !$this->option('force')) {
            $this->error('APP_ENV is production. This is a development tool; add --force if you really want it here.');
            return 1;
        }

        $root = $this->readJson('composer.json');
        $have = (array) ($root->require ?? []) + (array) ($root->{'require-dev'} ?? []);
        $missing = array_values(array_diff(self::PACKAGES, array_keys($have)));

        if ($this->option('dry-run')) {
            $this->line($missing ? 'Would run: composer require --dev ' . implode(' ', $missing) : 'All packages are already in composer.json.');
            if ($this->option('allow-advisories')) {
                $this->line('Would add to config.audit.ignore: ' . implode(', ', self::ADVISORIES));
            }
            $this->line('Would add the server "' . self::SERVER . '" to .mcp.json');
            $this->info('Dry run: nothing was changed.');
            return 0;
        }

        $this->remember();
        try {
            if ($this->option('allow-advisories')) {
                $root->config ??= new \stdClass;
                $root->config->audit ??= new \stdClass;
                $ignore = $root->config->audit->ignore ?? [];
                if (is_array($ignore)) {
                    $root->config->audit->ignore = array_values(array_unique(array_merge($ignore, self::ADVISORIES)));
                } else {
                    foreach (self::ADVISORIES as $id) {
                        $ignore->$id ??= 'Required by Laravel Boost 1.x';
                    }
                }
                $this->writeJson('composer.json', $root);
            }

            if ($missing) {
                $this->line('running composer require --dev ' . implode(' ', $missing) . ' ...');
                $this->run_([...$this->composerCommand(), 'require', '--dev', '--no-scripts', '--no-interaction', ...$missing]);
            } else {
                $this->line('packages are already in composer.json');
            }
            $this->rediscover();

            $mcp = $this->readJson('.mcp.json');
            $mcp->mcpServers ??= new \stdClass;
            $mcp->mcpServers->{self::SERVER} = (object) [
                'command' => PHP_BINARY,
                'args' => [base_path('artisan'), 'boost:mcp'],
            ];
            $this->writeJson('.mcp.json', $mcp);
            $this->line('added "' . self::SERVER . '" to .mcp.json');
        } catch (\Throwable $e) {
            $this->restore();
            $this->error($e->getMessage());
            if (!$this->option('allow-advisories') && preg_match('/advisor/i', $e->getMessage())) {
                $this->warn('Composer blocks laravel/mcp 0.5 because of known security advisories, and Laravel Boost 1.x needs that version.');
                $this->line('If that is acceptable for a development machine, run: php artisan mcp:install --allow-advisories');
            }
            $this->error('Nothing was installed. composer.json, composer.lock and .mcp.json are as they were.');
            return 1;
        }

        $this->info('Done. Restart your AI tool so that it picks up the MCP server.');
        return 0;
    }
}
