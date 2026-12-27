<?php
declare(strict_types=1);
namespace Sib\Management;

final class Config
{
    public const MODULE = 'ooosib.management';
    public const CODE = 'upp_management';
    public const PATH = '/etc/sib-upp-management/config.php';
    public const ENV_PATH = '/etc/sib-upp-management/.env';
    public const CONTEXT_TTL = 900;

    public static function load(): array
    {
        if (is_file(self::ENV_PATH)) { return self::fromEnvFile(self::ENV_PATH); }
        $path = realpath(self::PATH);
        if (!$path || !is_readable($path) || (fileperms($path) & 0027)) {
            throw new \RuntimeException('Configuration unavailable or permissions unsafe');
        }
        $cfg = require $path;
        if (!is_array($cfg) || !is_array($cfg['allowed_users'] ?? null)) {
            throw new \RuntimeException('Invalid configuration');
        }
        return $cfg;
    }

    /** Read literal KEY=value lines. Never execute, expand, or log file contents. */
    private static function envValues(string $text): array
    {
        $allowed = ['SIB_ENABLED','BITRIX_BASE_URL','BITRIX_DOCUMENT_ROOT','BITRIX_ALLOWED_USER_IDS','BITRIX_DIAGNOSTIC_ADMIN_IDS',
            'AI_STAR_BASE_URL','AI_STAR_MODEL_ID','AI_STAR_API_KEY','AI_ALLOW_DATA_TO_AI',
            'AI_MAX_ROUNDS','SIB_AI_TOOL_ADAPTER','UPP_ODATA_BASE_URL','UPP_ODATA_USERNAME','UPP_ODATA_PASSWORD',
            'UPP_ALLOW_INTERNAL_HTTP','UPP_MAX_ROWS','UPP_ANALYTICS_MAX_ROWS','UPP_SOURCES_FILE',
            'SIB_CLARIFICATION_TTL','SIB_REPORT_CONTEXT_TTL'];
        $values = [];
        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $line) {
            if ($line === '' || str_starts_with(ltrim($line), '#')) { continue; }
            if (!preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/D', $line, $match)
                || !in_array($match[1], $allowed, true) || array_key_exists($match[1], $values)) {
                throw new \RuntimeException('Invalid environment configuration');
            }
            $values[$match[1]] = $match[2];
        }
        return $values;
    }

    private static function flag(array $values, string $key): bool
    {
        $value = $values[$key] ?? 'false';
        if ($value !== 'true' && $value !== 'false') {
            throw new \RuntimeException('Invalid environment configuration');
        }
        return $value === 'true';
    }

    private static function boundedInt(array $values, string $key, int $default, int $min, int $max): int
    {
        $value = $values[$key] ?? (string)$default;
        if (!preg_match('/^[0-9]{1,5}$/D', $value) || (int)$value < $min || (int)$value > $max) {
            throw new \RuntimeException('Invalid environment configuration');
        }
        return (int)$value;
    }

    private static function ids(string $rawIds): array
    {
        $ids = [];
        if ($rawIds !== '') {
            foreach (explode(',', $rawIds) as $raw) {
                if (!preg_match('/^[1-9][0-9]{0,9}$/D', $raw) || (int)$raw > 2147483647) {
                    throw new \RuntimeException('Invalid environment configuration');
                }
                $ids[] = (int)$raw;
            }
            if (count($ids) !== count(array_unique($ids))) {
                throw new \RuntimeException('Invalid environment configuration');
            }
        }
        return $ids;
    }

    private static function buildEnv(array $values, array $profile): array
    {
        $ids = self::ids($values['BITRIX_ALLOWED_USER_IDS'] ?? '');
        $admins = isset($values['BITRIX_DIAGNOSTIC_ADMIN_IDS'])?self::ids($values['BITRIX_DIAGNOSTIC_ADMIN_IDS']):null;
        if ($admins!==null && array_diff($admins,$ids)!==[]) { throw new \RuntimeException('Diagnostic admins must have module access'); }
        $aiUrl = $values['AI_STAR_BASE_URL'] ?? '';
        $odataUrl = $values['UPP_ODATA_BASE_URL'] ?? '';
        $bitrixUrl = $values['BITRIX_BASE_URL'] ?? '';
        $allowHttp = self::flag($values, 'UPP_ALLOW_INTERNAL_HTTP');
        if ($aiUrl !== '') { $aiUrl = self::url($aiUrl); }
        if ($odataUrl !== '') { $odataUrl = self::url($odataUrl, !$allowHttp); }
        if ($bitrixUrl !== '') { $bitrixUrl = self::url($bitrixUrl); }
        $docroot = $values['BITRIX_DOCUMENT_ROOT'] ?? '';
        if ($docroot !== '' && (!str_starts_with($docroot, '/') || str_contains($docroot, '..'))) {
            throw new \RuntimeException('Invalid environment configuration');
        }
        $sources = $profile['sources'] ?? [];
        $virtual = $profile['virtual_sources'] ?? [];
        $referenceCatalogs = $profile['reference_catalogs'] ?? [];
        $classification=$profile['project_purchase_classification']??[];
        if (!is_array($sources) || !is_array($virtual) || !is_array($referenceCatalogs) || !is_array($classification)) {
            throw new \RuntimeException('Invalid source profile');
        }
        $enabled = self::flag($values,'SIB_ENABLED');
        $ready = $bitrixUrl !== '' && $docroot !== '' && $ids !== []
            && $odataUrl !== '' && ($values['UPP_ODATA_USERNAME'] ?? '') !== ''
            && ($values['UPP_ODATA_PASSWORD'] ?? '') !== ''
            ;
        return [
            'enabled' => $enabled && $ready,
            'diagnostics_enabled' => $enabled,
            'allowed_users' => $ids,
            'diagnostic_admins' => $admins,
            'context' => ['clarification'=>self::boundedInt($values,'SIB_CLARIFICATION_TTL',self::CONTEXT_TTL,1,3600),
                'report'=>self::boundedInt($values,'SIB_REPORT_CONTEXT_TTL',self::CONTEXT_TTL,1,3600)],
            'bitrix' => ['base_url'=>$bitrixUrl, 'document_root'=>$docroot],
            'ai' => ['base_url'=>$aiUrl, 'api_key'=>$values['AI_STAR_API_KEY'] ?? '',
                'model'=>$values['AI_STAR_MODEL_ID'] ?? '',
                'allow_data_to_ai'=>self::flag($values, 'AI_ALLOW_DATA_TO_AI'),
                'tool_adapter'=>self::flag($values,'SIB_AI_TOOL_ADAPTER'),
                'max_rounds'=>self::boundedInt($values, 'AI_MAX_ROUNDS', 24, 1, 64)],
            'odata' => ['base_url'=>$odataUrl, 'allow_internal_http'=>$allowHttp,
                'username'=>$values['UPP_ODATA_USERNAME'] ?? '',
                'password'=>$values['UPP_ODATA_PASSWORD'] ?? '',
                'max_rows'=>self::boundedInt($values, 'UPP_MAX_ROWS', 1000, 1, 10000),
                'analytics_max_rows'=>self::boundedInt($values, 'UPP_ANALYTICS_MAX_ROWS', 50000, 1000, 99999),
                'sources'=>$sources, 'virtual_sources'=>$virtual, 'reference_catalogs'=>$referenceCatalogs,
                'project_purchase_classification'=>$classification],
        ];
    }

    public static function fromEnvText(string $text, array $profile = []): array
    {
        return self::buildEnv(self::envValues($text), $profile);
    }

    public static function fromEnvFile(string $file): array
    {
        $path = realpath($file);
        if (!$path || is_link($file) || !is_file($path) || !is_readable($path)
            || filesize($path) > 65536 || (fileperms($path) & 0027)) {
            throw new \RuntimeException('Configuration unavailable or permissions unsafe');
        }
        $text = file_get_contents($path);
        if ($text === false) { throw new \RuntimeException('Configuration unavailable'); }
        $values = self::envValues($text);
        $profile = [];
        $profileFile = $values['UPP_SOURCES_FILE'] ?? '';
        if ($profileFile !== '') {
            $sourcePath = realpath($profileFile);
            $root = realpath($values['BITRIX_DOCUMENT_ROOT'] ?? '') ?: '';
            if (!$sourcePath || is_link($profileFile) || !is_file($sourcePath) || !is_readable($sourcePath)
                || filesize($sourcePath) > 262144 || (fileperms($sourcePath) & 0027)
                || ($root !== '' && str_starts_with($sourcePath, rtrim($root, '/') . '/'))) {
                throw new \RuntimeException('Source profile unavailable or permissions unsafe');
            }
            try {
                $profile = json_decode((string)file_get_contents($sourcePath), true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) { throw new \RuntimeException('Invalid source profile'); }
            if (!is_array($profile)) { throw new \RuntimeException('Invalid source profile'); }
        }
        return self::buildEnv($values, $profile);
    }

    public static function allowed(array $cfg, int $user): bool
    {
        return $user > 0 && ($cfg['enabled'] ?? false) === true
            && in_array($user, $cfg['allowed_users'], true);
    }

    /** Supply the trusted portal origin to Bitrix's CLI file URL generator. */
    public static function portalServerVars(array $cfg): array
    {
        $url = $cfg['bitrix']['base_url'] ?? '';
        if ($url === '') { return []; }
        $parts = parse_url(self::url($url));
        $host = $parts['host'];
        $port = $parts['port'] ?? 443;
        return [
            'SERVER_NAME'=>$host,
            'HTTP_HOST'=>$port === 443 ? $host : $host.':'.$port,
            'SERVER_PORT'=>(string)$port,
            'HTTPS'=>'on',
            'REQUEST_SCHEME'=>'https',
        ];
    }

    public static function url(string $url, bool $httpsOnly = true): string
    {
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['host'], $p['scheme']) ||
            !in_array($p['scheme'], $httpsOnly ? ['https'] : ['http','https'], true) ||
            isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment']) ||
            preg_match('/[\x00-\x20\\\\]/', $url)
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new \InvalidArgumentException('Invalid configured base URL');
        }
        return rtrim($url, '/');
    }
}
