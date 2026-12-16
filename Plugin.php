<?php namespace Mercator\DevTools;

use System\Classes\PluginBase;

class Plugin extends PluginBase
{
    public function pluginDetails()
    {
        return [
            'name'        => 'Dev Tools',
            'description' => 'Console tools for local development.',
            'author'      => 'Mercator',
            'icon'        => 'icon-code-fork',
        ];
    }

    public function register()
    {
        // Winter does not auto-discover packages, and Laravel Boost's MCP server needs this provider
        $mcp = 'Laravel\\Mcp\\Server\\McpServiceProvider';
        if ($this->app->environment('local') && class_exists($mcp)) {
            $this->app->register($mcp);
        }

        $this->registerConsoleCommand('mercator.gitlink', Console\GitLink::class);
        $this->registerConsoleCommand('mercator.mcpinstall', Console\McpInstall::class);
        $this->registerConsoleCommand('mercator.mcpuninstall', Console\McpUninstall::class);
        $this->registerConsoleCommand('mercator.gitlist', Console\GitList::class);
        $this->registerConsoleCommand('mercator.gitcomposer', Console\GitComposer::class);
        $this->registerConsoleCommand('mercator.gitmakecomposer', Console\GitMakeComposer::class);
        $this->registerConsoleCommand('mercator.gitcreate', Console\GitCreate::class);
        $this->registerConsoleCommand('mercator.gittocomposer', Console\GitToComposer::class);
    }
}
