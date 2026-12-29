<?php

declare(strict_types=1);

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;

$environments = ['all' => true];

return [
    Symfony\Bundle\MonologBundle\MonologBundle::class => $environments,
    FrameworkBundle::class => $environments,
    DoctrineBundle::class => $environments,
    DoctrineMigrationsBundle::class => $environments,
];
