<?php

declare(strict_types=1);

namespace Tests\Functional\Contact;

use Tests\Support\FunctionalTester;

final class ContactPageCest
{
  private const string MAILDEV = 'http://maildev:1080';

  public function contactFormIsPublicAndLinked(FunctionalTester $I): void
  {
    foreach (['/', '/login', '/legal'] as $page) {
      $I->amOnPage($page.'?_locale=fr');
      $I->click('Contact');
      $I->seeCurrentUrlEquals('/contact');
      $I->seeResponseCodeIs(200);
    }
    // The home page also links it at the top, next to « Fonctionnement ».
    $I->amOnPage('/?_locale=fr');
    $I->seeElement('.site-header .navigation-links a[href="/contact"]');
    $I->seeElement('.site-footer a[href="/contact"]');
    $I->amOnPage('/contact?_locale=fr');
    $I->see('Nous contacter', 'h1');
    $I->seeElement('input[name="email"][type="email"][required]');
    $I->seeElement('textarea[name="message"][required]');
    $I->dontSeeElement('input[name="name"][required]');
  }

  public function emailIsRequiredAndMustBeValid(FunctionalTester $I): void
  {
    $marker = bin2hex(random_bytes(6));
    foreach (['' => 'Saisissez votre adresse e-mail', 'pas-une-adresse' => 'Saisissez une adresse e-mail valide.', 'a@b@c.test' => 'Saisissez une adresse e-mail valide.'] as $email => $error) {
      $I->amOnPage('/contact?_locale=fr');
      $I->submitForm('.contact-form', ['name' => 'Visiteur '.$marker, 'email' => $email, 'message' => 'Bonjour, ceci est un message de test.']);
      $I->seeResponseCodeIs(422);
      $I->see($error, '#contact-email-error');
      $I->seeElement('#contact-email[aria-invalid="true"]');
      // What was typed is kept.
      $I->seeInField('message', 'Bonjour, ceci est un message de test.');
    }
    $I->amOnPage('/contact?_locale=fr');
    $I->submitForm('.contact-form', ['email' => 'visiteur@example.test', 'message' => 'court']);
    $I->seeResponseCodeIs(422);
    $I->seeElement('#contact-message-error');
    $I->assertSame([], $this->mailsWith($marker));
  }

  public function validMessageIsSentWithReplyTo(FunctionalTester $I): void
  {
    $marker = bin2hex(random_bytes(6));
    $I->amOnPage('/contact?_locale=fr');
    $I->submitForm('.contact-form', [
      'name' => 'Visiteur '.$marker,
      'email' => 'visiteur-'.$marker.'@example.test',
      'message' => "Bonjour,\nune question sur les captures.",
    ]);
    $I->seeCurrentUrlEquals('/contact');
    $I->see('Merci, votre message a été envoyé.', '.account-notice');

    $mails = $this->mailsWith($marker);
    $I->assertCount(1, $mails);
    $I->assertSame('contact@capture-state.test', $mails[0]['to'][0]['address']);
    $I->assertSame('visiteur-'.$marker.'@example.test', $mails[0]['replyTo'][0]['address'] ?? $mails[0]['headers']['reply-to'] ?? null);
    $I->assertStringContainsString('une question sur les captures.', $mails[0]['text']);
  }

  public function robotsAreIgnored(FunctionalTester $I): void
  {
    $marker = bin2hex(random_bytes(6));
    $I->amOnPage('/contact?_locale=fr');
    $I->submitForm('.contact-form', [
      'name' => 'Robot '.$marker,
      'email' => 'robot@example.test',
      'message' => 'Message envoyé par un robot.',
      'website' => 'https://spam.test',
    ]);
    $I->see('Merci, votre message a été envoyé.', '.account-notice');
    $I->assertSame([], $this->mailsWith($marker));
  }

  /** @return list<array<string, mixed>> the mails received by MailDev whose subject holds the marker */
  private function mailsWith(string $marker): array
  {
    $mails = json_decode((string) file_get_contents(self::MAILDEV.'/email'), true, 512, JSON_THROW_ON_ERROR);

    return array_values(array_filter($mails, static fn (array $mail): bool => str_contains((string) ($mail['subject'] ?? ''), $marker)));
  }
}
