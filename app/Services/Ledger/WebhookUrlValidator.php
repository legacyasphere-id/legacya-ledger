<?php

namespace App\Services\Ledger;

use App\Exceptions\DomainValidationException;

class WebhookUrlValidator
{
    /**
     * Validates an outbound webhook URL against SSRF vectors (private, loopback, link-local, and cloud metadata IPs).
     */
    public function assertSafeUrl(string $rawUrl): string
    {
        $url = trim($rawUrl);
        if ($url === '' || strlen($url) > 500) {
            throw new DomainValidationException('Webhook target_url wajib diisi dan maksimal 500 karakter.', [
                'target_url' => ['URL target webhook tidak valid.'],
            ]);
        }

        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new DomainValidationException('Format target_url webhook tidak valid.', [
                'target_url' => ['Gunakan URL HTTP/HTTPS lengkap dengan nama host.'],
            ]);
        }

        if (! empty($parts['user']) || ! empty($parts['pass'])) {
            throw new DomainValidationException('Webhook target_url tidak boleh menyertakan kredensial user/password.', [
                'target_url' => ['Embedded credentials pada URL ditolak.'],
            ]);
        }

        $scheme = strtolower((string) $parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new DomainValidationException('Skema URL webhook hanya mengizinkan http atau https.', [
                'target_url' => ['Skema URL tidak diizinkan.'],
            ]);
        }

        if (app()->isProduction() && $scheme !== 'https') {
            throw new DomainValidationException('Environment production mewajibkan HTTPS untuk target_url webhook.', [
                'target_url' => ['Gunakan https:// pada environment production.'],
            ]);
        }

        $host = strtolower(trim((string) $parts['host'], '[]'));

        // Unconditionally block cloud instance metadata hosts & IPs in all environments
        $metadataHosts = [
            '169.254.169.254',
            '100.100.100.200',
            'fd00:ec2::254',
            'metadata.google.internal',
            'metadata',
            'instance-data',
        ];
        if (in_array($host, $metadataHosts, true) || str_starts_with($host, '169.254.')) {
            throw new DomainValidationException('Target URL mengarah ke alamat cloud metadata terlarang (SSRF guard).', [
                'target_url' => ['Alamat metadata cloud ditolak.'],
            ]);
        }

        // Block integer/hex/octal obfuscated IPv4 literals (e.g. 2130706433 or 0x7f000001 or 0177.0.0.1)
        if (
            preg_match('/^(0x[0-9a-f]+|\d+)$/i', $host) === 1
            || preg_match('/^0\d+\./', $host) === 1
        ) {
            throw new DomainValidationException('Format IP literal terobfuskasi tidak diizinkan pada target_url.', [
                'target_url' => ['Gunakan domain publik standar atau IPv4 desimal publik.'],
            ]);
        }

        $allowPrivate = ! app()->isProduction() && (bool) config('ledger.stream.allow_private_webhooks', false);

        if (
            $host === 'localhost'
            || $host === '0.0.0.0'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
        ) {
            if (! $allowPrivate) {
                throw new DomainValidationException('Target URL loopback atau internal host ditolak oleh SSRF guard.', [
                    'target_url' => ['Host lokal/internal tidak diizinkan tanpa izin eksplisit non-production.'],
                ]);
            }

            return $url;
        }

        $normalizedIp = $this->normalizeIpLiteral($host);
        if ($normalizedIp !== null) {
            $this->assertAllowedIp($normalizedIp, $allowPrivate);

            return $url;
        }

        // Domain hostname: skip live DNS lookup during PHPUnit/Pest fakes unless running in production
        if (app()->runningUnitTests()) {
            return $url;
        }

        $resolvedIps = @gethostbynamel($host);
        if (is_array($resolvedIps) && $resolvedIps !== []) {
            foreach ($resolvedIps as $ip) {
                $this->assertAllowedIp($ip, $allowPrivate);
            }
        } elseif (app()->isProduction()) {
            throw new DomainValidationException('Host webhook tidak dapat diresolusi ke alamat IP publik yang valid.', [
                'target_url' => ['Resolusi DNS gagal untuk host target.'],
            ]);
        }

        return $url;
    }

    private function normalizeIpLiteral(string $host): ?string
    {
        if (str_starts_with($host, '::ffff:')) {
            $mappedV4 = substr($host, 7);
            if (filter_var($mappedV4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $mappedV4;
            }
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host;
        }

        return null;
    }

    private function assertAllowedIp(string $ip, bool $allowPrivate): void
    {
        // Always block link-local / metadata 169.254.0.0/16 and AWS IPv6 metadata
        if (str_starts_with($ip, '169.254.') || strtolower($ip) === 'fd00:ec2::254') {
            throw new DomainValidationException('Alamat IP link-local / metadata ditolak oleh SSRF guard.', [
                'target_url' => ['Alamat IP link-local atau metadata ditolak.'],
            ]);
        }

        if ($allowPrivate) {
            return;
        }

        $isPublic = filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false;

        if (! $isPublic) {
            throw new DomainValidationException('Alamat IP privat, loopback, atau reserved ditolak oleh SSRF guard.', [
                'target_url' => ['Alamat IP privat atau loopback tidak diizinkan.'],
            ]);
        }
    }
}
