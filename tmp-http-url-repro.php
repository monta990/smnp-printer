<?php
function app_glpi_parse_base_url(string $url): ?array
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 500) {
        return null;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
        || !in_array(strtolower((string) $parts['scheme']), ['https', 'http'], true)
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
        return null;
    }

    // Preserve the URL authority exactly as parsed instead of reconstructing it.
    // This supports private IPv4/IPv6 addresses, ports and internal path prefixes.
    $scheme = strtolower((string) $parts['scheme']);
    $host = (string) $parts['host'];
    if ($host === '' || preg_match('/[\\x00-\\x20\\x7f]/', $host) === 1) {
        return null;
    }
    $authorityHost = str_contains($host, ':') ? '[' . trim($host, '[]') . ']' : strtolower($host);
    $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
    return [
        'origin' => $scheme . '://' . $authorityHost . $port,
        'path' => rtrim((string) ($parts['path'] ?? ''), '/'),
    ];
}


function app_validate_glpi_legacy_base_url(string $url): ?string { $parts=app_glpi_parse_base_url($url); if($parts===null)return null; $path=$parts['path']; if(preg_match('~(/api\\.php/v1)(?:/.*)?$~i',$path,$m)===1){$path=$m[1];} elseif(preg_match('~(/apirest\\.php)(?:/.*)?$~i',$path,$m)===1){} else {$path=preg_replace('~/api\\.php/v3(?:\\.0)?(?:/.*)?$~i','/api.php',$path)??$path;$path=preg_replace('~/api\\.php/token$~i','/api.php',$path)??$path;if($path===''){$path='/api.php';}elseif(!str_ends_with(strtolower($path),'/api.php')){$path.='/api.php';}$path.='/v1';} return $parts['origin'].$path; }
var_export(parse_url('http://10.10.20.15/glpi/api.php/v1')); echo PHP_EOL; var_dump(app_glpi_parse_base_url('http://10.10.20.15/glpi/api.php/v1')); var_dump(app_validate_glpi_legacy_base_url('http://10.10.20.15/glpi/api.php/v1'));
