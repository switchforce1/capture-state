<?php

declare(strict_types=1);

namespace App\Identifier;

use App\Entity\HasUuid;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\EA;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Controller\CrudControllerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/**
 * The links that EasyAdmin builds from the primary key of an entity (actions, lists, forms) carry its UUID
 * instead; the pages then find it with App\Repository\FindsByUuid.
 */
#[AsDecorator(AdminUrlGenerator::class)]
final class UuidAdminUrlGenerator implements AdminUrlGeneratorInterface, \Stringable
{
  public function __construct(
    private AdminUrlGeneratorInterface $inner,
    private readonly EntityManagerInterface $entityManager,
    private readonly Uuids $uuids,
  ) {
  }

  /** A copy keeps its own controller, action and parameters. */
  public function __clone()
  {
    $this->inner = clone $this->inner;
  }

  public function setDashboard(string $dashboardControllerFqcn): AdminUrlGeneratorInterface
  {
    $this->inner->setDashboard($dashboardControllerFqcn);

    return $this;
  }

  public function setController(string $crudControllerFqcn): AdminUrlGeneratorInterface
  {
    $this->inner->setController($crudControllerFqcn);

    return $this;
  }

  public function setAction(string $action): AdminUrlGeneratorInterface
  {
    $this->inner->setAction($action);

    return $this;
  }

  public function setRoute(string $routeName, array $routeParameters = []): AdminUrlGeneratorInterface
  {
    $this->inner->setRoute($routeName, $routeParameters);

    return $this;
  }

  public function setEntityId(mixed $entityId): AdminUrlGeneratorInterface
  {
    $this->inner->setEntityId($entityId);

    return $this;
  }

  /** The alias of setEntityId() that the templates of EasyAdmin may use. */
  public function setId(mixed $id): AdminUrlGeneratorInterface
  {
    return $this->setEntityId($id);
  }

  public function get(string $paramName): mixed
  {
    return $this->inner->get($paramName);
  }

  public function set(string $paramName, mixed $paramValue): AdminUrlGeneratorInterface
  {
    $this->inner->set($paramName, $paramValue);

    return $this;
  }

  public function setAll(array $parameters): AdminUrlGeneratorInterface
  {
    $this->inner->setAll($parameters);

    return $this;
  }

  public function unset(string $paramName): AdminUrlGeneratorInterface
  {
    $this->inner->unset($paramName);

    return $this;
  }

  public function unsetAll(): AdminUrlGeneratorInterface
  {
    $this->inner->unsetAll();

    return $this;
  }

  public function unsetAllExcept(string ...$namesOfParamsToKeep): AdminUrlGeneratorInterface
  {
    $this->inner->unsetAllExcept(...$namesOfParamsToKeep);

    return $this;
  }

  public function generateUrl(): string
  {
    $id = $this->inner->get(EA::ENTITY_ID);
    $controller = $this->inner->get(EA::CRUD_CONTROLLER_FQCN);
    if ((is_int($id) || (is_string($id) && ctype_digit($id) && strlen($id) < 19)) && is_a((string) $controller, CrudControllerInterface::class, true)) {
      $this->inner->setEntityId($this->uuid($controller::getEntityFqcn(), (int) $id) ?? $id);
    }

    return $this->inner->generateUrl();
  }

  public function __toString(): string
  {
    return $this->generateUrl();
  }

  /** @param class-string $class */
  private function uuid(string $class, int $id): ?string
  {
    $metadata = $this->entityManager->getClassMetadata($class);
    // Almost always loaded already, by the list or the page that shows the link.
    $entity = $this->entityManager->getUnitOfWork()->tryGetById($id, $metadata->rootEntityName);
    if ($entity !== false && in_array(HasUuid::class, class_uses($metadata->getName()), true)) {
      return $entity->getUuid();
    }

    return $this->uuids->uuid($metadata->getTableName(), $id);
  }
}
