<?php
declare(strict_types=1);

namespace App\Builder;

use App\Ai\AiFile;
use App\Comparison\ComparisonRules;
use App\Comparison\RulePath;
use App\Environment\EnvironmentResolver;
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
    /** Rules of the comparison being computed, and the differences they set aside. */
    private ComparisonRules $rules;
    private int $ignored = 0;
    /** Breaking changes of the comparison being computed, see breaking(); null when not counted. */
    private ?int $breaking = null;

    public function __construct(
        ?SourceContentNormalizer $normalizer = null,
        ?AiHtmlSlimmer $slimmer = null,
        ?ResponseHeaders $responseHeaders = null,
    ) {
        $this->normalizer = $normalizer ?? new SourceContentNormalizer();
        $this->slimmer = $slimmer ?? new AiHtmlSlimmer();
        $this->responseHeaders = $responseHeaders ?? new ResponseHeaders();
        $this->rules = ComparisonRules::none();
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
            $files[] = new AiFile('responses.json', 'application/json', self::masked($comparison, json_encode(
                ['snapshot1' => $this->response($first), 'snapshot2' => $this->response($second)],
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            )));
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
            $files[] = new AiFile('response.json', 'application/json', EnvironmentResolver::mask(json_encode(
                $response,
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ), $snapshot->getEnvironment()));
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
        $this->rules = self::rulesFor($comparison);
        $this->ignored = 0;
        // A contract applies to JSON: in HTML and XML, elements come and go with the data.
        $this->breaking = ($first->getSource()?->getType() ?? SourceType::JSON_URL) === SourceType::JSON_URL ? 0 : null;
        // Without a response, the content is the root: rules aim at it all the same.
        $diff = $this->sameCapture($first, $second, $withResponse)
            ? null
            : $this->difference($this->payload($first, $withResponse), $this->payload($second, $withResponse), $withResponse ? [] : ['content']);
        $comparison->setIgnoredDifferences($this->ignored);
        $comparison->setBreakingChanges($this->breaking);
        $forward = $diff === null ? [] : ['snapshot1' => $diff[0], 'snapshot2' => $diff[1]];
        $reverse = $diff === null ? [] : ['snapshot2' => $diff[1], 'snapshot1' => $diff[0]];
        $flags = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;
        $main = json_encode($forward, $flags, 1024);
        $revert = json_encode($reverse, $flags, 1024);

        return $comparison->setMainData($main)->setRevertData($revert);
    }

    /**
     * Text about a comparison for an AI, such as its differences, with the secrets of
     * both captures' environments replaced by {{name}}.
     */
    public static function masked(Comparison $comparison, string $text): string
    {
        return EnvironmentResolver::mask($text, $comparison->getSnapshot1()?->getEnvironment(), $comparison->getSnapshot2()?->getEnvironment());
    }

    /**
     * The rules of the collections and sources of both captures, see ComparisonRules.
     */
    public static function rulesFor(Comparison $comparison): ComparisonRules
    {
        $sources = [];
        foreach ([$comparison->getSnapshot1()?->getSource(), $comparison->getSnapshot2()?->getSource()] as $source) {
            if ($source !== null) {
                $sources[spl_object_id($source)] = $source;
            }
        }
        $groups = [];
        foreach ($sources as $source) {
            if (($group = $source->getSourceGroup()) !== null) {
                $groups[spl_object_id($group)] = $group->getComparisonRules();
            }
        }

        return ComparisonRules::fromArrays(...array_values($groups), ...array_values(array_map(static fn ($source): ?array => $source->getComparisonRules(), $sources)));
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

        // A page may echo a secret of its environment: the AI gets {{name}} instead.
        $content = EnvironmentResolver::mask($content, $snapshot->getEnvironment());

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

    /**
     * Return both projections, or null when the values match once the rules are
     * applied: ignored paths, tolerances and lists compared without their order.
     *
     * @param list<string> $path segments of the compared value, see RulePath
     */
    private function difference(mixed $left, mixed $right, array $path = []): ?array
    {
        if ($left === $right) {
            return null;
        }
        if (is_array($left) && is_array($right) && array_is_list($left) && array_is_list($right) && ($rule = $this->rules->unordered($path)) !== null) {
            [$left, $right] = $this->identified($left, $right, $rule['key'] ?? null);
        }
        if (!(is_object($left) && is_object($right)) && !(is_array($left) && is_array($right))) {
            if (!is_array($left) && !is_object($left) && !is_array($right) && !is_object($right) && $this->rules->tolerates($path, $left, $right)) {
                ++$this->ignored;

                return null;
            }

            $this->breaking($path, $left, $right);

            return [$left, $right];
        }

        $before = (array) $left;
        $after = (array) $right;
        $leftDiff = [];
        $rightDiff = [];
        foreach ($before as $key => $value) {
            $childPath = [...$path, ...RulePath::keySegments($key)];
            if ($this->rules->ignores($childPath)) {
                if (!array_key_exists($key, $after) || $after[$key] != $value) {
                    ++$this->ignored;
                }
                continue;
            }
            if (!array_key_exists($key, $after)) {
                $leftDiff[$key] = $value;
                $this->breaking($childPath, $value, null, true, is_object($left) && !str_starts_with((string) $key, '['));
                continue;
            }
            $child = $this->difference($value, $after[$key], $childPath);
            if ($child !== null) {
                [$leftDiff[$key], $rightDiff[$key]] = $child;
            }
        }
        foreach (array_diff_key($after, $before) as $key => $value) {
            if ($this->rules->ignores([...$path, ...RulePath::keySegments($key)])) {
                ++$this->ignored;
            } else {
                $rightDiff[$key] = $value;
            }
        }
        if ($leftDiff === [] && $rightDiff === []) {
            return null;
        }
        // Projections use keyed paths so sparse list indexes never shift.
        return [(object) $leftDiff, (object) $rightDiff];
    }

    /**
     * Counts a change that breaks a client of a JSON API: a field of an object
     * removed, or a value whose type changed (null included, integer and decimal
     * being one number). Added fields, changed values and list items that come
     * and go are compatible. Only the content counts, never the status or headers.
     *
     * @param list<string> $path
     */
    private function breaking(array $path, mixed $left, mixed $right, bool $removed = false, bool $field = false): void
    {
        if ($this->breaking === null || ($path[0] ?? null) !== 'content') {
            return;
        }
        if ($removed ? $field : self::kind($left) !== self::kind($right)) {
            ++$this->breaking;
        }
    }

    private static function kind(mixed $value): string
    {
        return match (true) {
            is_int($value), is_float($value) => 'number',
            is_object($value) => 'object',
            is_array($value) => array_is_list($value) ? 'list' : 'object',
            default => get_debug_type($value),
        };
    }

    /**
     * Two lists compared without their order. With an identity key, each item is
     * keyed "[key=value]" on both sides and compared with its namesake; without one,
     * equal items pair up whatever their position and the others keep their index.
     *
     * @param list<mixed> $left
     * @param list<mixed> $right
     *
     * @return array{object, object}
     */
    private function identified(array $left, array $right, ?string $key): array
    {
        if ($key !== null) {
            return [(object) $this->keyed($left, $key), (object) $this->keyed($right, $key)];
        }
        $remaining = [];
        foreach ($right as $index => $item) {
            $remaining[$this->fingerprint($item)][] = $index;
        }
        $leftOnly = [];
        foreach ($left as $index => $item) {
            $fingerprint = $this->fingerprint($item);
            if (($remaining[$fingerprint] ?? []) !== []) {
                array_shift($remaining[$fingerprint]);
            } else {
                $leftOnly[$index] = $item;
            }
        }
        $rightOnly = [];
        foreach ($remaining as $indexes) {
            foreach ($indexes as $index) {
                $rightOnly[$index] = $right[$index];
            }
        }
        ksort($rightOnly);
        // Different keys on each side: the unmatched items show as missing and added.
        $label = static fn (string $side): \Closure => static fn (int $index): string => sprintf('[%s%d]', $side, $index);

        return [
            (object) array_combine(array_map($label('-'), array_keys($leftOnly)), $leftOnly),
            (object) array_combine(array_map($label('+'), array_keys($rightOnly)), $rightOnly),
        ];
    }

    /**
     * @param list<mixed> $items
     *
     * @return array<string, mixed>
     */
    private function keyed(array $items, string $key): array
    {
        $keyed = [];
        foreach ($items as $index => $item) {
            $value = $item;
            foreach (explode('.', $key) as $part) {
                $value = is_object($value) ? ($value->{$part} ?? null) : (is_array($value) ? ($value[$part] ?? null) : null);
            }
            $label = is_scalar($value) ? sprintf('[%s=%s]', $key, is_bool($value) ? json_encode($value) : $value) : sprintf('[#%d]', $index);
            // A repeated identity keeps its items apart.
            $unique = $label;
            for ($n = 2; array_key_exists($unique, $keyed); ++$n) {
                $unique = $label.'#'.$n;
            }
            $keyed[$unique] = $item;
        }

        return $keyed;
    }

    private function fingerprint(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, 1024);
    }
}
