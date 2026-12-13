<?php

namespace App\Support;

use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Env;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\ParserFactory;

/** Read-only release preflight. Never execute the selected release's PHP. */
final class UtcUpgrade
{
    public static function ready(string $target): bool
    {
        $connection = Env::get('DB_CONNECTION', 'sqlite');
        $url = Env::get('DB_URL');
        $options = (new ConfigurationUrlParser)->parseConfiguration([
            'driver' => $connection, 'url' => $url, 'timezone' => '+00:00',
        ]);
        $drivers = ['mysql', 'mariadb'];
        if (! in_array($options['driver'], $drivers, true)) {
            return true;
        }
        // A URL cannot turn a connection without the UTC setting into one
        // that has it, or override the incoming pin with a different zone.
        if (! in_array($connection, $drivers, true) || $options['timezone'] !== '+00:00') {
            return false;
        }

        $source = $target.'/config/database.php';
        $cache = $target.'/bootstrap/cache/config.php';
        $marker = $target.'/.vora-utc-upgrade';
        $confirmation = is_file($marker) && ! is_link($marker) ? trim((string) @file_get_contents($marker)) : '';
        if ($confirmation === 'reviewed') {
            return true;
        }
        if (Env::get('APP_CONFIG_CACHE')) {
            return false;
        }
        if ($confirmation === 'empty' && ! file_exists($target.'/artisan')
            && ! file_exists($source) && ! is_link($source) && ! file_exists($cache) && ! is_link($cache)) {
            return true;
        }

        // A generated cache is authoritative and can predate the UTC change.
        if (file_exists($cache) || is_link($cache)) {
            $database = self::field(self::read($cache), 'database');
            $default = self::field($database, 'default');
            $cachedUrl = self::field($database, 'connections', $connection, 'url');
            if (! $default instanceof String_ || $default->value !== $connection) {
                return false;
            }
            if ($url === null) {
                if (! $cachedUrl instanceof Expr\ConstFetch || strtolower($cachedUrl->name->toString()) !== 'null') {
                    return false;
                }
            } elseif (! $cachedUrl instanceof String_ || $cachedUrl->value !== $url) {
                return false;
            }
        } else {
            $database = self::read($source);
            $default = self::field($database, 'default');
            if (! self::usesDbConnection($default) && (! $default instanceof String_ || $default->value !== $connection)) {
                return false;
            }
        }
        $driver = self::field($database, 'connections', $connection, 'driver');
        $zone = self::field($database, 'connections', $connection, 'timezone');

        return $driver instanceof String_ && $driver->value === $connection
            && $zone instanceof String_ && $zone->value === '+00:00';
    }

    /** Recognize env('DB_CONNECTION', 'sqlite') without evaluating the previous release. */
    private static function usesDbConnection(?Expr $default): bool
    {
        if (! $default instanceof Expr\FuncCall || ! $default->name instanceof Name
            || $default->name->toString() !== 'env' || count($default->args) !== 2) {
            return false;
        }
        [$key, $fallback] = $default->args;

        return $key instanceof Arg && $key->name === null && ! $key->unpack
            && $key->value instanceof String_ && $key->value->value === 'DB_CONNECTION'
            && $fallback instanceof Arg && $fallback->name === null && ! $fallback->unpack
            && $fallback->value instanceof String_;
    }

    private static function read(string $path): ?Expr
    {
        if (! is_file($path) || is_link($path) || ! is_readable($path)) {
            return null;
        }
        $statements = (new ParserFactory)->createForHostVersion()->parse((string) @file_get_contents($path));
        $body = array_values(array_filter($statements ?? [], static fn ($node): bool => ! $node instanceof Use_));

        return count($body) === 1 && $body[0] instanceof Return_ ? $body[0]->expr : null;
    }

    /** Follow only literal keys, refusing ambiguous overrides or unpacked values. */
    private static function field(?Expr $node, string ...$keys): ?Expr
    {
        foreach ($keys as $key) {
            if (! $node instanceof Expr\Array_) {
                return null;
            }
            $match = null;
            foreach ($node->items as $item) {
                if (! $item?->key instanceof String_) {
                    return null;
                }
                if ($item->key->value === $key) {
                    if ($match !== null) {
                        return null;
                    }
                    $match = $item->value;
                }
            }
            $node = $match;
        }

        return $node;
    }
}
