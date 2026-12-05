<?php

namespace App\Services;

use InvalidArgumentException;

class PublicServiceEndpoint
{
    public function host(string $url): string
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if (($parts['scheme'] ?? '') !== 'https' || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || ! str_contains($host, '.') || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || (isset($parts['port']) && $parts['port'] !== 443)) {
            throw new InvalidArgumentException('请输入不含账号、查询参数或自定义端口的 HTTPS 地址。');
        }

        return $host;
    }

    public function requestOptions(string $url): array
    {
        if (! extension_loaded('curl')) {
            throw new InvalidArgumentException('服务连接需要 PHP cURL 扩展。');
        }
        $host = $this->host($url);
        $records = filter_var($host, FILTER_VALIDATE_IP)
            ? [['ip' => $host]]
            : @dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = [];
        foreach ($records ?: [] as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                throw new InvalidArgumentException('服务地址必须解析到公网 IP。');
            }
            $addresses[] = str_contains($address, ':') ? '['.$address.']' : $address;
        }
        if ($addresses === []) {
            throw new InvalidArgumentException('服务地址无法解析。');
        }

        return ['proxy' => '', 'curl' => [CURLOPT_RESOLVE => [$host.':443:'.implode(',', $addresses)]]];
    }
}
