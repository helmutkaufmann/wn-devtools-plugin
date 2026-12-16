# Mercator.DevTools

## git:link

Removes plugins from Composer and puts a git clone from GitHub in their place. Meant for a fresh development copy of a site. **Do not run it on production.**

```bash
php artisan git:link mercator --all --dry-run      # show what would happen
php artisan git:link mercator --all                # all plugins in plugins/mercator
php artisan git:link mercator blocks sun           # only these
php artisan git:link mercator blocks --keep-files  # keep the local files, only attach the repository
```

For each plugin:

1. The repository `<owner>/wn-<plugin>-plugin` is cloned into a temporary folder. If that fails, nothing is changed
2. The plugin folder is backed up
3. The package is removed from `composer.json`, `composer.lock` and `vendor/composer/installed.json`. All three matter: if it were only removed from `composer.json`, the next `composer update` would uninstall it, which deletes the folder
4. The folder is replaced by the clone

Folders that already contain a `.git` are never touched.

| Option | Effect |
|---|---|
| `--all` | All plugin folders of the author |
| `--dry-run` | Change nothing |
| `--keep-files` | Don't replace the files, only attach the repository. Differences show up in `git status`. Composer files are cleaned up as above |
| `--owner=name` | GitHub account (default `helmutkaufmann`) |
| `--https` | Use HTTPS instead of SSH |

Backups go to `storage/git-link-backups/<timestamp>/`.

## git:composer

Prints the Composer commands that install your plugins from their private GitHub repositories, for example on production. It only prints, it changes nothing. Needs the GitHub CLI (`gh`), signed in.

```bash
php artisan git:composer mercator                # all plugins with a private repository
php artisan git:composer mercator blocks sun     # only these
php artisan git:composer mercator --public       # include public repositories
```

The target machine needs a GitHub token that can read the repositories:

```bash
composer config --global --auth github-oauth.github.com <token>
```
