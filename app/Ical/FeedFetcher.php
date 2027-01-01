<?php

namespace App\Ical;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Throwable;

/**
 * Downloads a calendar feed and reads at most 1 MiB of it, uncompressed.
 *
 * The URL is hostile input. Every request, the first and each redirect, must pass the
 * FeedTargetPolicy, goes to an address that was checked, and uses no proxy.
 */
class FeedFetcher
{
    public const NOT_ALLOWED = 'The feed address is not allowed.';

    private const CONNECT_TIMEOUT_SECONDS = 5;

    /** For the whole download, redirects included. */
    private const TIMEOUT_SECONDS = 20;

    private const MAX_REDIRECTS = 3;

    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    private const FAILED = 'The feed could not be downloaded.';

    private const TOO_LARGE = 'The feed is larger than 1 MiB.';

    private const TOO_MANY_REDIRECTS = 'The feed redirects too many times.';

    public function __construct(private HostResolver $resolver, private FeedTargetPolicy $policy)
    {
        //
    }

    /**
     * Whether the URL passes the checks that need no DNS lookup. A host name that passes may
     * still be refused when the feed is downloaded.
     */
    public function allows(#[\SensitiveParameter] string $url): bool
    {
        try {
            $this->literalAddress(new Uri($url));
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /**
     * @throws FeedImportException
     */
    public function fetch(#[\SensitiveParameter] string $url): string
    {
        $deadline = $this->now() + self::TIMEOUT_SECONDS * 1000;

        try {
            $uri = new Uri($url);
        } catch (Throwable) {
            throw $this->refusal(self::NOT_ALLOWED);
        }

        $redirects = 0;

        while (true) {
            $response = $this->request($uri, $deadline);
            $status = $response->status();
            $isRedirect = in_array($status, self::REDIRECT_STATUSES, true);

            if ($status !== 200 && ! $isRedirect) {
                $message = "The feed server answered with HTTP status {$status}.";

                throw $this->isTransient($status) ? $this->failure($message) : $this->refusal($message);
            }

            if (strlen($response->body()) > CalendarParser::MAX_BYTES) {
                throw $this->refusal(self::TOO_LARGE);
            }

            if (! $isRedirect) {
                return $response->body();
            }

            if ($redirects++ === self::MAX_REDIRECTS) {
                throw $this->refusal(self::TOO_MANY_REDIRECTS);
            }

            $uri = $this->redirectTarget($uri, $response);
        }
    }

    /**
     * Sends one request, following nothing.
     *
     * @param  float  $deadline  in milliseconds
     *
     * @throws FeedImportException
     */
    private function request(#[\SensitiveParameter] UriInterface $uri, float $deadline): Response
    {
        $this->secondsLeft($deadline);

        // A host name is resolved here, once, and cURL is told to use only these addresses.
        $pin = $this->literalAddress($uri) === null ? $this->checkedResolveEntry($uri) : null;

        // Looked up again, because resolving takes time.
        $secondsLeft = $this->secondsLeft($deadline);
        $status = null;
        $encoded = false;
        $tooLarge = false;

        try {
            $curl = [CURLOPT_PREREQFUNCTION => $this->checkConnectedAddress(...)];

            if ($pin !== null) {
                $curl[CURLOPT_RESOLVE] = [$pin];
            }

            $response = Http::withoutRedirecting()
                ->connectTimeout(min(self::CONNECT_TIMEOUT_SECONDS, $secondsLeft))
                ->timeout($secondsLeft)
                ->withHeaders(['Accept-Encoding' => 'identity'])
                ->withOptions([
                    // The bytes on the wire are the bytes of the body, so nothing can inflate.
                    'decode_content' => false,
                    // A proxy would resolve the host itself. This also ignores HTTP_PROXY and the like.
                    'proxy' => '',
                    'curl' => $curl,
                    // Runs before the body is read. cURL would decode a compressed transfer by itself.
                    'on_headers' => function (#[\SensitiveParameter] ResponseInterface $response) use (
                        &$status,
                        &$encoded,
                    ): void {
                        $status = $response->getStatusCode();

                        if ($this->isEncoded($response)) {
                            $encoded = true;

                            throw new RuntimeException('The response is encoded.');
                        }
                    },
                    'progress' => function (int $downloadTotal, int $downloaded) use (&$tooLarge): int {
                        if ($downloaded <= CalendarParser::MAX_BYTES) {
                            return 0;
                        }

                        $tooLarge = true;

                        return 1;
                    },
                ])
                ->get((string) $uri);

            // Read here, so that a failure while reading is caught too.
            $response->body();
        } catch (Throwable) {
            // Client messages hold the URL, so the original is dropped, not chained.
            if (! $tooLarge && ! $encoded) {
                throw $this->failure(self::FAILED);
            }

            $message = $tooLarge ? self::TOO_LARGE : self::FAILED;

            // A server that is failing or busy may answer properly later, whatever it sent this time.
            throw $status !== null && $this->isTransient($status)
                ? $this->failure($message)
                : $this->refusal($message);
        }

        return $response;
    }

    /**
     * Checks what can be checked without DNS.
     *
     * @return string|null the address when the host is one, null when it is a name to resolve
     *
     * @throws FeedImportException
     */
    private function literalAddress(#[\SensitiveParameter] UriInterface $uri): ?string
    {
        if (
            ! in_array($uri->getScheme(), ['http', 'https'], true)
            || $uri->getUserInfo() !== ''
            || ! $this->policy->allowsPort($this->port($uri))
        ) {
            throw $this->refusal(self::NOT_ALLOWED);
        }

        $host = $uri->getHost();

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $address = substr($host, 1, -1);
            $isAddress = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        } else {
            $address = $host;
            $isAddress = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;

            if (! $isAddress && $this->isHostName($host)) {
                return null;
            }
        }

        if (! $isAddress || ! $this->policy->allowsAddress($address)) {
            throw $this->refusal(self::NOT_ALLOWED);
        }

        return $address;
    }

    /**
     * An ASCII DNS name. A last label that is a number is refused, because cURL and others read
     * such hosts (`2130706433`, `127.1`, `0x7f.1`) as IPv4 addresses. A leading hyphen is refused,
     * because CURLOPT_RESOLVE reads such an entry as a removal, and cURL would resolve the name itself.
     */
    private function isHostName(#[\SensitiveParameter] string $host): bool
    {
        if (strlen($host) > 253 || preg_match('/^(?!-)[a-z0-9_-]{1,63}(\.[a-z0-9_-]{1,63})*$/D', $host) !== 1) {
            return false;
        }

        return preg_match('/(^|\.)([0-9]+|0x[^.]*)$/D', $host) !== 1;
    }

    /**
     * Resolves the host and returns the CURLOPT_RESOLVE entry for its addresses, all of which
     * must be allowed.
     *
     * @throws FeedImportException
     */
    private function checkedResolveEntry(#[\SensitiveParameter] UriInterface $uri): string
    {
        try {
            $addresses = $this->resolver->resolve($uri->getHost());
        } catch (Throwable) {
            $addresses = [];
        }

        if ($addresses === []) {
            throw $this->failure(self::FAILED);
        }

        $pinned = [];

        foreach ($addresses as $address) {
            if (! $this->policy->allowsAddress($address)) {
                throw $this->refusal(self::NOT_ALLOWED);
            }

            $pinned[] = str_contains($address, ':') ? "[{$address}]" : $address;
        }

        return $uri->getHost().':'.$this->port($uri).':'.implode(',', $pinned);
    }

    /**
     * cURL calls this once connected, before it sends the request. It is a backstop for a host
     * that cURL reads differently from the checks above. It must not throw: cURL would then send
     * the request anyway.
     */
    private function checkConnectedAddress(mixed $handle, #[\SensitiveParameter] string $address): int
    {
        try {
            return $this->policy->allowsAddress($address) === true ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT;
        } catch (Throwable) {
            return CURL_PREREQFUNC_ABORT;
        }
    }

    /**
     * @throws FeedImportException
     */
    private function redirectTarget(
        #[\SensitiveParameter] UriInterface $from,
        #[\SensitiveParameter] Response $response,
    ): UriInterface {
        $locations = $response->toPsrResponse()->getHeader('Location');

        if (count($locations) !== 1 || $locations[0] === '') {
            throw $this->refusal(self::FAILED);
        }

        try {
            $target = UriResolver::resolve($from, new Uri($locations[0]));
        } catch (Throwable) {
            throw $this->refusal(self::FAILED);
        }

        if ($from->getScheme() === 'https' && $target->getScheme() === 'http') {
            throw $this->refusal(self::NOT_ALLOWED);
        }

        return $target;
    }

    private function port(#[\SensitiveParameter] UriInterface $uri): int
    {
        // Not `?:`, which would turn port 0 into the default port.
        return $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);
    }

    /**
     * In milliseconds, from the app's clock.
     */
    private function now(): float
    {
        return (float) now()->getPreciseTimestamp(3);
    }

    /**
     * @param  float  $deadline  in milliseconds
     *
     * @throws FeedImportException when less than the shortest timeout is left, as 0 means none
     */
    private function secondsLeft(float $deadline): float
    {
        $milliseconds = $deadline - $this->now();

        if ($milliseconds < 1) {
            throw $this->failure(self::FAILED);
        }

        return $milliseconds / 1000;
    }

    private function isEncoded(#[\SensitiveParameter] ResponseInterface $response): bool
    {
        $allowed = ['Transfer-Encoding' => 'chunked', 'Content-Encoding' => 'identity'];

        foreach ($allowed as $header => $value) {
            $sent = strtolower($response->getHeaderLine($header));

            if ($sent !== '' && $sent !== $value) {
                return true;
            }
        }

        return false;
    }

    private function isTransient(int $status): bool
    {
        return $status === 408 || $status === 429 || $status >= 500;
    }

    /**
     * A failure that may pass.
     */
    private function failure(string $message): FeedImportException
    {
        return new FeedImportException($message, FeedImportException::DOWNLOAD_FAILURE);
    }

    /**
     * A failure that will not pass by itself.
     */
    private function refusal(string $message): FeedImportException
    {
        return new FeedImportException($message, FeedImportException::REFUSED_DOWNLOAD);
    }
}
