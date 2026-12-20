<?php

declare(strict_types=1);

namespace App\Builder;

use App\Entity\Snapshot;
use App\Entity\SourceType;
use App\Formatter\ResponseHeaders;
use App\Repository\SnapshotRepository;

/**
 * A capture whose response is the one of the capture just before stores no second copy of its content:
 * it points to the capture holding it (Snapshot::sharePayloadOf()) and is marked unchanged. A schedule
 * every 15 minutes on a stable endpoint then keeps one content, not one hundred a day.
 */
class SnapshotDeduplicator
{
  public function __construct(
    private readonly ?SnapshotRepository $snapshots = null,
    private readonly ResponseHeaders $responseHeaders = new ResponseHeaders(),
  ) {
  }

  /**
   * What identifies a content: the type reads it (data), the bytes are the response. Version20261228100000
   * computes the same in SQL: keep both in step.
   */
  public static function hash(SourceType $type, string $rawData): string
  {
    return hash('sha256', $type->value."\n".$rawData);
  }

  /**
   * Records the content hash of a new capture, and shares the content of the previous capture of its
   * source when it is the same.
   */
  public function deduplicate(Snapshot $snapshot): Snapshot
  {
    $raw = $snapshot->getRawData();
    $source = $snapshot->getSource();
    if ($raw === null || $source === null) {
      return $snapshot;
    }
    $snapshot->setContentHash(self::hash($source->getType(), $raw));

    $previous = $source->getId() === null || $this->snapshots === null ? null : $this->snapshots->findLatestOf($source, $snapshot->getEnvironmentName());
    if ($previous === null || $previous === $snapshot) {
      return $snapshot;
    }

    $sameContent = $previous->getContentHash() === $snapshot->getContentHash()
      // Compared byte for byte too: a hash is not a proof. And the parsed content, which an older
      // version of the normalizer may have stored differently.
      && $previous->getRawData() === $raw
      && $previous->getData() === $snapshot->getData();
    if ($sameContent) {
      $snapshot->sharePayloadOf($previous);
    }

    return $snapshot->setUnchanged($sameContent && $this->sameResponse($previous, $snapshot));
  }

  /** Same status and same compared headers, those a comparison looks at (ResponseHeaders::VOLATILE aside). */
  public function sameResponse(Snapshot $first, Snapshot $second): bool
  {
    return $first->getStatusCode() === $second->getStatusCode()
      && $this->headers($first) == $this->headers($second);
  }

  /**
   * @return array<string, string|list<string>>
   */
  private function headers(Snapshot $snapshot): array
  {
    $headers = $this->responseHeaders->comparable($snapshot->getResponseHeaders() ?? []);
    ksort($headers);

    return $headers;
  }
}
