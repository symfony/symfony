<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\Bundle\WebProfilerBundle\EventListener\WebDebugToolbarListener;

return static function (ContainerConfigurator $container): void {
    $container->services()

        ->set('web_profiler.debug_toolbar', WebDebugToolbarListener::class)
            ->args([
                lazy_proxy('twig'),
                param('web_profiler.debug_toolbar.intercept_redirects'),
                param('web_profiler.debug_toolbar.mode'),
                service('router')->ignoreOnInvalid(),
                abstract_arg('paths that should be excluded from the AJAX requests shown in the toolbar'),
                service('web_profiler.csp.handler'),
                service('data_collector.dump')->ignoreOnInvalid(),
                abstract_arg('whether to replace toolbar on AJAX requests or not'),
            ])
            ->tag('kernel.event_subscriber')
    ;
};
