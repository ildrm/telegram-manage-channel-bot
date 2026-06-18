<?php
declare(strict_types=1);

namespace App\Support;

/**
 * SSRF-safe HTTP fetcher.
 *
 * Used for any request to a user-supplied URL (RSS feeds, web scraping).
 * It enforces http(s) only, resolves the host up front and rejects private,
 * loopback, link-local and reserved IP ranges (which blocks targets such as
 * 127.0.0.1, 169.254.169.254 cloud metadata and internal hosts), pins the
 * validated IP to defeat DNS rebinding, disables redirects, and caps the
 * response size.
 */
class SafeHttp
{
    /**
     * Fetch a URL safely. Returns the response body, or null on any failure
     * (blocked target, transport error, non-200, or oversize response).
     */
    public static function fetch(string $url, int $timeout = 30, int $maxBytes = 5000000): ?string
    {
        $pinnedIp = self::resolveSafeIp($url);
        if ($pinnedIp === null) {
            error_log("SafeHttp: blocked unsafe or unresolvable URL: {$url}");
            return null;
        }

        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme']);
        $host = $parts['host'];
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false, // redirects could point back at an internal host
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; TelegramBot/1.0)',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            // Pin the host to the IP we validated so DNS cannot be re-resolved
            // to an internal address between the check and the request.
            CURLOPT_RESOLVE => ["{$host}:{$port}:{$pinnedIp}"],
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$body, $maxBytes) {
                $body .= $chunk;
                if (strlen($body) > $maxBytes) {
                    return 0; // abort the transfer
                }
                return strlen($chunk);
            },
        ]);

        curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error) {
            error_log("SafeHttp: cURL error for {$url}: {$error}");
            return null;
        }

        return $httpCode === 200 ? $body : null;
    }

    /**
     * Validate a URL and return a public IP to pin the request to,
     * or null if the URL is unsafe or cannot be resolved to a public address.
     */
    public static function resolveSafeIp(string $url): ?string
    {
        $parts = parse_url($url);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        $ips = self::resolveIps($parts['host']);
        if (empty($ips)) {
            return null;
        }

        // Every resolved address must be public; otherwise reject the whole
        // host (a single internal answer is enough to abuse).
        $pinned = null;
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return null;
            }
            $pinned = $pinned ?? $ip;
        }

        return $pinned;
    }

    /**
     * @return string[] resolved IP addresses for a host (or the host itself if it is an IP literal)
     */
    private static function resolveIps(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if ($records) {
            foreach ($records as $r) {
                if (!empty($r['ip'])) {
                    $ips[] = $r['ip'];
                }
                if (!empty($r['ipv6'])) {
                    $ips[] = $r['ipv6'];
                }
            }
        }

        if (empty($ips)) {
            $v4 = gethostbynamel($host);
            if ($v4) {
                $ips = $v4;
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * A public, routable IP — rejects private (RFC1918/ULA) and reserved
     * ranges including loopback and link-local (169.254/16).
     */
    private static function isPublicIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }
}
