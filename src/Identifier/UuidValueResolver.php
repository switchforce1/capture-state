<?php

declare(strict_types=1);

namespace App\Identifier;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The argument marked #[MapUuid]: the id of the row, or a page not found without such a row. */
#[AutoconfigureTag('controller.targeted_value_resolver', ['name' => self::class])]
final class UuidValueResolver implements ValueResolverInterface
{
  public function __construct(private readonly Uuids $uuids)
  {
  }

  /** @return iterable<int> */
  public function resolve(Request $request, ArgumentMetadata $argument): iterable
  {
    $attribute = $argument->getAttributesOfType(MapUuid::class)[0] ?? null;

    return $attribute === null ? [] : [
      $this->uuids->id($attribute->table, $request->attributes->get($argument->getName())) ?? throw new NotFoundHttpException(),
    ];
  }
}
