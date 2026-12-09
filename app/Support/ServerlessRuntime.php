<?php

namespace App\Support;

class ServerlessRuntime
{
    /**
     * Prepares writable /tmp storage and bootstrap cache directories for Vercel's
     * read-only serverless filesystem and applies safe defaults without overriding
     * explicitly configured environment variables.
     *
     * @param  array<string, string>|null  $envOverride  Optional env map for isolated testing
     * @return array{storage_path: string, bootstrap_cache_path: string, applied_defaults: array<string, string>}
     */
    public static function prepareVercelEnvironment(?string $tmpRoot = null, ?array $envOverride = null): array
    {
        $baseTmp = rtrim($tmpRoot ?: sys_get_temp_dir(), '/\\');
        $storagePath = $baseTmp.'/storage';
        $bootstrapCachePath = $baseTmp.'/bootstrap/cache';

        $directories = [
            $storagePath.'/app/public',
            $storagePath.'/framework/views',
            $storagePath.'/framework/cache',
            $storagePath.'/framework/cache/data',
            $storagePath.'/framework/sessions',
            $storagePath.'/logs',
            $bootstrapCachePath,
        ];

        foreach ($directories as $dir) {
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }

        $isVercel = self::readEnv('VERCEL', $envOverride) !== ''
            || self::readEnv('VERCEL_ENV', $envOverride) !== '';

        $defaults = [
            'APP_STORAGE_PATH' => $storagePath,
            'VIEW_COMPILED_PATH' => $storagePath.'/framework/views',
            'APP_CONFIG_CACHE' => $bootstrapCachePath.'/config.php',
            'APP_ROUTES_CACHE' => $bootstrapCachePath.'/routes-v7.php',
            'APP_EVENTS_CACHE' => $bootstrapCachePath.'/events.php',
            'APP_PACKAGES_CACHE' => $bootstrapCachePath.'/packages.php',
            'APP_SERVICES_CACHE' => $bootstrapCachePath.'/services.php',
        ];

        if ($isVercel || $envOverride !== null) {
            $defaults += [
                'LOG_CHANNEL' => 'stderr',
                'SESSION_DRIVER' => 'cookie',
                'QUEUE_CONNECTION' => 'sync',
                'CACHE_STORE' => 'array',
                'TRUSTED_PROXIES' => '*',
                'FORCE_HTTPS' => 'true',
            ];
        }

        $applied = [];
        foreach ($defaults as $key => $value) {
            if (self::readEnv($key, $envOverride) === '') {
                $applied[$key] = $value;
                if ($envOverride === null) {
                    self::exportEnv($key, $value);
                }
            }
        }

        return [
            'storage_path' => $storagePath,
            'bootstrap_cache_path' => $bootstrapCachePath,
            'applied_defaults' => $applied,
        ];
    }

    /**
     * Entrypoint hook executed by api/index.php on Vercel serverless invocations.
     * Normalizes SCRIPT_NAME to /index.php so Symfony Request::capture() never strips
     * the /api prefix from /api/v1/* routes when routed through /api/index.php.
     */
    public static function bootstrapVercelRequest(string $publicIndexPath, ?string $tmpRoot = null): void
    {
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['SCRIPT_FILENAME'] = $publicIndexPath;
        $_SERVER['PHP_SELF'] = '/index.php';

        $resolvedTmp = $tmpRoot ?: ((DIRECTORY_SEPARATOR === '/' && is_dir('/tmp')) ? '/tmp' : sys_get_temp_dir());
        self::prepareVercelEnvironment($resolvedTmp);
    }

