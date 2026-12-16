# Mercator.DevTools

## Setup

Add your GitHub account and your plugin author to the site's `.env`:

```ini
GIT_OWNER=youraccount
GIT_PLUGIN_AUTHOR=yourauthor
GIT_PLUGIN_AUTHOR_NAME="Your Name"
GIT_PLUGIN_AUTHOR_EMAIL=you@example.com
```

| Variable | Meaning | Default | Override |
|---|---|---|---|
| `GIT_OWNER` | GitHub account that owns the plugin repositories | `PLEASE_DEFINE` | `--owner=name` |
| `GIT_PLUGIN_AUTHOR` | Author folder in `plugins/`, and the Composer vendor name | `PLEASE_DEFINE` | `--author=name` |

`GIT_PLUGIN_AUTHOR_NAME` and `GIT_PLUGIN_AUTHOR_EMAIL` are the person `git:make-composer` lists as original author in `composer.json`. Both default to `PLEASE_DEFINE`; without a name, no author is written. They are only applied to plugins of the author in `GIT_PLUGIN_AUTHOR`: with `--author=someoneelse`, no original author is written or changed.

Until `GIT_OWNER` and `GIT_PLUGIN_AUTHOR` are set, the commands stop and ask for the missing value, unless you pass `--owner` or `--author`. If the site uses `php artisan config:cache`, run it again after changing either value.

The examples below assume both are set. For another author: `php artisan git:link shop --author=acme`.

## git:list

Lists your local plugins that have a repository on GitHub: public or private, whether the folder is a git clone, a Composer package or a plain copy, and for clones whether there is anything to commit, push or pull. Read-only. Uses the GitHub CLI (`gh`) if it is installed. Without it, for example on shared hosting, it asks the GitHub API with `GITHUB_TOKEN` or the token from Composer's `auth.json`; without a token only public repositories are shown.

```bash
php artisan git:list
php artisan git:list --all   # also plugins without a repository
```

"To pull" is based on the last `git fetch`.

## git:link

Removes plugins from Composer and puts a git clone from GitHub in their place. Meant for a fresh development copy of a site. **Do not run it on production.**

```bash
php artisan git:link --all --dry-run      # show what would happen
php artisan git:link --all                # all all plugins of the author
php artisan git:link blocks sun           # only these
php artisan git:link blocks --keep-files  # keep the local files, only attach the repository
```

For each plugin:

1. The repository `<owner>/wn-<plugin>-plugin` is cloned into a temporary folder. If that fails, nothing is changed
2. The plugin folder is backed up
3. The package is removed from `composer.json`, `composer.lock` and `vendor/composer/installed.json`. All three matter: if it were only removed from `composer.json`, the next `composer update` would uninstall it, which deletes the folder
4. The folder is replaced by the clone. Files that exist locally but not on GitHub are kept. Where a file exists in both, GitHub's version wins and the local one is in the backup

Folders that already contain a `.git` are never touched.

| Option | Effect |
|---|---|
| `--all` | All plugin folders of the author |
| `--dry-run` | Change nothing |
| `--keep-files` | Don't replace the files, only attach the repository. Differences show up in `git status`. Composer files are cleaned up as above |
| `--owner=name` | GitHub account (default: `GIT_OWNER` from `.env`) |
| `--https` | Use HTTPS instead of SSH |

Backups go to `storage/git-link-backups/<timestamp>/`.

## git:composer

Prints the Composer commands that install your plugins from their private GitHub repositories, for example on production. It only prints, it changes nothing. Needs the GitHub CLI (`gh`), signed in.

```bash
php artisan git:composer                # all plugins with a private repository
php artisan git:composer blocks sun     # only these
php artisan git:composer --public       # include public repositories
```

The target machine needs a GitHub token that can read the repositories:

```bash
composer config --global --auth github-oauth.github.com <token>
```

## git:make-composer

Creates a `composer.json` for plugins that have none. It scans the plugin's PHP code for the Composer packages it uses, looking in the site's `vendor/` and in the plugin's own `vendor/`. Packages that come with Winter or Laravel are left out.

```bash
php artisan git:make-composer --all --dry-run   # show what would happen
php artisan git:make-composer quiz sun          # create for these
php artisan git:make-composer --all --update    # also add missing packages and the original author to existing files
```

Without `--update`, existing files are only checked. Libraries that are referenced only through strings cannot be detected.

## git:create

Creates the repository `<owner>/wn-<plugin>-plugin` on GitHub and pushes the plugin to it. Uncommitted files are committed first. Refuses if the repository exists or the plugin already has an `origin`. Needs the GitHub CLI (`gh`), signed in.

```bash
php artisan git:create myplugin --dry-run
php artisan git:create myplugin              # private
php artisan git:create myplugin --public
```

Options: `--owner=name`, `--https`, `--message="First version"`.

## git:to-composer

For production: replaces a plugin that was copied onto the server with its Composer package, keeping the plugin's data.

```bash
php artisan git:to-composer quiz --dry-run
php artisan git:to-composer quiz
```

It backs up the database (SQLite) and the composer files, moves the plugin folder to `~/winter-backups/`, adds the repository, runs `composer require` and `winter:up`, and checks that no plugin table has lost rows. If Composer fails, the folder and the composer files are put back.

Refuses to touch a plugin that is a git clone, unless you add `--force`. It then lists uncommitted changes, unpushed commits and stashes, and moves the whole clone including `.git` to the backup folder. Combine with `--dry-run` to see the list first.

Public repositories work as they are. Private ones need either a GitHub token (`composer config --global --auth github-oauth.github.com <token>`) or an SSH key for GitHub on the machine (add `--ssh`).

The package is expected to be called `<author>/wn-<plugin>-plugin`; failing that, the name in the local `composer.json` is tried.

Options: `--package=vendor/name`, `--owner=name`, `--constraint=^1.0`, `--composer="php83 composer.phar"`, `--backup-dir=path`, `--url=...`, `--no-db-backup`.

## mcp:install and mcp:uninstall

Installs or removes [Laravel Boost](https://github.com/laravel/boost) with the [Winter CMS Boost plugin](https://github.com/wintercms/wn-laravelboost-plugin), which gives AI tools an MCP server that knows your Winter site. For development machines. These two commands need neither `GIT_OWNER` nor `GIT_PLUGIN_AUTHOR`.

```bash
php artisan mcp:install --dry-run
php artisan mcp:install
php artisan mcp:install --allow-advisories   # if Composer blocks laravel/mcp
php artisan mcp:uninstall
php artisan mcp:uninstall --keep-packages    # only take the server out of .mcp.json
```

`mcp:install` adds the packages as dev dependencies (unless they are already required) and registers the server `laravel-boost` in `.mcp.json`, keeping any other servers in that file. It refuses to run when `APP_ENV` is `production`, unless you add `--force`.

Laravel Boost 1.x, which the Winter plugin requires, needs `laravel/mcp` 0.5. That version has known security advisories and current Composer versions refuse to install it. `--allow-advisories` adds those two advisories to `config.audit.ignore` in your `composer.json`; without the flag nothing is allowed.

Winter does not auto-discover packages, so devtools itself registers the `laravel/mcp` service provider (only when `APP_ENV` is `local`). Without that, `boost:mcp` fails with `The command "mcp:start" does not exist`.

If `config/app.php` loads `Laravel\Boost\BoostServiceProvider` without checking that it exists, `mcp:uninstall` adds a `class_exists()` check first. Otherwise the site would not boot once the package is gone.

If Composer fails, `composer.json`, `composer.lock` and `.mcp.json` are put back. Composer scripts are not run; the package manifest is rebuilt instead.
