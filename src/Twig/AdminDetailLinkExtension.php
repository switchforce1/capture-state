<?php

declare(strict_types=1);

namespace App\Twig;

use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Registry\AdminControllerRegistryInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Links any entity to its admin detail page, so the detail pages can show
 * related records as clickable chips.
 */
final class AdminDetailLinkExtension extends AbstractExtension
{
  public function __construct(
    private readonly AdminControllerRegistryInterface $controllers,
    private readonly AdminUrlGeneratorInterface $urlGenerator,
    private readonly EntityManagerInterface $entityManager,
  ) {
  }

  public function getFunctions(): array
  {
    return [new TwigFunction('cs_detail_url', $this->detailUrl(...))];
  }

  public function detailUrl(mixed $entity): ?string
  {
    if (!is_object($entity) || $this->entityManager->getMetadataFactory()->isTransient($entity::class)) {
      return null;
    }

    $metadata = $this->entityManager->getClassMetadata($entity::class);
    $controller = $this->controllers->findCrudControllerByEntity($metadata->getName());
    $identifier = $metadata->getIdentifierValues($entity);
    if ($controller === null || count($identifier) !== 1) {
      return null;
    }

    return $this->urlGenerator
      ->unsetAll()
      ->setController($controller)
      ->setAction(Action::DETAIL)
      ->setEntityId(current($identifier))
      ->generateUrl();
  }
}
