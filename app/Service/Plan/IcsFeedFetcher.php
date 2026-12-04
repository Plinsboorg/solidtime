<?php

declare(strict_types=1);

namespace App\Service\Plan;

use GuzzleHttp\Psr7\Uri;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * Downloads an iCal feed. The feed address is entered by a user, so requests to private addresses are refused.
 */
class IcsFeedFetcher
{
    /**
     * @return array{not_modified: bool, body: string|null, etag: string|null, last_modified: string|null}
     *
     * @throws IcsFetchException
     */
    public function fetch(string $url, ?string $etag = null, ?string $lastModified = null): array
    {
        $url = $this->normalizeUrl($url);
        $this->assertHostIsAllowed((string) parse_url($url, PHP_URL_HOST));

        $headers = [
            'Accept' => 'text/calendar, text/plain;q=0.8, */*;q=0.5',
            'User-Agent' => 'solidtime-plan-calendar',
        ];
        if ($etag !== null) {
            $headers['If-None-Match'] = $etag;
        }
        if ($lastModified !== null) {
            $headers['If-Modified-Since'] = $lastModified;
        }

        try {
            $response = Http::timeout((int) config('plan.ics.timeout_seconds'))
                ->connectTimeout(10)
                ->withHeaders($headers)
                ->withOptions([
                    'allow_redirects' => [
                        'max' => 3,
                        'protocols' => ['http', 'https'],
                        'on_redirect' => function (RequestInterface $request, ResponseInterface $response, UriInterface $uri): void {
                            $this->assertHostIsAllowed($uri->getHost());
                        },
                    ],
                ])
                ->get($url);
        } catch (ConnectionException) {
            throw new IcsFetchException('The calendar server could not be reached.');
        }

        if ($response->status() === 304) {
            return ['not_modified' => true, 'body' => null, 'etag' => $etag, 'last_modified' => $lastModified];
        }
        if ($response->status() === 401 || $response->status() === 403) {
            throw new IcsFetchException('The calendar server refused access (HTTP '.$response->status().'). Check that the address is the private iCal address of the calendar.');
        }
        if (! $response->successful()) {
            throw new IcsFetchException('The calendar server answered with HTTP '.$response->status().'.');
        }

        $body = $response->body();
        if (strlen($body) > (int) config('plan.ics.max_bytes')) {
            throw new IcsFetchException('The calendar feed is too large.');
        }
        if (! str_contains($body, 'BEGIN:VCALENDAR')) {
            throw new IcsFetchException('The address did not return an iCal calendar.');
        }

        return [
            'not_modified' => false,
            'body' => $body,
            'etag' => $this->limit($response->header('ETag'), 512),
            'last_modified' => $this->limit($response->header('Last-Modified'), 128),
        ];
    }

    private function limit(?string $value, int $length): ?string
    {
        if ($value === null || $value === '' || strlen($value) > $length) {
            return null;
        }

        return $value;
    }

    /**
     * @throws IcsFetchException
     */
    public function normalizeUrl(string $url): string
    {
        $url = trim($url);
        if (stripos($url, 'webcal://') === 0) {
            $url = 'https://'.substr($url, 9);
        }
        $uri = new Uri($url);
        if (! in_array($uri->getScheme(), ['http', 'https'], true) || $uri->getHost() === '') {
            throw new IcsFetchException('The calendar address must start with https://, http:// or webcal://.');
        }

        return (string) $uri;
    }

    /**
     * @throws IcsFetchException
     */
    public function assertHostIsAllowed(string $host): void
    {
        if ((bool) config('plan.ics.allow_private_hosts')) {
            return;
        }
        $host = trim($host, '[]');
        if ($host === '') {
            throw new IcsFetchException('The calendar address has no host name.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $addresses = [$host];
        } else {
            $addresses = $this->resolve($host);
            if ($addresses === []) {
                throw new IcsFetchException('The host name of the calendar address could not be resolved.');
            }
        }

        foreach ($addresses as $address) {
            if (! $this->isPublicAddress($address)) {
                throw new IcsFetchException('Calendar addresses that point to a private network are not allowed.');
            }
        }
    }

    /**
     * @return list<string>
     */
    protected function resolve(string $host): array
    {
        $addresses = [];
        $ipv4 = @gethostbynamel($host);
        if (is_array($ipv4)) {
            $addresses = $ipv4;
        }
        $records = @dns_get_record($host, DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    public function isPublicAddress(string $address): bool
    {
        // IPv4-mapped IPv6 addresses (::ffff:10.0.0.1) are checked as IPv4
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $address, $matches) === 1) {
            $address = $matches[1];
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
}