    /**
     * Resolves a PostgreSQL connection URL from Laravel or Vercel Neon integration
     * environment variables and normalizes SSL parameters for PHP pdo_pgsql (libpq).
     *
     * @param  array<string, mixed>|null  $envOverride
     */
    public static function resolvePostgresUrl(?array $envOverride = null): ?string
    {
        $candidates = [
            'DB_URL',
            'POSTGRES_URL',
            'DATABASE_URL',
            'POSTGRES_URL_NON_POOLING',
            'DATABASE_URL_UNPOOLED',
        ];

        foreach ($candidates as $key) {
            $raw = self::readEnv($key, $envOverride);
            if ($raw === '') {
                continue;
            }

            $lower = strtolower($raw);
            if (str_starts_with($lower, 'postgres://') || str_starts_with($lower, 'postgresql://')) {
                return self::normalizePostgresUrl($raw);
            }
        }

        return null;
    }

    /**
     * Normalizes PostgreSQL connection URLs for PHP pdo_pgsql / libpq compatibility:
     * - upgrades postgres:// scheme to postgresql://
     * - translates Node/pg ssl=true or sslmode=no-verify to sslmode=require
     * - strips non-libpq query params (channel_binding, pgbouncer, supa)
     * - defaults remote hosts (such as *.neon.tech) to sslmode=require
     */
    public static function normalizePostgresUrl(?string $rawUrl): ?string
    {
        if ($rawUrl === null) {
            return null;
        }

        $trimmed = trim($rawUrl);
        if ($trimmed === '') {
            return null;
        }

        if (stripos($trimmed, 'postgres://') === 0) {
            $trimmed = 'postgresql://'.substr($trimmed, strlen('postgres://'));
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts) || empty($parts['host'])) {
            return $trimmed;
        }

        $host = (string) $parts['host'];
        $isLocal = in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true);

        $query = [];
        if (isset($parts['query']) && $parts['query'] !== '') {
            parse_str($parts['query'], $query);
        }

        unset($query['channel_binding'], $query['pgbouncer'], $query['supa'], $query['schema']);

        if (! isset($query['sslmode']) && isset($query['ssl'])) {
            $sslFlag = strtolower(trim((string) $query['ssl']));
            $query['sslmode'] = in_array($sslFlag, ['0', 'false', 'off', 'disable'], true)
                ? 'disable'
                : 'require';
        }
        unset($query['ssl']);

        $validModes = ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'];
        if (isset($query['sslmode'])) {
            $mode = strtolower(trim((string) $query['sslmode']));
            if (in_array($mode, ['no-verify', 'true', '1', 'on'], true)) {
                $query['sslmode'] = 'require';
            } elseif (in_array($mode, ['false', '0', 'off'], true)) {
                $query['sslmode'] = 'disable';
            } elseif (in_array($mode, $validModes, true)) {
                $query['sslmode'] = $mode;
            } else {
                $query['sslmode'] = $isLocal ? 'prefer' : 'require';
            }
        } elseif (! $isLocal) {
            $query['sslmode'] = 'require';
        }

        $scheme = $parts['scheme'] ?? 'postgresql';
        $auth = '';
        if (isset($parts['user']) && $parts['user'] !== '') {
            $auth = $parts['user'];
            if (isset($parts['pass'])) {
                $auth .= ':'.$parts['pass'];
            }
            $auth .= '@';
        }

        $formattedHost = str_contains($host, ':') && ! str_starts_with($host, '[')
            ? "[{$host}]"
            : $host;
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = $parts['path'] ?? '';
        $queryString = $query !== []
            ? '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986)
            : '';

        return "{$scheme}://{$auth}{$formattedHost}{$port}{$path}{$queryString}";
    }

    /**
     * @param  array<string, mixed>|null  $envOverride
     */
    private static function readEnv(string $key, ?array $envOverride = null): string
    {
        if ($envOverride !== null) {
            return isset($envOverride[$key]) ? trim((string) $envOverride[$key]) : '';
        }

        if (isset($_ENV[$key]) && trim((string) $_ENV[$key]) !== '') {
            return trim((string) $_ENV[$key]);
        }

        if (isset($_SERVER[$key]) && trim((string) $_SERVER[$key]) !== '') {
            return trim((string) $_SERVER[$key]);
        }

        $val = getenv($key);

        return is_string($val) ? trim($val) : '';
    }

    private static function exportEnv(string $key, string $value): void
    {
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}
