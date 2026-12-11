<?php

declare(strict_types=1);

namespace Tests\Functional\Legal;

use Tests\Support\FunctionalTester;

final class LegalPageCest
{
  public function legalNoticeIsPublicAndLinkedFromPublicPages(FunctionalTester $I): void
  {
    foreach (['/', '/login'] as $page) {
      $I->amOnPage($page.'?_locale=fr');
      $I->click('Mentions légales');
      $I->seeCurrentUrlEquals('/legal');
      $I->seeResponseCodeIs(200);
    }

    foreach (['#publisher', '#service', '#terms', '#data', '#cookies'] as $section) {
      $I->seeElement($section);
    }
    // Every cookie and stored preference of the application is listed.
    foreach (['PHPSESSID', 'capture_state_locale', 'capture_state_consent', 'capture-state/theme', 'ea/colorScheme', 'ea/sidebar/width', 'ea/content/width'] as $name) {
      $I->see($name, '#cookies table');
    }
    $I->see('11 décembre 2026', '.legal-updated');
  }

  public function legalNoticeIsTranslated(FunctionalTester $I): void
  {
    foreach (['en' => 'Legal notice and terms of use', 'es' => 'Aviso legal y condiciones de uso', 'pt' => 'Informações legais e condições de utilização', 'fr' => 'Mentions légales et conditions d’utilisation'] as $locale => $title) {
      $I->amOnPage('/legal?_locale='.$locale);
      $I->see($title, 'h1');
      $I->seeElement('html[lang="'.$locale.'"]');
    }
  }

  public function cookieDialogIsOnEveryPage(FunctionalTester $I): void
  {
    foreach (['/', '/login', '/legal'] as $page) {
      $I->amOnPage($page.'?_locale=fr');
      $I->seeElement('dialog#cs-cookie-consent');
      $I->see('Gestion des cookies', '#cs-cookie-consent h2');
      foreach (['accept', 'reject', 'customize', 'save'] as $action) {
        $I->seeElement('#cs-cookie-consent [data-cs-consent="'.$action.'"]');
      }
      $I->seeElement('#cs-cookie-consent input[name="cs-consent-preferences"]');
      $I->seeElement('.cs-cookie-settings');
      $I->seeElement('script[src$="/js/cookie-consent.js"]');
    }
  }
}
