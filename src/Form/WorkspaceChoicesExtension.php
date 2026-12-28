<?php

declare(strict_types=1);

namespace App\Form;

use App\Workspace\Workspace;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Provider\AdminContextProviderInterface;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The collections, sources, captures… offered by the filters of the lists and by the forms that create
 * something, narrowed to the user's workspace. Not on an edit form, which must keep what was chosen, nor
 * when a form is sent: the workspace may have changed in another tab since it was shown.
 */
final class WorkspaceChoicesExtension extends AbstractTypeExtension
{
  public function __construct(
    private readonly Workspace $workspace,
    private readonly AdminContextProviderInterface $context,
    private readonly RequestStack $requests,
  ) {
  }

  public static function getExtendedTypes(): iterable
  {
    return [EntityType::class];
  }

  public function configureOptions(OptionsResolver $resolver): void
  {
    $resolver->addNormalizer('query_builder', function (Options $options, mixed $query): mixed {
      if (!$this->applies()) {
        return $query;
      }
      $query ??= $options['em']->getRepository($options['class'])->createQueryBuilder('e');

      return $query instanceof QueryBuilder ? $this->workspace->restrict($query) : $query;
    });
  }

  private function applies(): bool
  {
    return $this->requests->getMainRequest()?->isMethodSafe() === true
      && ($this->workspace->organization() !== null || $this->workspace->environment() !== null)
      && $this->context->getContext()?->getCrud()?->getCurrentPage() !== Crud::PAGE_EDIT;
  }
}
