<?php

declare(strict_types=1);

return [
    Symfony\Bundle\FrameworkBundle\FrameworkBundle::class => ['all' => true],
    Symfony\Bundle\SecurityBundle\SecurityBundle::class => ['all' => true],
    Symfony\Bundle\TwigBundle\TwigBundle::class => ['all' => true],
    Doctrine\Bundle\DoctrineBundle\DoctrineBundle::class => ['all' => true],

    // The engine. Comes from the Composer package, never edited here.
    Xplaya\Core\XplayaCoreBundle::class => ['all' => true],

    // Everything specific to THIS client/vertical.
    App\Custom\CustomBundle::class => ['all' => true],
];
