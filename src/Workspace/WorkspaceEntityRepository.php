<?php

declare(strict_types=1);

namespace App\Workspace;

use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Orm\EntityRepositoryInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/** Every list of the admin, narrowed to the user's workspace. */
#[AsDecorator(EntityRepositoryInterface::class)]
final class WorkspaceEntityRepository implements EntityRepositoryInterface
{
  public function __construct(
    private readonly EntityRepositoryInterface $inner,
    private readonly Workspace $workspace,
  ) {
  }

  public function createQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
  {
    return $this->workspace->restrict($this->inner->createQueryBuilder($searchDto, $entityDto, $fields, $filters));
  }
}
