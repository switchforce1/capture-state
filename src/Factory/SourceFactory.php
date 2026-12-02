<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\Source;

final class SourceFactory
{
    public function duplicate(Source $source): Source
    {
        $duplicate = (new Source())
            ->setLabel(sprintf('Copy of %s', $source->getLabel()))
            ->setTypeCode((string) $source->getTypeCode())
            ->setUrl($source->getUrl())
            ->setMethod($source->getMethod() ?? 'GET')
            ->setHeaders($source->getHeaders())
            ->setCookies($source->getCookies())
            ->setQuery($source->getQuery())
            ->setBody($source->getBody())
            ->setOptions($source->getOptions())
            ->setSourceGroup($source->getSourceGroup());

        foreach ($source->getTags() as $tag) {
            $duplicate->addTag($tag);
        }

        return $duplicate;
    }
}
