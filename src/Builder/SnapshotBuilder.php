<?php
declare(strict_types=1);

namespace App\Builder;

use App\Entity\Environment;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Environment\EnvironmentResolver;
use App\Environment\SourceRequest;
use App\Factory\SnapshotFactory;
use App\Formatter\ResponseHeaders;
use App\Formatter\SourceContentNormalizer;
use App\Http\BlockedUrlException;
use App\Http\CaptureHttpClient;
use App\Http\UrlBlocklist;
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
    private EnvironmentResolver $environments;

    public function __construct(
        HttpClientInterface $client,
        SnapshotFactory $snapshotFactory,
        ?SourceContentNormalizer $normalizer = null,
        ?ResponseHeaders $responseHeaders = null,
        ?SnapshotDeduplicator $deduplicator = null,
        ?EnvironmentResolver $environments = null,
        private readonly UrlBlocklist $blocklist = new UrlBlocklist(),
    ) {
        $this->environments = $environments ?? new EnvironmentResolver();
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
     * @param Environment|null $environment the environment of the source's collection whose variables
     *                                      the request uses; null for the collection's default one
     * @param array<string, string> $handed values handed on by the previous steps of a scenario, by variable
     */
    public function buildSnapshot(Source $source, ?string $sessionCookies = null, ?Environment $environment = null, array $handed = []): ?Snapshot
    {
        if (empty($source)) {
            throw new \Exception('Unable to build snapshot without any source specified');
        }
        $request = $this->environments->request($source, $environment, $handed);
        if (!filter_var($request->url, FILTER_VALIDATE_URL)) {
            throw new UserRuntimeException('error.invalid_url', [
                'name' => (string) $source->getLabel(),
                // As written: the substituted URL may hold a secret.
                'url' => (string) $source->getUrl(),
            ]);
        }
        $snapshot = $this->snapshotFactory->create($source)->setEnvironment($request->environment);

        $method = $request->method ?: Request::METHOD_GET;
        $started = hrtime(true);
        try {
            $response = $this->client->request(
                $method,
                $request->url,
                $this->buildRequestOptions($source, $request, $sessionCookies),
            );
            // Every answer is kept, an error status included: comparing it with
            // an earlier capture shows when an endpoint starts or stops failing.
            $rawContent = $response->getContent(false);
            $statusCode = $response->getStatusCode();
            $headers = $response->getHeaders(false);
            // From the request to the last byte, as the client measured it, else as measured here.
            $total = $response->getInfo('total_time');
            $durationMs = (int) round(is_float($total) || is_int($total) ? $total * 1000 : (hrtime(true) - $started) / 1e6);
        } catch (ExceptionInterface $exception) {
            // An address forbidden by a rule, the source's or one it redirects to.
            if (null !== $forbidden = BlockedUrlException::in($exception)) {
                throw UrlBlocklist::refusal($forbidden->rule, (string) $source->getLabel());
            }
            // The internal network, refused by CaptureHttpClient, at the source's URL or after a redirect.
            if (null !== $blocked = CaptureHttpClient::blockedTarget($exception)) {
                throw new UserRuntimeException('error.private_network', [
                    'name' => (string) $source->getLabel(),
                    'host' => $blocked['host'],
                    'url' => EnvironmentResolver::mask($blocked['url'], $request->environment, $request->handed),
                ], $exception);
            }
            throw new UserRuntimeException('error.fetch_failed', [
                'name' => (string) $source->getLabel(),
                // The client's message may quote the URL, and with it a secret.
                'details' => EnvironmentResolver::mask($exception->getMessage(), $request->environment, $request->handed),
            ], $exception);
        }

        // data holds the parsed content (null when unreadable), rawData the exact response.
        $snapshot
            ->setData($this->normalizer->toData($source->getType(), $rawContent))
            ->setRawData($rawContent)
            ->setStatusCode($statusCode)
            ->setResponseHeaders($this->responseHeaders->normalize($headers))
            ->setDurationMs(max(0, $durationMs))
            ->setSize(strlen($rawContent))
        ;

        // The same response as the capture before shares its content instead of storing it again.
        return $this->deduplicator->deduplicate($snapshot);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRequestOptions(Source $source, SourceRequest $request, ?string $sessionCookies = null): array
    {
        $options = ['timeout' => -1];
        $options = array_merge($options, $this->decodeObject($request->options, 'options'));
        // A proxy would reach the host itself, out of reach of the private network check.
        if (array_key_exists('proxy', $options)) {
            throw new UserRuntimeException('error.option_forbidden', ['option' => 'proxy']);
        }
        // The network exceptions of the collection's organization, never the source's own options.
        $options['extra'] = (is_array($options['extra'] ?? null) ? $options['extra'] : []);
        $options['extra'][CaptureHttpClient::EXCEPTIONS] = $source->getSourceGroup()?->getOrganization()?->getNetworkExceptions() ?? [];
        $options['extra'][CaptureHttpClient::BLOCKED_URLS] = $this->blocklist->rulesFor($source->getSourceGroup());

        $headers = $this->decodeObject($request->headers, 'headers');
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

        $cookies = $this->decodeObject($request->cookies, 'cookies');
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

        $query = $this->decodeObject($request->query, 'query');
        if ($query !== []) {
            $options['query'] = $query;
        }

        if ($request->body !== null && trim($request->body) !== '') {
            $options['body'] = $request->body;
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