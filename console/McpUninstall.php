<?php namespace Mercator\DevTools\Console;

class McpUninstall extends McpBase
{
    protected $signature = 'mcp:uninstall
        {--keep-packages : Only remove the MCP server from .mcp.json}
        {--composer=composer : How Composer is called on this machine}
        {--dry-run : Show what would happen, change nothing}';

    protected $description = 'Remove the Laravel Boost MCP server from .mcp.json and uninstall Boost and the Winter CMS plugin';

    public function handle(): int
    {
        $root = $this->readJson('composer.json');
        $groups = [];
        if (!$this->option('keep-packages')) {
            foreach (['require' => [], 'require-dev' => ['--dev']] as $section => $flags) {
                $found = array_values(array_intersect(self::PACKAGES, array_keys((array) ($root->$section ?? []))));
                if ($found) {
                    $groups[] = [$flags, $found];
                }
            }
            if ($groups && is_dir(plugins_path('winter/laravelboost/.git'))) {
                $this->error('plugins/winter/laravelboost is a git clone, and Composer would delete it. Move it away first, or use --keep-packages.');
                return 1;
            }
        }

        $appConfig = null;
        if ($groups) {
            try {
                $appConfig = $this->guardedAppConfig();
            } catch (\RuntimeException $e) {
                $this->error($e->getMessage());
                return 1;
            }
        }

        $mcp = $this->readJson('.mcp.json');
        $registered = isset($mcp->mcpServers->{self::SERVER});

        if (!$registered && !$groups) {
            $this->line('Nothing to do.');
            return 0;
        }
        if ($this->option('dry-run')) {
            if ($registered) {
                $this->line('Would remove the server "' . self::SERVER . '" from .mcp.json');
            }
            if ($appConfig !== null) {
                $this->line('Would add a class_exists() check for the Boost service provider in config/app.php');
            }
            foreach ($groups as [$flags, $found]) {
                $this->line('Would run: composer remove ' . implode(' ', [...$flags, ...$found]));
            }
            $this->info('Dry run: nothing was changed.');
            return 0;
        }

        $this->remember();
        $composerRan = false;
        try {
            if ($appConfig !== null) {
                file_put_contents(base_path('config/app.php'), $appConfig);
                $this->line('added a class_exists() check for the Boost service provider to config/app.php');
            }
            if ($registered) {
                unset($mcp->mcpServers->{self::SERVER});
                if (!(array) $mcp->mcpServers) {
                    $mcp->mcpServers = new \stdClass;
                }
                $this->writeJson('.mcp.json', $mcp);
                $this->line('removed "' . self::SERVER . '" from .mcp.json');
            }
            foreach ($groups as [$flags, $found]) {
                $this->line('running composer remove ' . implode(' ', $found) . ' ...');
                $composerRan = true;
                $this->run_([...$this->composerCommand(), 'remove', ...$flags, '--no-scripts', '--no-interaction', ...$found]);
            }
            if ($groups) {
                $this->rediscover();
            }
        } catch (\Throwable $e) {
            $this->restore();
            $this->error($e->getMessage());
            if ($composerRan) {
                $this->line('reinstalling the packages ...');
                try {
                    $this->run_([...$this->composerCommand(), 'install', '--no-scripts', '--no-interaction']);
                    $this->rediscover();
                } catch (\Throwable $again) {
                    $this->warn('Please run "composer install": ' . $again->getMessage());
                }
            }
            $this->error('Rolled back: composer.json, composer.lock, .mcp.json and config/app.php are as they were.');
            return 1;
        }

        $this->info('Done.');
        return 0;
    }
}
