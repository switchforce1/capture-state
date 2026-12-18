<?php

declare(strict_types=1);

namespace Tests\Unit\Entity;

use App\Entity\Scenario;
use App\Entity\ScenarioStep;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\WebJourney;
use Symfony\Component\Validator\Validation;
use Tests\Support\UnitTester;

final class ScenarioCest
{
  public function requiresStepsWithWhatTheirKindUses(UnitTester $I): void
  {
    $messages = static function (Scenario $scenario): array {
      $found = [];
      foreach (Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($scenario->setName('Commande')->setSourceGroup(new SourceGroup())) as $violation) {
        $found[$violation->getPropertyPath()] = $violation->getMessageTemplate();
      }

      return $found;
    };

    $I->assertSame(['steps' => 'scenario.error.steps_required'], $messages(new Scenario()));
    $I->assertSame([
      'steps[0].journey' => 'scenario.error.journey_required',
      'steps[1].source' => 'scenario.error.source_required',
      'steps[2].kind' => 'scenario.error.kind_required',
    ], $messages(new Scenario()
      ->addStep(new ScenarioStep())
      ->addStep(new ScenarioStep()->setKind(ScenarioStep::KIND_CAPTURE))
      ->addStep(new ScenarioStep()->setKind(''))));
    $I->assertSame([], $messages(new Scenario()
      ->addStep(new ScenarioStep()->setJourney(new WebJourney()))
      ->addStep(new ScenarioStep()->setKind(ScenarioStep::KIND_CAPTURE)->setSource(new Source()))));

    $tooMany = new Scenario();
    for ($i = 0; $i <= Scenario::MAX_STEPS; ++$i) {
      $tooMany->addStep(new ScenarioStep()->setJourney(new WebJourney()));
    }
    $I->assertSame(['steps' => 'scenario.error.too_many_steps'], $messages($tooMany));
  }

  public function numbersTheStepsAndDropsWhatTheirKindDoesNotUse(UnitTester $I): void
  {
    $journey = new WebJourney();
    $source = new Source();
    $first = new ScenarioStep()->setKind(ScenarioStep::KIND_CAPTURE)->setSource($source)->setJourney($journey);
    $removed = new ScenarioStep()->setJourney($journey);
    $last = new ScenarioStep()->setJourney($journey)->setSource($source);
    $scenario = new Scenario()->addStep($first)->addStep($removed)->addStep($last)->removeStep($removed)->normalize();

    $I->assertSame([1, 2], [$first->getPosition(), $last->getPosition()]);
    $I->assertSame([null, $source], [$first->getJourney(), $first->getSource()]);
    $I->assertSame([$journey, null], [$last->getJourney(), $last->getSource()]);
    $I->assertSame($scenario, $last->getScenario());
    $I->assertTrue($scenario->stopsOnFailure(), 'The first failure stops a scenario unless asked otherwise.');
    $I->assertFalse($scenario->isSharedSession(), 'Steps are independent unless asked otherwise.');
  }
}
