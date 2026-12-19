<?php

namespace App;

use App\Ai\ConnectorVault;
use App\Doctrine\EncryptedTextType;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function boot(): void
    {
        parent::boot();

        // Doctrine creates its types itself: the sealed columns of a source get the vault here, when used.
        $container = $this->container;
        EncryptedTextType::useVault(static fn (): ConnectorVault => $container->get('app.secret_vault'));
    }
}
