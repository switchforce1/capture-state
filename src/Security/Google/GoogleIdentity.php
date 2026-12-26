<?php

declare(strict_types=1);

namespace App\Security\Google;

/** What Google says of the person who signed in, once the ID token is checked. */
final readonly class GoogleIdentity
{
  /**
   * @param string $id the account's stable identifier (sub): the address may change, never this
   * @param bool $authoritative Google itself runs the mailbox (Gmail or Google Workspace); otherwise the
   *                            address was only verified once, and may have changed hands since
   */
  public function __construct(
    public string $id,
    public string $email,
    public bool $authoritative,
  ) {
  }
}
