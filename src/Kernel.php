<?php

namespace App;

use App\Infrastructure\Doctrine\RemoveDangerousSchemaCommandsPass;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * @return list<string> An array of allowed values for APP_ENV
     */
    private function getAllowedEnvs(): array
    {
        return ['prod', 'dev', 'test'];
    }

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // Interdit physiquement `doctrine:schema:update` et `doctrine:schema:drop`
        // dans cette application : ces commandes détruiraient la structure figée
        // des 15 tables legacy. Preuves relevées dans la classe elle-même.
        $container->addCompilerPass(new RemoveDangerousSchemaCommandsPass());
    }
}
