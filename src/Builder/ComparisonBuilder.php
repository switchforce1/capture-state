<?php
declare(strict_types=1);

namespace App\Builder;

use App\Entity\Comparison;
use App\Entity\Snapshot;

class ComparisonBuilder
{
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
        // Raw JSON preserves object/list distinctions lost by associative decoding.
        $json = $snapshot->getRawData() ?? json_encode($snapshot->getData(), JSON_THROW_ON_ERROR);
        return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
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
