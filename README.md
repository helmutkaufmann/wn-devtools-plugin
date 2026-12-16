# Mercator.DevTools

## Setup

Add your GitHub account and your plugin author to the site's `.env`:

```ini
GIT_OWNER=youraccount
GIT_PLUGIN_AUTHOR=yourauthor
```

| Variable | Meaning | Default | Override |
|---|---|---|---|
| `GIT_OWNER` | GitHub account that owns the plugin repositories | `PLEASE_DEFINE` | `--owner=name` |
| `GIT_PLUGIN_AUTHOR` | Author folder in `plugins/`, and the Composer vendor name | `PLEASE_DEFINE` | `--author=name` |

Until both are set, the commands stop and ask for the missing value, unless you pass `--owner` or `--author`. If the site uses `php artisan config:cache`, run it again after changing either value.

The examples below assume both are set. For another author: `php artisan git:link shop --author=acme`.

## git:list

Lists your local plugins that have a repository on GitHub: public or private, whether the folder is a git clone, a Composer package or a plain copy, and for clones whether there is anything to commit, push or pull. Read-only. Needs the GitHub CLI (`gh`), signed in.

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
php artisan git:make-composer --all --update    # also add missing packages to existing files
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

Refuses to touch a plugin that is a git clone.

Public repositories work as they are. Private ones need either a GitHub token (`composer config --global --auth github-oauth.github.com <token>`) or an SSH key for GitHub on the machine (add `--ssh`).

Options: `--owner=name`, `--constraint=^1.0`, `--composer="php83 composer.phar"`, `--backup-dir=path`, `--url=...`, `--no-db-backup`.
