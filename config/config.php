<?php

return [
    // GitHub account that owns the plugin repositories. The --owner option overrides it.
    'owner' => env('GIT_OWNER') ?: 'PLEASE_DEFINE',

    // Author folder in plugins/, e.g. "mercator". The --author option overrides it.
    'author' => env('GIT_PLUGIN_AUTHOR') ?: 'PLEASE_DEFINE',

    // Listed as original author in the plugins' composer.json
    'author_name'  => env('GIT_PLUGIN_AUTHOR_NAME') ?: 'PLEASE_DEFINE',
    'author_email' => env('GIT_PLUGIN_AUTHOR_EMAIL') ?: 'PLEASE_DEFINE',
];
