<?php

namespace App\Ical;

use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Downloads a calendar feed. It follows no redirect and reads at most 1 MiB, uncompressed.
 *
 * It does not check where the URL points (issue #5), so only give it URLs from a trusted operator.
 */
class FeedFetcher
{
    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const TIMEOUT_SECONDS = 20;

    private const FAILED = 'The feed could not be downloaded.';

    private const TOO_LARGE = 'The feed is larger than 1 MiB.';

    /**
     * @throws FeedImportException
     */
    public function fetch(#[\SensitiveParameter] string $url): string
    {
        $tooLarge = false;

        try {
            $response = Http::withoutRedirecting()
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::TIMEOUT_SECONDS)
                ->withHeaders(['Accept-Encoding' => 'identity'])
                ->withOptions([
                    // The bytes on the wire are the bytes of the body, so nothing can inflate.
                    'decode_content' => false,
                    'on_headers' => $this->rejectEncodedResponse(...),
                    'progress' => function (int $downloadTotal, int $downloaded) use (&$tooLarge): int {
                        if ($downloaded <= CalendarParser::MAX_BYTES) {
                            return 0;
                        }

                        $tooLarge = true;

                        return 1;
                    },
                ])
                ->get($url);

            $status = $response->status();
            $body = $response->body();
        } catch (Throwable) {
            // Client messages hold the URL, so the original is dropped, not chained.
            throw $this->failure($tooLarge ? self::TOO_LARGE : self::FAILED);
        }

        if ($status !== 200) {
            throw $this->failure("The feed server answered with HTTP status {$status}.");
        }

        if (strlen($body) > CalendarParser::MAX_BYTES) {
            throw $this->failure(self::TOO_LARGE);
        }

        return $body;
    }

    /**
     * Runs before the body is read. cURL would decode a compressed transfer by itself.
     */
    private function rejectEncodedResponse(ResponseInterface $response): void
    {
        $allowed = ['Transfer-Encoding' => 'chunked', 'Content-Encoding' => 'identity'];

        foreach ($allowed as $header => $value) {
            $sent = strtolower($response->getHeaderLine($header));

            if ($sent !== '' && $sent !== $value) {
                throw new RuntimeException('The response is encoded.');
            }
        }
    }

    private function failure(string $message): FeedImportException
    {
        return new FeedImportException($message, FeedImportException::DOWNLOAD_FAILURE);
    }
}
