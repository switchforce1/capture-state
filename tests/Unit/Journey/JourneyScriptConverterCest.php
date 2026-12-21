<?php

declare(strict_types=1);

namespace Tests\Unit\Journey;

use App\Entity\WebJourney;
use App\Entity\WebJourneyRun;
use App\Journey\JourneyScriptConverter;
use App\Translation\UserMessageException;
use Symfony\Component\Process\Process;
use Symfony\Component\Translation\IdentityTranslator;
use Tests\Support\UnitTester;

final class JourneyScriptConverterCest
{
  public function writesTheActionsOfAPassedTestAsCode(UnitTester $I): void
  {
    $run = $this->run(WebJourneyRun::STATUS_PASSED, [
      // The first visit: the source's URL, where the code starts anyway.
      ['action' => 'goto', 'target' => 'https://shop.example.test/', 'passed' => true],
      ['action' => 'click', 'target' => 'a « Connexion »', 'selector' => 'a:text-is("Connexion")', 'note' => "J’ouvre\nla connexion.", 'passed' => true],
      ['action' => 'fill', 'target' => 'input « E-mail »', 'selector' => 'input[name="email"]', 'input' => '{{login}}', 'value' => 'demo@example.test', 'passed' => true],
      ['action' => 'fill', 'target' => 'input « Mot de passe »', 'selector' => '#password', 'input' => '{{password}}', 'value' => '••••••', 'passed' => true],
      // Failed, then worked around by the AI: left out.
      ['action' => 'click', 'target' => 'button « OK »', 'selector' => 'button:nth-of-type(9)', 'passed' => false, 'error' => 'Timeout'],
      ['action' => 'press', 'target' => 'input « Mot de passe »', 'selector' => '#password', 'input' => 'Enter', 'passed' => true],
      ['action' => 'select', 'target' => 'select « Pays »', 'selector' => 'select[name="country"]', 'input' => 'Côte d’Ivoire "CI"', 'passed' => true],
      ['action' => 'goto', 'target' => '{{baseUrl}}/orders', 'input' => '{{baseUrl}}/orders', 'passed' => true],
      ['action' => 'scroll', 'target' => 'down', 'input' => 'down', 'passed' => true],
      ['action' => 'back', 'target' => null, 'passed' => true],
      ['action' => 'wait', 'target' => null, 'input' => '1500', 'passed' => true],
      ['action' => 'done', 'note' => 'Le tableau de bord s’affiche.', 'passed' => true],
    ]);

    $script = (new JourneyScriptConverter(new IdentityTranslator()))->convert($run, 'fr');

    $I->assertStringStartsWith('// journey.convert.header', $script);
    $I->assertStringContainsString("\n// J’ouvre la connexion.\npage.click(\"a:text-is(\\\"Connexion\\\")\");\n", $script);
    $I->assertStringContainsString('page.fill("input[name=\"email\"]", "{{login}}");', $script);
    $I->assertStringContainsString('page.fill("#password", "{{password}}");', $script);
    $I->assertStringNotContainsString('demo@example.test', $script, 'What the AI typed, not what the page showed.');
    $I->assertStringNotContainsString('nth-of-type(9)', $script);
    $I->assertStringContainsString('page.press("#password", "Enter");', $script);
    $I->assertStringContainsString('page.select("select[name=\"country\"]", "Côte d’Ivoire \"CI\"");', $script);
    $I->assertStringContainsString('page.goto("{{baseUrl}}/orders");', $script);
    $I->assertStringContainsString("page.scroll(\"down\");\n\npage.back();\n\npage.wait(1500);", $script);
    $I->assertStringContainsString('// journey.convert.verdict', $script);
    $I->assertSame(1, substr_count($script, 'page.goto('));

    // Valid JavaScript for the runner's sandbox, with its page object.
    $file = tempnam(sys_get_temp_dir(), 'journey').'.js';
    file_put_contents($file, "const page = {};\n(function (page) {\n\"use strict\";\n".$script."\n});\n");
    $check = new Process(['node', '--check', $file]);
    $check->run();
    unlink($file);
    $I->assertTrue($check->isSuccessful(), $check->getErrorOutput());
  }

  public function convertsOnlyAPassedTestWithItsSelectors(UnitTester $I): void
  {
    $converter = new JourneyScriptConverter(new IdentityTranslator());
    $click = ['action' => 'click', 'target' => 'a « Connexion »', 'selector' => 'a#login', 'passed' => true];

    $I->expectThrowable(new UserMessageException('journey.convert.error.not_convertible'), fn () => $converter->convert($this->run(WebJourneyRun::STATUS_FAILED, [$click]), 'fr'));
    $I->expectThrowable(new UserMessageException('journey.convert.error.not_convertible'), fn () => $converter->convert($this->run(WebJourneyRun::STATUS_PASSED, [$click], WebJourney::MODE_SCRIPT), 'fr'));
    $I->expectThrowable(new UserMessageException('journey.convert.error.no_action'), fn () => $converter->convert($this->run(WebJourneyRun::STATUS_PASSED, [
      ['action' => 'goto', 'target' => 'https://shop.example.test/', 'passed' => true],
      ['action' => 'done', 'passed' => true],
    ]), 'fr'));
    // A test recorded before selectors were.
    $I->expectThrowable(new UserMessageException('journey.convert.error.no_selector', ['index' => 2]), fn () => $converter->convert($this->run(WebJourneyRun::STATUS_PASSED, [
      ['action' => 'goto', 'target' => 'https://shop.example.test/', 'passed' => true],
      ['action' => 'click', 'target' => 'a « Connexion »', 'passed' => true],
    ]), 'fr'));
  }

  /** @param list<array<string, mixed>> $steps */
  private function run(string $status, array $steps, string $mode = WebJourney::MODE_AI): WebJourneyRun
  {
    $journey = (new WebJourney())->setName('Connexion')->setMode($mode)->setScript('Se connecter');
    $run = new WebJourneyRun($journey, null, new \DateTimeImmutable('2026-12-21 10:00'));
    $run->start(new \DateTimeImmutable('2026-12-21 10:00'));
    foreach ($steps as $index => $step) {
      $run->addStep($step + ['index' => $index + 1, 'note' => null]);
    }
    $run->finish($status, null, new \DateTimeImmutable('2026-12-21 10:01'));

    return $run;
  }
}
