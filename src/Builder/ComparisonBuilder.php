<?php
declare(strict_types=1);

namespace App\Builder;

use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\SourceType;
use App\Formatter\SourceContentNormalizer;

class ComparisonBuilder
{
    private SourceContentNormalizer $normalizer;

    public function __construct(?SourceContentNormalizer $normalizer = null)
    {
        $this->normalizer = $normalizer ?? new SourceContentNormalizer();
    }

    public function fullCapturePayload(Comparison $comparison): string
    {
        $first = $comparison->getSnapshot1();
        $second = $comparison->getSnapshot2();
        if ($first === null || $second === null) {
            throw new \InvalidArgumentException('Comparison needs two snapshots.');
        }

        $firstJson = $this->fullCaptureJson($first);
        $secondJson = $this->fullCaptureJson($second);
        if (!json_validate($firstJson) || !json_validate($secondJson)) {
            throw new \JsonException('Invalid capture JSON.');
        }

        return '{"snapshot1":'.$firstJson.',"snapshot2":'.$secondJson.'}';
    }

    public function refreshComparisonData(Comparison $comparison): Comparison
    {
        $first = $comparison->getSnapshot1();
        $second = $comparison->getSnapshot2();
        if ($first === null || $second === null) {
            throw new \InvalidArgumentException('Comparison needs two snapshots.');
        }

        $diff = $this->difference($this->payload($first), $this->payload($second));
        $forward = $diff === null ? [] : ['snapshot1' => $diff[0], 'snapshot2' => $diff[1]];
        $reverse = $diff === null ? [] : ['snapshot2' => $diff[1], 'snapshot1' => $diff[0]];
        $flags = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;
        $main = json_encode($forward, $flags, 1024);
        $revert = json_encode($reverse, $flags, 1024);

        return $comparison->setMainData($main)->setRevertData($revert);
    }

    private function payload(Snapshot $snapshot): mixed
    {
        // Raw content preserves object/list distinctions lost by associative decoding.
        return $this->normalizer->normalize($this->type($snapshot), $this->rawContent($snapshot));
    }

    /** JSON captures are sent as is; HTML and XML captures as their raw text. */
    private function fullCaptureJson(Snapshot $snapshot): string
    {
        $raw = $this->rawContent($snapshot);

        return $this->type($snapshot) === SourceType::JSON_URL
            ? $raw
            : json_encode($raw, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
