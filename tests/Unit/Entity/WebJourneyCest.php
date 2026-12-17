<?php

declare(strict_types=1);

namespace Tests\Unit\Entity;

use App\Entity\Source;
use App\Entity\User;
use App\Entity\WebJourney;
use App\Entity\WebJourneyRun;
use Symfony\Component\Validator\Validation;
use Tests\Support\UnitTester;

final class WebJourneyCest
{
  public function onlyAWebPageSourceHoldsAJourney(UnitTester $I): void
  {
    $journey = $this->journey()->setSource((new Source())->setTypeCode('HTML_URL'));

    $I->assertSame(['source' => 'journey.error.source_not_web_page'], $this->violations($journey));
    $I->assertSame([], $this->violations($journey->setSource((new Source())->setTypeCode('WEB_PAGE'))));
  }

  public function aDescriptionNeedsAConnectorThatTheCodeDropsWhenSaved(UnitTester $I): void
  {
    $journey = $this->journey()->setMode(WebJourney::MODE_AI);
    $I->assertSame(['aiConnectorId' => 'journey.error.connector_required'], $this->violations($journey));

    $journey->setAiConnectorId(7);
    $I->assertSame([], $this->violations($journey));
    $I->assertSame(7, $journey->normalize()->getAiConnectorId());
    $I->assertNull($journey->setMode(WebJourney::MODE_SCRIPT)->normalize()->getAiConnectorId());
  }

  public function aRunKeepsTheModeItStartedWith(UnitTester $I): void
  {
    $journey = $this->journey()->setMode(WebJourney::MODE_AI);
    $run = new WebJourneyRun($journey, new User('runner@example.test'), new \DateTimeImmutable('2026-12-17 10:00:00'), 'en');
    $journey->setMode(WebJourney::MODE_SCRIPT);

    $I->assertSame([WebJourney::MODE_AI, 'en', true], [$run->getMode(), $run->getLocale(), $run->isActive()]);
    $run->start(new \DateTimeImmutable('2026-12-17 10:00:05'));
    $run->addStep(['index' => 1, 'action' => 'goto', 'target' => null, 'value' => null, 'note' => null, 'passed' => true, 'error' => null, 'url' => null, 'title' => null, 'screenshot' => false]);
    $run->finish(WebJourneyRun::STATUS_PASSED, null, new \DateTimeImmutable('2026-12-17 10:01:10'));

    $I->assertSame([false, 65, 1], [$run->isActive(), $run->getDuration(), count($run->getSteps())]);
  }

  private function journey(): WebJourney
  {
    return (new WebJourney())->setName('Panier')->setScript('page.click("text=Panier");')->setSource((new Source())->setTypeCode('WEB_PAGE'));
  }

  /** @return array<string, string> messages by property path */
  private function violations(WebJourney $journey): array
  {
    $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
    $violations = [];
    foreach ($validator->validate($journey) as $violation) {
      $violations[$violation->getPropertyPath()] = (string) $violation->getMessageTemplate();
    }

    return $violations;
  }
}
