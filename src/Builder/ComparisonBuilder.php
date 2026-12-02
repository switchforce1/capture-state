<?php
declare(strict_types=1);

namespace App\Builder;

use App\Entity\Comparison;

class ComparisonBuilder
{
    public function refreshComparisonData(Comparison $comparison): Comparison
    {
        if (empty($comparison->getSnapshot1()) || empty($comparison->getSnapshot2())) {
            throw new \Exception('Comparison need at least 2 snapshot');
        }

        $snapshot1Data = $comparison->getSnapshot1()->getData();
        $snapshot2Data = $comparison->getSnapshot2()->getData();

        $comparison->setMainData(json_encode($this->compareArrays($snapshot1Data, $snapshot2Data)));
        $comparison->setRevertData(json_encode($this->compareArrays($snapshot2Data, $snapshot1Data, true)));

        return $comparison;
    }

    private function compareArrays(array $firstArray, array $secondArray, bool $reverseKey = false, int $level = 1): array
    {
        if ($level > 11) {
            return [];
        }

        $oldKey = $reverseKey ? 'snapshot2' : 'snapshot1';
        $newKey = $reverseKey ? 'snapshot1' : 'snapshot2';
        $difference = [];

        foreach (array_unique(array_merge(array_keys($firstArray), array_keys($secondArray))) as $firstKey) {
            $firstExists = array_key_exists($firstKey, $firstArray);
            $secondExists = array_key_exists($firstKey, $secondArray);
            $firstValue = $firstArray[$firstKey] ?? null;
            $secondValue = $secondArray[$firstKey] ?? null;

            if (!$firstExists) {
                $difference[$oldKey][$firstKey] = null;
                $difference[$newKey][$firstKey] = $secondValue;
            } elseif (is_array($firstValue)) {
                if (!$secondExists || !is_array($secondValue)) {
                    $difference[$oldKey][$firstKey] = $firstValue;
                    $difference[$newKey][$firstKey] = $secondExists ? $secondValue : '';
                } else {
                    $nestedDifference = $this->compareArrays($firstValue, $secondValue, $reverseKey, $level + 1);
                    if ($nestedDifference !== []) {
                        $difference[$oldKey][$firstKey] = $nestedDifference[$oldKey];
                        $difference[$newKey][$firstKey] = $nestedDifference[$newKey];
                    }
                }
            } elseif (!$secondExists || $secondValue != $firstValue) {
                $difference[$oldKey][$firstKey] = $firstValue;
                $difference[$newKey][$firstKey] = $secondValue;
            }
        }

        return $difference;
    }
}
