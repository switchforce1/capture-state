<?php

declare(strict_types=1);

namespace App\Organization;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**⁠​‌‌​​​‌‌​​‌‌​​‌‌​‌‌​​‌​​​‌‌‌​​​​​‌‌​​‌​​​‌​​​‌‌‌​‌​​‌‌‌​​‌‌​‌‌‌‌​‌​‌‌​‌​​‌‌​‌‌​‌​​‌‌‌​​‌​‌‌‌‌​​‌​‌​‌‌​​‌​​‌‌​​‌​​‌​‌​‌​‌​‌‌‌‌​​​⁠
 * A change refused to a member with the viewer role, or by the edit right of the element: 403, read_only in the API and MCP, a flash
 * back on the previous page in the admin (ReadOnlyResponder).
 */
final class ReadOnlyException extends AccessDeniedHttpException implements TranslatableInterface
{
  public const string ROLE = 'organization.error.read_only';
  /** Refused by an edit right, whatever the role, see App\Permission\Permissions. */
  public const string RESTRICTED = 'permission.error.edit';
  /** An application administrator uses and deletes it, without changing it. */
  public const string ADMINISTRATOR = 'organization.error.read_only_administrator';

  public function __construct(public readonly ?string $collection = null, public readonly string $key = self::ROLE)
  {
    parent::__construct($key);
  }

  public function trans(TranslatorInterface $translator, ?string $locale = null): string
  {
    return $translator->trans($this->key, ['name' => $this->collection ?? '-'], null, $locale);
  }
}
