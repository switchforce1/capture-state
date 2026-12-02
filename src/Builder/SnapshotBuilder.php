<?php
declare(strict_types=1);

namespace App\Builder;

use App\Entity\Snapshot;
use App\Entity\Source;
use App\Factory\SnapshotFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class SnapshotBuilder
{
    private HttpClientInterface $client;
    private SnapshotFactory $snapshotFactory;

    public function __construct(HttpClientInterface $client, SnapshotFactory $snapshotFactory)
    {
        $this->client = $client;
        $this->snapshotFactory = $snapshotFactory;
    }

    public function buildSnapshot(Source $source): ?Snapshot
    {
        if (empty($source)) {
            throw new \Exception('Unable to build snapshot without any source specified');
        }
        if (!filter_var($source->getUrl(), FILTER_VALIDATE_URL)) {
            throw new \Exception(sprintf(
                'Source %s : Url {%s} is not valid. No snapshot can be taken',
                $source->getLabel(),
                (string) $source->getUrl()
            ));
        }
        $snapshot = $this->snapshotFactory->create($source);

        $method = $source->getMethod() ?? Request::METHOD_GET;
        try {
            $response = $this->client->request(
                $method,
                $source->getUrl(),
                $this->buildRequestOptions($source),
            );
            $rawContent = $response->getContent();
        } catch (ExceptionInterface $exception) {
            throw new \RuntimeException(sprintf(
                'Unable to fetch source "%s": %s',
                $source->getLabel(),
                $exception->getMessage(),
            ), 0, $exception);
        }

        if ($response->getStatusCode() >= 400) {
            throw new \RuntimeException(sprintf(
                'Unable to fetch source "%s": HTTP %d: %s',
                $source->getLabel(),
                $response->getStatusCode(),
                $response->getContent(false),
            ));
        }
        $json = json_decode($rawContent, true);
        $snapshot
            ->setData($json)
            ->setRawData($rawContent)
        ;

        return $snapshot;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRequestOptions(Source $source): array
    {
        $options = ['timeout' => -1];
        $options = array_merge($options, $this->decodeObject($source->getOptions(), 'options'));

        $headers = $this->decodeObject($source->getHeaders(), 'headers');
        if ($headers !== []) {
            $options['headers'] = array_merge($options['headers'] ?? [], $headers);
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
            throw new \RuntimeException(sprintf(
                'Source %s must contain valid JSON.',
                $field,
            ), 0, $exception);
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new \RuntimeException(sprintf(
                'Source %s must contain a JSON object.',
                $field,
            ));
        }

        return $decoded;
    }
}