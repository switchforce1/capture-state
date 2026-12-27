<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\Source;

final class SourceFactory
{
    /** @param string|null $label the copy's label, in the user's language; defaults to "Copy of <label>" */
    public function duplicate(Source $source, ?string $label = null): Source
    {
        $duplicate = (new Source())
            ->setLabel($label ?? sprintf('Copy of %s', $source->getLabel()))
            ->setTypeCode((string) $source->getTypeCode())
            ->setUrl($source->getUrl())
            ->setMethod($source->getMethod() ?? 'GET')
            ->setHeaders($source->getHeaders())
            ->setCookies($source->getCookies())
            ->setQuery($source->getQuery())
            ->setBody($source->getBody())
            ->setOptions($source->getOptions())
            ->setComparisonRules($source->getComparisonRules())
            ->setResponseSchema($source->getResponseSchema())
            ->setSourceGroup($source->getSourceGroup());

        // A copy, secrets included, is never seen by more people than the source.
        $duplicate
            ->restrictVisibility($source->getVisibility(), ...$source->getVisibilityTeams())
            ->restrictEditing($source->getEditing(), ...$source->getEditingTeams());
        $duplicate->setFolder($source->getFolder());

        foreach ($source->getTags() as $tag) {
            $duplicate->addTag($tag);
        }

        return $duplicate;
    }
}
