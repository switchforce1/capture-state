<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use App\Ai\AiProvider;
use Tests\Support\UnitTester;

final class AiProviderCest
{
  public function suggestsModelsTheFormAccepts(UnitTester $I): void
  {
    $all = [];
    foreach (AiProvider::cases() as $provider) {
      $models = $provider->suggestedModels();
      $I->assertGreaterThanOrEqual(2, count($models), $provider->value);
      $I->assertSame(array_unique($models), $models, 'One model per role for '.$provider->value);
      foreach ($models as $model => $role) {
        // The rule of AiSettingsController::save().
        $I->assertMatchesRegularExpression('/^[A-Za-z0-9._:\/-]{1,160}$/D', $model);
        $I->assertContains($role, ['powerful', 'balanced', 'fast', 'economical']);
        $all[] = $model;
      }
    }
    // The form clears a suggestion of the former provider: each one belongs to a single provider.
    $I->assertSame(array_unique($all), $all);
  }
}
