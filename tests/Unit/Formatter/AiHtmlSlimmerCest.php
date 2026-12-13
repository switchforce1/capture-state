<?php

declare(strict_types=1);

namespace Tests\Unit\Formatter;

use App\Formatter\AiHtmlSlimmer;
use Tests\Support\UnitTester;

final class AiHtmlSlimmerCest
{
  public function keepsTheContentWithoutTheCode(UnitTester $I): void
  {
    $html = <<<'HTML'
      <!DOCTYPE html>
      <html lang="fr">
        <head>
          <title>Prix</title>
          <link rel="stylesheet" href="/site.css">
          <style>body { color: red; }</style>
          <script>window.tracker = 1;</script>
        </head>
        <body>
          <!-- banner -->
          <h1 class="title">Pain   de
            campagne</h1>
          <svg class="icon" viewBox="0 0 10 10"><path d="M0 0L10 10"/></svg>
          <noscript>Activez JavaScript</noscript>
          <template><p>Modèle</p></template>
          PRE
          <script type="application/ld+json">{"price": 1.2}</script>
        </body>
      </html>
      HTML;
    // White space inside <pre> is kept as written.
    $html = str_replace('PRE', "<pre>  1,20 €\n    2,40 €</pre>", $html);

    $I->assertSame(
      '<!DOCTYPE html><html lang="fr"><head><title>Prix</title></head><body><h1 class="title">Pain de campagne</h1>'
      ."<svg class=\"icon\" viewBox=\"0 0 10 10\"></svg><pre>  1,20 €\n    2,40 €</pre></body></html>",
      (new AiHtmlSlimmer())->slim($html),
    );
  }
}
