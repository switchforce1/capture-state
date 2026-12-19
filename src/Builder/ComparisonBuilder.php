<?php
declare(strict_types=1);

namespace App\Builder;

use App\Ai\AiFile;
use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\SourceType;
use App\Formatter\AiHtmlSlimmer;
use App\Formatter\ResponseHeaders;
use App\Formatter\SourceContentNormalizer;
use App\Formatter\UnreadableContentException;

class ComparisonBuilder
{
    private SourceContentNormalizer $normalizer;
    private AiHtmlSlimmer $slimmer;
    private ResponseHeaders $responseHeaders;

    public function __construct(
        ?SourceContentNormalizer $normalizer = null,
        ?AiHtmlSlimmer $slimmer = null,
        ?ResponseHeaders $responseHeaders = null,
    ) {
        $this->normalizer = $normalizer ?? new SourceContentNormalizer();
        $this->slimmer = $slimmer ?? new AiHtmlSlimmer();
        $this->responseHeaders = $responseHeaders ?? new ResponseHeaders();
    }

    /**
     * Both complete captures as files for an AI analysis, named after their
     * role and type (snapshot1.html, snapshot2.json...), with their raw content;
     * HTML is lightened first, see AiHtmlSlimmer. When both captures recorded
     * their response, a third file, responses.json, gives their HTTP status and compared headers.
     *
     * @return list<AiFile>
     */
    public function captureFiles(Comparison $comparison): array
    {
        $first = $comparison->getSnapshot1();
        $second = $comparison->getSnapshot2();
        if ($first === null || $second === null) {
            throw new \InvalidArgumentException('Comparison needs two snapshots.');
        }

        $files = [$this->captureFile('snapshot1', $first), $this->captureFile('snapshot2', $second)];
        // Like the technical comparison, only when both captures recorded their response.
        if ($first->getStatusCode() !== null && $second->getStatusCode() !== null) {
            $files[] = new AiFile('responses.json', 'application/json', json_encode(
                ['snapshot1' => $this->response($first), 'snapshot2' => $this->response($second)],
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ));
        }

        return $files;
    }

    /**
     * One capture as files for an AI question: its content, like in a comparison,
     * and response.json with its HTTP status and stable headers when recorded.
     *
     * @return list<AiFile>
     */
    public function snapshotFiles(Snapshot $snapshot): array
    {
        $files = [$this->captureFile('capture', $snapshot)];
        $response = $this->response($snapshot);
        if ($response !== null) {
            $files[] = new AiFile('response.json', 'application/json', json_encode(
                $response,
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ));
        }

        return $files;
    }

    public function refreshComparisonData(Comparison $comparison): Comparison
    {
        $first = $comparison->getSnapshot1();
        $second = $comparison->getSnapshot2();
        if ($first === null || $second === null) {
            throw new \InvalidArgumentException('Comparison needs two snapshots.');
        }

        $withResponse = $first->getStatusCode() !== null && $second->getStatusCode() !== null;
        $diff = $this->sameCapture($first, $second, $withResponse)
            ? null
            : $this->difference($this->payload($first, $withResponse), $this->payload($second, $withResponse));
        $forward = $diff === null ? [] : ['snapshot1' => $diff[0], 'snapshot2' => $diff[1]];
        $reverse = $diff === null ? [] : ['snapshot2' => $diff[1], 'snapshot1' => $diff[0]];
        $flags = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;
        $main = json_encode($forward, $flags, 1024);
        $revert = json_encode($reverse, $flags, 1024);

        return $comparison->setMainData($main)->setRevertData($revert);
    }

    /**
     * Same content hash and, when both recorded it, same response: no difference to look for,
     * however large the content (see SnapshotDeduplicator).
     */
    private function sameCapture(Snapshot $first, Snapshot $second, bool $withResponse): bool
    {
        if ($first->getContentHash() === null || $first->getContentHash() !== $second->getContentHash()) {
            return false;
        }

        return !$withResponse || (new SnapshotDeduplicator(null, $this->responseHeaders))->sameResponse($first, $second);
    }

    /**
     * What is compared: the content alone for captures taken before responses
     * were recorded, otherwise the status, the compared headers and the content.
     */
    private function payload(Snapshot $snapshot, bool $withResponse): mixed
    {
        $content = $this->content($snapshot);
        if (!$withResponse) {
            return $content;
        }

        return (object) [...$this->response($snapshot), 'content' => $content];
    }

    private function content(Snapshot $snapshot): mixed
    {
        try {
            // Raw content preserves object/list distinctions lost by associative decoding.
            return $this->normalizer->normalize($this->type($snapshot), $this->rawContent($snapshot));
        } catch (UnreadableContentException $exception) {
            // An error page rarely has the source's format: it is compared as text.
            $status = $snapshot->getStatusCode();
            if ($status !== null && ($status < 200 || $status >= 300)) {
                return $this->rawContent($snapshot);
            }

            throw $exception;
        }
    }

    /**
     * @return array{status: int, headers: object}|null
     */
    private function response(Snapshot $snapshot): ?array
    {
        if ($snapshot->getStatusCode() === null) {
            return null;
        }

        return [
            'status' => $snapshot->getStatusCode(),
            'headers' => (object) $this->responseHeaders->comparable($snapshot->getResponseHeaders() ?? []),
        ];
    }

    private function captureFile(string $name, Snapshot $snapshot): AiFile
    {
        [$extension, $mediaType] = match ($this->type($snapshot)) {
            SourceType::JSON_URL => ['json', 'application/json'],
            SourceType::HTML_URL, SourceType::WEB_PAGE => ['html', 'text/html'],
            SourceType::XML_URL => ['xml', 'application/xml'],
        };

        $content = $this->rawContent($snapshot);

        return new AiFile($name.'.'.$extension, $mediaType, $extension === 'html' ? $this->slimmer->slim($content) : $content);
    }

    private function type(Snapshot $snapshot): SourceType
    {
        return $snapshot->getSource()?->getType() ?? SourceType::JSON_URL;
    }

    private function rawContent(Snapshot $snapshot): string
    {
        return $snapshot->getRawData() ?? json_encode($snapshot->getData(), JSON_THROW_ON_ERROR);
    }

    /** Return both projections, or null when the JSON values match. */
    private function difference(mixed $left, mixed $right): ?array
    {
        if ($left === $right) {
            return null;
        }
        if (!(is_object($left) && is_object($right)) && !(is_array($left) && is_array($right))) {
            return [$left, $right];
        }

        $before = (array) $left;
        $after = (array) $right;
        $leftDiff = [];
        $rightDiff = [];
        foreach ($before as $key => $value) {
            if (!array_key_exists($key, $after)) {
                $leftDiff[$key] = $value;
                continue;
            }
            $child = $this->difference($value, $after[$key]);
            if ($child !== null) {
                [$leftDiff[$key], $rightDiff[$key]] = $child;
            }
        }
        $rightDiff += array_diff_key($after, $before);
        if ($leftDiff === [] && $rightDiff === []) {
            return null;
        }
        // Projections use keyed paths so sparse list indexes never shift.
        return [(object) $leftDiff, (object) $rightDiff];
    }
}
