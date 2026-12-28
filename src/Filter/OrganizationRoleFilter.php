<?php

declare(strict_types=1);

namespace App\Filter;

use App\Entity\Organization;
use App\Entity\Team;
use App\Entity\User;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Filter\FilterInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\FieldDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\FilterDataDto;
use EasyCorp\Bundle\EasyAdminBundle\Filter\FilterTrait;
use EasyCorp\Bundle\EasyAdminBundle\Form\Filter\Type\ChoiceFilterType;

/**
 * Filters organizations on the current user's role: owner or member.
 */
final class OrganizationRoleFilter implements FilterInterface
{
  use FilterTrait;

  public const string OWNER = 'owner';
  public const string MEMBER = 'member';

  private ?int $userId = null;
  private bool $administrator = false;

  public static function new(string $propertyName, $label = null): self
  {
    return (new self())
      ->setFilterFqcn(self::class)
      ->setProperty($propertyName)
      ->setLabel($label)
      ->setFormType(ChoiceFilterType::class)
      ->setFormTypeOption('value_type_options.choices', ['role.owner' => self::OWNER, 'role.member' => self::MEMBER]);
  }

  public function forUser(User $user): self
  {
    $this->userId = $user->getId();
    $this->administrator = $user->isAdministrator();

    return $this;
  }

  public function apply(QueryBuilder $queryBuilder, FilterDataDto $filterDataDto, ?FieldDto $fieldDto, EntityDto $entityDto): void
  {
    $value = $filterDataDto->getValue();
    if (!in_array($value, [self::OWNER, self::MEMBER], true)) {
      return;
    }

    $alias = $filterDataDto->getEntityAlias();
    $parameter = $filterDataDto->getParameterName();
    $isOwner = sprintf('IDENTITY(%s.owner) = :%s', $alias, $parameter);
    $wantsOwner = ($value === self::OWNER) === ($filterDataDto->getComparison() === '=');
    $queryBuilder
      ->andWhere($wantsOwner ? $isOwner : 'NOT ('.$isOwner.')')
      ->setParameter($parameter, $this->userId);
    if (!$wantsOwner && $this->administrator) {
      // Their list also holds organizations they do not belong to; the others' is already restricted.
      $manager = $queryBuilder->getEntityManager();
      $manager->getRepository(Organization::class)->restrictToParticipant($queryBuilder, $manager->getReference(User::class, $this->userId));
    }
  }
}
