<?php
declare(strict_types=1);

namespace App\Builder;

use App\Entity\Snapshot;
use App\Entity\Source;
use App\Factory\SnapshotFactory;
use App\Formatter\ResponseHeaders;
use App\Formatter\SourceContentNormalizer;
use App\Http\CaptureHttpClient;
use App\Translation\UserRuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class SnapshotBuilder
{
    private HttpClientInterface $client;
    private SnapshotFactory $snapshotFactory;
    private SourceContentNormalizer $normalizer;
    private ResponseHeaders $responseHeaders;
    private SnapshotDeduplicator $deduplicator;

    public function __construct(
        HttpClientInterface $client,
        SnapshotFactory $snapshotFactory,
        ?SourceContentNormalizer $normalizer = null,
        ?ResponseHeaders $responseHeaders = null,
        ?SnapshotDeduplicator $deduplicator = null,
    ) {
        $this->client = $client;
        $this->snapshotFactory = $snapshotFactory;
        $this->normalizer = $normalizer ?? new SourceContentNormalizer();
        $this->responseHeaders = $responseHeaders ?? new ResponseHeaders();
        // Without a repository, a capture gets its content hash but shares nothing.
        $this->deduplicator = $deduplicator ?? new SnapshotDeduplicator(null, $this->responseHeaders);
    }

    /**
     * @param string|null $sessionCookies a Cookie header value added after the source's own cookies: the browser
     *                                    session of a scenario, see App\Scenario\SessionCookies
     */
    public function buildSnapshot(Source $source, ?string $sessionCookies = null): ?Snapshot
    {
        if (empty($source)) {
            throw new \Exception('Unable to build snapshot without any source specified');
        }
        if (!filter_var($source->getUrl(), FILTER_VALIDATE_URL)) {
            throw new UserRuntimeException('error.invalid_url', [
                'name' => (string) $source->getLabel(),
                'url' => (string) $source->getUrl(),
            ]);
        }
        $snapshot = $this->snapshotFactory->create($source);

        $method = $source->getMethod() ?? Request::METHOD_GET;
        try {
            $response = $this->client->request(
                $method,
                $source->getUrl(),
                $this->buildRequestOptions($source, $sessionCookies),
            );
            // Every answer is kept, an error status included: comparing it with
            // an earlier capture shows when an endpoint starts or stops failing.
            $rawContent = $response->getContent(false);
            $statusCode = $response->getStatusCode();
            $headers = $response->getHeaders(false);
        } catch (ExceptionInterface $exception) {
            // The internal network, refused by CaptureHttpClient, at the source's URL or after a redirect.
            if (null !== $blocked = CaptureHttpClient::blockedTarget($exception)) {
                throw new UserRuntimeException('error.private_network', [
                    'name' => (string) $source->getLabel(),
                    'host' => $blocked['host'],
                    'url' => $blocked['url'],
                ], $exception);
            }
            throw new UserRuntimeException('error.fetch_failed', [
                'name' => (string) $source->getLabel(),
                'details' => $exception->getMessage(),
            ], $exception);
        }

        // data holds the parsed content (null when unreadable), rawData the exact response.
        $snapshot
            ->setData($this->normalizer->toData($source->getType(), $rawContent))
            ->setRawData($rawContent)
            ->setStatusCode($statusCode)
            ->setResponseHeaders($this->responseHeaders->normalize($headers))
        ;

        // The same response as the capture before shares its content instead of storing it again.
        return $this->deduplicator->deduplicate($snapshot);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRequestOptions(Source $source, ?string $sessionCookies = null): array
    {
        $options = ['timeout' => -1];
        $options = array_merge($options, $this->decodeObject($source->getOptions(), 'options'));
        // A proxy would reach the host itself, out of reach of the private network check.
        if (array_key_exists('proxy', $options)) {
            throw new UserRuntimeException('error.option_forbidden', ['option' => 'proxy']);
        }

        $headers = $this->decodeObject($source->getHeaders(), 'headers');
        if ($headers !== []) {
            $options['headers'] = array_merge($options['headers'] ?? [], $headers);
        }
        // Headers may be keyed by name or given as "Name: value" lines.
        $headerNames = array_map(
            static fn (int|string $name, mixed $value): string => strtolower(trim(
                is_int($name) && is_string($value) ? strstr($value, ':', true) ?: $value : (string) $name,
            )),
            array_keys($options['headers'] ?? []),
            array_values($options['headers'] ?? []),
        );
        if (!in_array('accept', $headerNames, true)) {
            $options['headers']['Accept'] = $source->getType()->acceptHeader();
        }

        $cookies = $this->decodeObject($source->getCookies(), 'cookies');
        if ($cookies !== []) {
            $cookieHeader = implode('; ', array_map(
                static fn (string $name, mixed $value): string => sprintf('%s=%s', $name, (string) $value),
                array_keys($cookies),
                array_values($cookies),
            ));
            $options['headers']['Cookie'] = isset($options['headers']['Cookie'])
                ? $options['headers']['Cookie'].'; '.$cookieHeader
                : $cookieHeader;
        }
        if ($sessionCookies !== null && $sessionCookies !== '') {
            $options['headers']['Cookie'] = isset($options['headers']['Cookie'])
                ? $options['headers']['Cookie'].'; '.$sessionCookies
                : $sessionCookies;
        }

        $query = $this->decodeObject($source->getQuery(), 'query');
        if ($query !== []) {
            $options['query'] = $query;
        }

        if ($source->getBody() !== null && trim($source->getBody()) !== '') {
            $options['body'] = $source->getBody();
        }

        return $options;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeObject(?string $value, string $field): array
    {
        if ($value === null || trim($value) === '') {
            return [];
        }

        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new UserRuntimeException('error.option_invalid_json', ['field' => $field], $exception);
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new UserRuntimeException('error.option_not_object', ['field' => $field]);
        }

        return $decoded;
    }
}