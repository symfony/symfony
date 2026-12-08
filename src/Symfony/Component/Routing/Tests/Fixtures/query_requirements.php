<?php

namespace Symfony\Component\Routing\Loader\Configurator;

return function (RoutingConfigurator $routes) {
    $routes->add('products', '/index.php')
        ->defaults(['_query' => ['page' => 'products']])
        ->requirements(['_query' => ['page' => 'products|categories']]);

    $routes->import('validpattern.php')
        ->namePrefix('legacy_')
        ->requirements(['_query' => ['app' => 'legacy']]);
};
