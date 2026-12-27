<?php

declare(strict_types=1);

namespace App\Permission;

/** Who sees or edits a collection, a source, a capture or a scenario, see Permissions. */
final class Scope
{
  /** As its parent: a source or scenario its collection, a capture its source; for the edit right of a collection, those who see it. */
  public const string INHERIT = 'inherit';
  /** A collection only: what it holds inherits its organization. */
  public const string ORGANIZATION = 'organization';
  /** The members of one or more groups, with the owner of the element and of the organization. */
  public const string TEAM = 'team';
  /** The owner of the element only. */
  public const string PRIVATE = 'private';
}
