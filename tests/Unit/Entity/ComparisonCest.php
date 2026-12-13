<?php

declare(strict_types=1);

namespace Tests\Unit\Entity;

use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\Source;
use Symfony\Component\Validator\Validation;
use Tests\Support\UnitTester;

final class ComparisonCest
{
  public function comparesCapturesOfTheSameSourceByDefault(UnitTester $I): void
  {
    $source = new Source();
    $comparison = new Comparison()
      ->setSource($source)
      ->setSnapshot1(new Snapshot()->setSource($source))
      ->setSnapshot2(new Snapshot()->setSource($source));

    $I->assertSame([], $this->violations($comparison));
    $I->assertSame($source, $comparison->getSnapshot2Source());
  }

  public function comparesCapturesOfTwoSources(UnitTester $I): void
  {
    $first = new Source();
    $second = new Source();
    $comparison = new Comparison()
      ->setSource($first)
      ->setSnapshot2Source($second)
      ->setSnapshot1(new Snapshot()->setSource($first))
      ->setSnapshot2(new Snapshot()->setSource($second));

    $I->assertSame([], $this->violations($comparison));
  }

  public function rejectsACaptureOfAnotherSource(UnitTester $I): void
  {
    $first = new Source();
    $second = new Source();
    $comparison = new Comparison()
      ->setSource($first)
      ->setSnapshot1(new Snapshot()->setSource($second))
      ->setSnapshot2(new Snapshot()->setSource($second));

    // Without a second source, the second capture must also come from the first one.
    $I->assertSame(['snapshot1', 'snapshot2'], array_keys($this->violations($comparison)));

    $comparison->setSnapshot2Source($first);
    $I->assertSame(['snapshot1', 'snapshot2'], array_keys($this->violations($comparison)));

    $comparison->setSnapshot2Source($second);
    $I->assertSame(['snapshot1'], array_keys($this->violations($comparison)));
  }

  /** @return array<string, string> Message by property path. */
  private function violations(Comparison $comparison): array
  {
    $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
    $messages = [];
    foreach ($validator->validate($comparison) as $violation) {
      $messages[$violation->getPropertyPath()] = $violation->getMessage();
    }

    return $messages;
  }
}
