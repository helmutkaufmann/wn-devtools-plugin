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
        $this->registerConsoleCommand('mercator.gitlink', Console\GitLink::class);
        $this->registerConsoleCommand('mercator.gitlist', Console\GitList::class);
        $this->registerConsoleCommand('mercator.gitcomposer', Console\GitComposer::class);
        $this->registerConsoleCommand('mercator.gitmakecomposer', Console\GitMakeComposer::class);
        $this->registerConsoleCommand('mercator.gitcreate', Console\GitCreate::class);
        $this->registerConsoleCommand('mercator.gittocomposer', Console\GitToComposer::class);
    }
}
