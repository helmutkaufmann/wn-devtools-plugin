<?php namespace Mercator\DevTools\Console;

use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Process\Process;

abstract class McpBase extends Command
{
    protected const SERVER = 'laravel-boost';
    protected const PACKAGES = ['winter/wn-laravelboost-plugin', 'laravel/boost', 'laravel/mcp'];

    /** Contents of the files we may change, null if the file did not exist */
    protected array $saved = [];

    protected function composerCommand(): array
    {
        return preg_split('/\s+/', trim($this->option('composer')));
    }

    protected function remember(): void
    {
        foreach (['composer.json', 'composer.lock', '.mcp.json', 'config/app.php'] as $file) {
            $path = base_path($file);
            $this->saved[$file] = is_file($path) ? file_get_contents($path) : null;
        }
    }

    protected function restore(): void
    {
        foreach ($this->saved as $file => $content) {
            if ($content === null) {
                @unlink(base_path($file));
            } else {
                file_put_contents(base_path($file), $content);
            }
        }
    }

    /**
     * Sites often load the Boost service provider in config/app.php. Without a class_exists() check
     * the site stops booting as soon as the package is gone. Returns the guarded file contents,
     * or null if nothing needs to change.
     */
    protected function guardedAppConfig(): ?string
    {
        $path = base_path('config/app.php');
        if (!is_file($path)) {
            return null;
        }
        $old = file_get_contents($path);
        $class = 'Laravel\\Boost\\BoostServiceProvider::class';
        $lines = explode("\n", $old);
        foreach ($lines as $i => &$line) {
            $code = ltrim($line);
            if (!str_contains($line, $class) || str_contains($line, 'class_exists') || str_starts_with($code, '//') || str_starts_with($code, '*')) {
                continue;
            }
            $condition = "env('APP_ENV') === 'local'";
            if (substr_count($line, $condition) !== 1) {
                throw new RuntimeException('config/app.php line ' . ($i + 1) . " loads the Boost service provider in a way I do not recognise:\n  " . trim($line) . "\nRemove that line or wrap it in class_exists() first, otherwise the site will not boot without Boost.");
            }
            $line = str_replace($condition, $condition . ' && class_exists(' . $class . ')', $line);
        }
        unset($line);
        $new = implode("\n", $lines);
        return $new === $old ? null : $new;
    }

    protected function readJson(string $file): object
    {
        $path = base_path($file);
        if (!is_file($path)) {
            return new \stdClass;
        }
        $data = json_decode(file_get_contents($path));
        if (!is_object($data)) {
            throw new RuntimeException("$file is not valid JSON");
        }
        return $data;
    }

    protected function writeJson(string $file, object $data): void
    {
        file_put_contents(base_path($file), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    protected function run_(array $cmd): void
    {
        $p = new Process($cmd, base_path(), null, null, null);
        $p->run();
        if (!$p->isSuccessful()) {
            $lines = array_filter(
                explode("\n", $p->getErrorOutput() . "\n" . $p->getOutput()),
                fn ($l) => trim($l) !== '' && stripos($l, 'deprecat') === false
            );
            throw new RuntimeException(implode("\n", array_slice($lines, -20)));
        }
    }

    /** The cached package manifest lists service providers, so it has to be rebuilt in a fresh process. */
    protected function rediscover(): void
    {
        foreach (['storage/framework/packages.php', 'storage/framework/services.php', 'bootstrap/cache/packages.php', 'bootstrap/cache/services.php'] as $file) {
            @unlink(base_path($file));
        }
        $this->run_([PHP_BINARY, 'artisan', 'package:discover']);
    }
}
