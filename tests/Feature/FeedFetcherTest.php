<?php

namespace Tests\Feature;

use App\Ical\CalendarParser;
use App\Ical\FeedFetcher;
use App\Ical\FeedImportException;
use App\Ical\HostResolver;
use Closure;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\FakeHostResolver;
use Tests\TestCase;

class FeedFetcherTest extends TestCase
{
    private const URL = 'https://calendar.example.test/feed.ics';

    private const PUBLIC_IPV4 = '93.184.215.14';

    private const PUBLIC_IPV6 = '2606:4700:4700::1111';

    private const FAILED = 'The feed could not be downloaded.';

    private const TOO_LARGE = 'The feed is larger than 1 MiB.';

    /** @var list<array{url: string, options: array<string, mixed>}> */
    private array $sent = [];

    private FakeHostResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
        Http::preventStrayRequests();
        $this->resolver = app(HostResolver::class);
    }

    #[DataProvider('nonPublicAddresses')]
    public function test_refuses_a_non_public_address_in_the_url(string $address): void
    {
        $this->serve([]);
        $host = str_contains($address, ':') ? "[{$address}]" : $address;

        $this->assertFetchFails("https://{$host}/feed.ics", FeedFetcher::NOT_ALLOWED);

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->resolver->asked);
    }

    #[DataProvider('nonPublicAddresses')]
    public function test_refuses_a_name_that_resolves_to_a_non_public_address(string $address): void
    {
        $this->serve([]);
        $this->resolver->hosts['calendar.example.test'] = [$address];

        $this->assertFetchFails(self::URL, FeedFetcher::NOT_ALLOWED);

        $this->assertSame([], $this->sent);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonPublicAddresses(): array
    {
        return self::named([
            '0.0.0.0',
            '10.0.0.1',
            '100.64.0.1',
            '100.127.255.254',
            '127.0.0.1',
            '169.254.169.254',
            '172.16.0.1',
            '172.31.255.254',
            '192.0.0.1',
            '192.0.2.1',
            '192.88.99.1',
            '192.168.1.1',
            '198.18.0.1',
            '198.51.100.1',
            '203.0.113.1',
            '224.0.0.1',
            '240.0.0.1',
            '255.255.255.255',
            '168.63.129.16',
            '::',
            '::1',
            '::10.0.0.1',
            '::ffff:10.0.0.1',
            '::ffff:93.184.215.14',
            '64:ff9b::5db8:d70e',
            '64:ff9b:1::1',
            '100::1',
            '2001::1',
            '2001:20::1',
            '2001:db8::1',
            '2002:5db8:d70e::1',
            '3fff::1',
            '4000::1',
            '5f00::1',
            'fc00::1',
            'fd00:ec2::254',
            'fe80::1',
            'fec0::1',
            'ff02::1',
        ]);
    }

    #[DataProvider('publicAddresses')]
    public function test_downloads_from_a_public_address(string $address): void
    {
        $host = str_contains($address, ':') ? "[{$address}]" : $address;
        $this->resolver->hosts['calendar.example.test'] = [$address];
        $this->serve([
            "https://{$host}/feed.ics" => Http::response('literal'),
            self::URL => Http::response('named'),
        ]);

        $this->assertSame('literal', $this->fetch("https://{$host}/feed.ics"));
        $this->assertSame('named', $this->fetch(self::URL));

        $this->assertArrayNotHasKey(CURLOPT_RESOLVE, $this->sent[0]['options']['curl']);
        $this->assertSame(['calendar.example.test'], $this->resolver->asked);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function publicAddresses(): array
    {
        return self::named([
            '1.1.1.1',
            self::PUBLIC_IPV4,
            '100.128.0.1',
            '172.32.0.1',
            '2001:4860:4860::8888',
            self::PUBLIC_IPV6,
        ]);
    }

    #[DataProvider('mixedRecords')]
    public function test_refuses_a_name_with_any_non_public_record(string $public, string $private): void
    {
        $this->serve([]);
        $this->resolver->hosts['calendar.example.test'] = [$public, $private];

        $this->assertFetchFails(self::URL, FeedFetcher::NOT_ALLOWED);

        $this->assertSame([], $this->sent);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function mixedRecords(): array
    {
        return [
            'two IPv4' => [self::PUBLIC_IPV4, '10.0.0.1'],
            'private AAAA' => [self::PUBLIC_IPV4, 'fd00::1'],
            'private A' => [self::PUBLIC_IPV6, '127.0.0.1'],
        ];
    }

    #[DataProvider('serviceNames')]
    public function test_refuses_a_docker_service_directly_and_after_a_redirect(string $name): void
    {
        $this->resolver->hosts[$name] = ['172.18.0.3'];
        $this->serve([self::URL => Http::response('', 302, ['Location' => "https://{$name}/feed.ics"])]);

        $this->assertFetchFails("http://{$name}/x", FeedFetcher::NOT_ALLOWED);
        $this->assertSame([], $this->sent);

        $this->assertFetchFails(self::URL, FeedFetcher::NOT_ALLOWED);
        $this->assertSame([self::URL], array_column($this->sent, 'url'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function serviceNames(): array
    {
        return self::named(['mysql', 'redis']);
    }

    #[DataProvider('unreadableHosts')]
    public function test_refuses_an_unreadable_host_without_resolving_it(string $url): void
    {
        $this->serve([]);

        $this->assertFetchFails($url, FeedFetcher::NOT_ALLOWED);

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->resolver->asked);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unreadableHosts(): array
    {
        return self::named([
            'http://2130706433/',
            'http://0x7f000001/',
            'http://0x7f.1/',
            'http://0177.0.0.1/',
            'http://127.1/',
            'http://%31%32%37.0.0.1/',
            'http://calendar%2eexample.test/',
            "http://calend\u{00E4}r.example.test/",
            "http://\u{FF11}\u{FF12}\u{FF17}.0.0.1/",
            'http://calendar.example.test./',
            'http://127.0.0.1./',
            'http://[fe80::1%25eth0]/',
            'http://[v1.fe80]/',
            'http://calendar..example.test/',
            'http://calendar.example.123/',
            'http://calendar.example.0x1f/',
            'http://'.str_repeat('a', 64).'.test/',
            'http://'.str_repeat('a.', 127).'test/',
        ]);
    }

    #[DataProvider('refusedTargets')]
    public function test_refuses_a_scheme_login_or_port_in_the_url(string $url): void
    {
        $this->serve([]);

        $this->assertFetchFails($url, FeedFetcher::NOT_ALLOWED);

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->resolver->asked);
    }

    #[DataProvider('refusedTargets')]
    public function test_refuses_a_scheme_login_or_port_in_a_redirect(string $url): void
    {
        $start = 'http://calendar.example.test/start';
        $this->serve([$start => Http::response('', 302, ['Location' => $url])]);

        $this->assertFetchFails($start, FeedFetcher::NOT_ALLOWED);

        $this->assertSame([$start], array_column($this->sent, 'url'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedTargets(): array
    {
        return self::named([
            'http://-a.example.test/',
            'ftp://calendar.example.test/feed.ics',
            'file:///etc/passwd',
            'gopher://calendar.example.test/',
            'https://user:password@calendar.example.test/feed.ics',
            'https://user@calendar.example.test/feed.ics',
            'http://:@calendar.example.test/',
            'http://calendar.example.test:0/',
            'http://calendar.example.test:22/',
            'https://calendar.example.test:8443/',
            'http://calendar.example.test:6379/',
        ]);
    }

    public function test_refuses_a_redirect_from_https_to_http(): void
    {
        $this->serve([self::URL => Http::response('', 302, ['Location' => 'http://calendar.example.test/feed.ics'])]);

        $this->assertFetchFails(self::URL, FeedFetcher::NOT_ALLOWED);

        $this->assertCount(1, $this->sent);
    }

    public function test_pins_the_checked_addresses_and_uses_no_proxy(): void
    {
        $this->resolver->hosts['calendar.example.test'] = [self::PUBLIC_IPV4, self::PUBLIC_IPV6];
        $this->serve([self::URL => Http::response('body')]);

        $this->fetch(self::URL);

        $options = $this->sent[0]['options'];
        $this->assertSame(
            ['calendar.example.test:443:'.self::PUBLIC_IPV4.',['.self::PUBLIC_IPV6.']'],
            $options['curl'][CURLOPT_RESOLVE],
        );
        $this->assertArrayHasKey(CURLOPT_PREREQFUNCTION, $options['curl']);
        $this->assertSame('', $options['proxy']);
        $this->assertSame(['calendar.example.test'], $this->resolver->asked);
    }

    public function test_pins_the_host_and_port_of_each_redirect(): void
    {
        $this->resolver->hosts['other.example.test'] = ['1.1.1.1'];
        $this->resolver->hosts['third.example.test'] = ['8.8.8.8'];
        $this->serve([
            'http://calendar.example.test/a' => Http::response(
                '',
                302,
                ['Location' => 'https://Other.Example.Test/b'],
            ),
            'https://other.example.test/b' => Http::response(
                '',
                302,
                ['Location' => 'https://third.example.test:80/c'],
            ),
            'https://third.example.test:80/c' => Http::response('body'),
        ]);

        $this->assertSame('body', $this->fetch('http://calendar.example.test/a'));

        $this->assertSame(
            [
                ['calendar.example.test:80:'.self::PUBLIC_IPV4],
                ['other.example.test:443:1.1.1.1'],
                ['third.example.test:80:8.8.8.8'],
            ],
            array_map(fn (array $sent): array => $sent['options']['curl'][CURLOPT_RESOLVE], $this->sent),
        );
        $this->assertSame(
            ['calendar.example.test', 'other.example.test', 'third.example.test'],
            $this->resolver->asked,
        );
    }

    public function test_a_second_answer_from_dns_cannot_change_the_connection(): void
    {
        $this->resolver->onResolve = function (): void {
            $this->resolver->hosts['calendar.example.test'] =
                [count($this->resolver->asked) === 1 ? self::PUBLIC_IPV4 : '127.0.0.1'];
        };
        $this->serve([self::URL => Http::response('body')]);

        $this->fetch(self::URL);

        $this->assertCount(1, $this->resolver->asked);
        $this->assertSame(
            ['calendar.example.test:443:'.self::PUBLIC_IPV4],
            $this->sent[0]['options']['curl'][CURLOPT_RESOLVE],
        );
    }

    #[DataProvider('redirectStatuses')]
    public function test_follows_three_redirects_with_relative_locations(int $status): void
    {
        $this->serve([
            self::URL => Http::response('', $status, ['Location' => '/one']),
            'https://calendar.example.test/one' => Http::response('', $status, ['Location' => 'two/a']),
            'https://calendar.example.test/two/a' => Http::response('', $status, ['Location' => '../three?k=v']),
            'https://calendar.example.test/three?k=v' => Http::response('body'),
        ]);

        $this->assertSame('body', $this->fetch(self::URL));

        $this->assertCount(4, $this->sent);
        $this->assertCount(4, $this->resolver->asked);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function redirectStatuses(): array
    {
        return ['301' => [301], '302' => [302], '303' => [303], '307' => [307], '308' => [308]];
    }

    public function test_refuses_a_fourth_redirect(): void
    {
        $this->serve([self::URL => Http::response('', 302, ['Location' => self::URL])]);

        $this->assertFetchFails(self::URL, 'The feed redirects too many times.');

        $this->assertCount(4, $this->sent);
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     */
    #[DataProvider('unusableLocations')]
    public function test_fails_on_a_redirect_without_one_readable_location(array $headers): void
    {
        $this->serve([self::URL => Http::response('', 302, $headers)]);

        $this->assertFetchFails(self::URL, self::FAILED);

        $this->assertCount(1, $this->sent);
    }

    /**
     * @return array<string, array{array<string, string|list<string>>}>
     */
    public static function unusableLocations(): array
    {
        return [
            'none' => [[]],
            'empty' => [['Location' => '']],
            'two' => [['Location' => ['/one', '/two']]],
            'unparseable' => [['Location' => 'https://[']],
        ];
    }

    public function test_the_second_hop_gets_the_address_check(): void
    {
        $this->resolver->hosts['internal.example.test'] = ['10.0.0.1'];
        $this->serve([
            self::URL => Http::response('', 302, ['Location' => 'https://internal.example.test/']),
        ]);

        $this->assertFetchFails(self::URL, FeedFetcher::NOT_ALLOWED);

        $this->assertSame([self::URL], array_column($this->sent, 'url'));
    }

    public function test_a_redirect_response_gets_the_size_limit(): void
    {
        $body = str_repeat('a', CalendarParser::MAX_BYTES + 1);
        $this->serve([self::URL => Http::response($body, 302, ['Location' => '/next'])]);

        $this->assertFetchFails(self::URL, self::TOO_LARGE);

        $this->assertCount(1, $this->sent);
    }

    public function test_the_second_hop_gets_the_size_limit(): void
    {
        $this->serve([
            self::URL => Http::response('', 302, ['Location' => '/large']),
            'https://calendar.example.test/large' => Http::response(str_repeat('a', CalendarParser::MAX_BYTES + 1)),
        ]);

        $this->assertFetchFails(self::URL, self::TOO_LARGE);
    }

    public function test_the_second_hop_stops_the_download_past_the_size_limit(): void
    {
        $this->serve([
            self::URL => Http::response('', 302, ['Location' => '/large']),
            'https://calendar.example.test/large' => function (Request $request, array $options) {
                $this->assertSame(1, $options['progress'](0, CalendarParser::MAX_BYTES + 1, 0, 0));

                return Http::failedConnection()($request);
            },
        ]);

        $this->assertFetchFails(self::URL, self::TOO_LARGE);
    }

    public function test_the_second_hop_refuses_an_encoded_response(): void
    {
        $this->serve([
            self::URL => Http::response('', 302, ['Location' => '/encoded']),
            'https://calendar.example.test/encoded' => function (Request $request, array $options) {
                $options['on_headers'](new Response(200, ['Content-Encoding' => 'gzip']));

                return Http::response('body');
            },
        ]);

        $this->assertFetchFails(self::URL, self::FAILED);
    }

    #[DataProvider('timeSpentOnTheFirstHop')]
    public function test_the_deadline_covers_the_redirect_chain(int $spent, float $timeout, int|float $connect): void
    {
        $this->serve([
            self::URL => function () use ($spent) {
                $this->travel($spent)->seconds();

                return Http::response('', 302, ['Location' => '/next']);
            },
            'https://calendar.example.test/next' => Http::response('body'),
        ]);

        $this->fetch(self::URL);

        $this->assertSame(20.0, $this->sent[0]['options']['timeout']);
        $this->assertSame(5, $this->sent[0]['options']['connect_timeout']);
        $this->assertSame($timeout, $this->sent[1]['options']['timeout']);
        $this->assertSame($connect, $this->sent[1]['options']['connect_timeout']);
    }

    /**
     * @return array<string, array{int, float, int|float}>
     */
    public static function timeSpentOnTheFirstHop(): array
    {
        return [
            'some' => [8, 12.0, 5],
            'most' => [17, 3.0, 3.0],
        ];
    }

    public function test_sends_and_resolves_nothing_once_the_deadline_has_passed(): void
    {
        $this->serve([
            self::URL => function () {
                $this->travel(20)->seconds();

                return Http::response('', 302, ['Location' => '/next']);
            },
        ]);

        $this->assertFetchFails(self::URL, self::FAILED, FeedImportException::DOWNLOAD_FAILURE);

        $this->assertCount(1, $this->sent);
        $this->assertCount(1, $this->resolver->asked);
    }

    public function test_time_spent_resolving_reduces_the_timeout(): void
    {
        $this->resolver->onResolve = fn () => $this->travel(16)->seconds();
        $this->serve([self::URL => Http::response('body')]);

        $this->fetch(self::URL);

        $this->assertSame(4.0, $this->sent[0]['options']['timeout']);
        $this->assertSame(4.0, $this->sent[0]['options']['connect_timeout']);
    }

    public function test_sends_nothing_when_resolving_passes_the_deadline(): void
    {
        $this->resolver->onResolve = fn () => $this->travel(20)->seconds();
        $this->serve([]);

        $this->assertFetchFails(self::URL, self::FAILED, FeedImportException::DOWNLOAD_FAILURE);

        $this->assertSame([], $this->sent);
    }

    #[DataProvider('failedLookups')]
    public function test_a_failed_lookup_is_a_download_failure(Closure $onResolve): void
    {
        $this->resolver->hosts = [];
        $this->resolver->onResolve = $onResolve;
        $this->serve([]);

        $this->assertFetchFails(self::URL, self::FAILED, FeedImportException::DOWNLOAD_FAILURE);

        $this->assertSame([], $this->sent);
    }

    /**
     * @return array<string, array{Closure}>
     */
    public static function failedLookups(): array
    {
        return [
            'no records' => [fn () => null],
            'error' => [fn (string $host) => throw new RuntimeException("Lookup of {$host} failed.")],
        ];
    }

    /**
     * @param  Closure(): mixed  $response
     */
    #[DataProvider('failuresByRetry')]
    public function test_tells_a_failure_that_may_pass_from_one_that_will_not(Closure $response, bool $retryable): void
    {
        $this->serve([self::URL => $response]);

        try {
            $this->fetch(self::URL);
            $this->fail('The download succeeded.');
        } catch (FeedImportException $exception) {
            $this->assertSame($retryable, $exception->isRetryable());
        }
    }

    /**
     * @return array<string, array{Closure, bool}>
     */
    public static function failuresByRetry(): array
    {
        $status = fn (int $code): Closure => fn () => Http::response('', $code);
        $encoded = fn (int $code): Closure => function (Request $request, array $options) use ($code) {
            $options['on_headers'](new Response($code, ['Content-Encoding' => 'gzip']));

            return Http::response('body', $code);
        };
        $large = fn (int $code): Closure => fn () => Http::response(
            str_repeat('a', CalendarParser::MAX_BYTES + 1),
            $code,
        );
        $aborted = fn (int $code): Closure => function (Request $request, array $options) use ($code) {
            $options['on_headers'](new Response($code));
            $options['progress'](0, CalendarParser::MAX_BYTES + 1, 0, 0);

            return Http::failedConnection()($request);
        };

        return [
            'connection or TLS error' => [fn (Request $request) => Http::failedConnection()($request), true],
            'status 408' => [$status(408), true],
            'status 429' => [$status(429), true],
            'status 500' => [$status(500), true],
            'status 503' => [$status(503), true],
            'status 599' => [$status(599), true],
            'status 204' => [$status(204), false],
            'status 400' => [$status(400), false],
            'status 404' => [$status(404), false],
            'status 410' => [$status(410), false],
            'encoded 200' => [$encoded(200), false],
            'encoded 404' => [$encoded(404), false],
            'encoded 429' => [$encoded(429), true],
            'encoded 503' => [$encoded(503), true],
            'large 200' => [$large(200), false],
            'large 500' => [$large(500), true],
            'aborted large 200' => [$aborted(200), false],
            'aborted large 502' => [$aborted(502), true],
        ];
    }

    #[DataProvider('failuresHoldingAnAddress')]
    public function test_no_failure_holds_the_url_host_or_address(string $case, string $message): void
    {
        $url = 'https://host-marker.example.test/url-marker.ics';
        $private = '10.99.88.77';
        $public = '93.99.88.77';
        $this->resolver->hosts['host-marker.example.test'] = [$case === 'private' ? $private : $public];
        $this->serve([$url => match ($case) {
            'private', 'lookup' => Http::response(''),
            'connection' => Http::failedConnection("Could not connect to {$url} at {$public}"),
            'loop' => Http::response('', 302, ['Location' => $url]),
            'location' => Http::response('', 302, ['Location' => "https://host-marker:{$public}@["]),
            'refused location' => Http::response('', 302, ['Location' => "http://{$private}/url-marker"]),
            'status' => Http::response('', 500),
        }]);

        if ($case === 'lookup') {
            $this->resolver->onResolve = fn (string $host) => throw new RuntimeException($host);
        }

        $logged = [];
        Event::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message;
        });
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        $maxLength = ini_set('zend.exception_string_param_max_len', '1000000');

        try {
            app(FeedFetcher::class)->fetch($url);
            $this->fail('The download succeeded.');
        } catch (FeedImportException $exception) {
            $arguments = '';

            foreach ($exception->getTrace() as $frame) {
                // Only the app's frames: the test's own hold the test case.
                if (str_starts_with($frame['class'] ?? '', 'App\\')) {
                    $arguments .= print_r($frame['args'] ?? [], true);
                }
            }

            $everything = $exception.$arguments.implode("\n", $logged);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
            ini_set('zend.exception_string_param_max_len', (string) $maxLength);
        }

        $this->assertSame($message, $exception->getMessage());
        $this->assertNull($exception->getPrevious());
        $this->assertStringContainsString('SensitiveParameterValue', $everything);

        foreach (['url-marker', 'host-marker', $private, $public] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function failuresHoldingAnAddress(): array
    {
        return [
            'refused address' => ['private', FeedFetcher::NOT_ALLOWED],
            'failed lookup' => ['lookup', self::FAILED],
            'connection error' => ['connection', self::FAILED],
            'redirect loop' => ['loop', 'The feed redirects too many times.'],
            'unreadable location' => ['location', self::FAILED],
            'refused location' => ['refused location', FeedFetcher::NOT_ALLOWED],
            'status' => ['status', 'The feed server answered with HTTP status 500.'],
        ];
    }

    /**
     * Fakes the given URLs and records the options of every request.
     *
     * @param  array<string, mixed>  $responses
     */
    private function serve(array $responses): void
    {
        Http::globalMiddleware(fn (callable $handler): Closure => function ($request, array $options) use ($handler) {
            $this->sent[] = ['url' => (string) $request->getUri(), 'options' => $options];

            return $handler($request, $options);
        });

        if ($responses !== []) {
            Http::fake($responses);
        }
    }

    private function fetch(string $url): string
    {
        return app(FeedFetcher::class)->fetch($url);
    }

    private function assertFetchFails(
        string $url,
        string $message,
        int $code = FeedImportException::REFUSED_DOWNLOAD,
    ): void {
        try {
            $this->fetch($url);
            $this->fail('The download succeeded.');
        } catch (FeedImportException $exception) {
            $this->assertSame($message, $exception->getMessage());
            $this->assertSame($code, $exception->getCode());
            $this->assertNull($exception->getPrevious());
        }
    }

    /**
     * @param  list<string>  $values
     * @return array<string, array{string}>
     */
    private static function named(array $values): array
    {
        return array_combine($values, array_map(fn (string $value): array => [$value], $values));
    }
}
