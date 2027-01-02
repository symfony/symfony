<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Find all service tags which are defined, but not used and yield a warning log message.
 *
 * @author Florian Pfitzer <pfitzer@wurzel3.de>
 */
class UnusedTagsPass implements CompilerPassInterface
{
    private const KNOWN_TAGS = [
        '.security.callable_voter',
        '.workflow.attribute',
        'asset_mapper.compiler',
        'assets.package',
        'auto_alias',
        'cache.pool',
        'cache.pool.clearer',
        'cache.taggable',
        'chatter.transport_factory',
        'config_cache.resource_checker',
        'console.argument_value_resolver',
        'console.command',
        'console.command.service_arguments',
        'container.callable_service',
        'container.decoration_order',
        'container.env_var_loader',
        'container.env_var_processor',
        'container.excluded',
        'container.hot_path',
        'container.no_preload',
        'container.preload',
        'container.private',
        'container.remove_if_missing',
        'container.reversible',
        'container.service_locator',
        'container.service_locator_context',
        'container.service_subscriber',
        'container.tracked_for_reset',
        'controller.argument_value_resolver',
        'controller.service_arguments',
        'controller.targeted_value_resolver',
        'data_collector',
        'doctrine.event_listener',
        'doctrine.orm.entity',
        'event_dispatcher.dispatcher',
        'expression_language.compiled',
        'flysystem.storage',
        'form.type',
        'form.type_extension',
        'form.type_guesser',
        'html_sanitizer',
        'http_client.client',
        'json_path.function',
        'json_schema.class_schema_resolver',
        'json_schema.definition_processor',
        'json_schema.parameter_schema_enricher',
        'json_schema.property_schema_enricher',
        'json_schema.property_schema_provider',
        'json_streamer.property_value_transformer',
        'json_streamer.value_object_transformer',
        'json_streamer.value_transformer',
        'kernel.cache_clearer',
        'kernel.cache_warmer',
        'kernel.event_listener',
        'kernel.event_subscriber',
        'kernel.fragment_renderer',
        'kernel.locale_aware',
        'kernel.reset',
        'kernel.test_state',
        'key_management.blind_index',
        'key_management.client',
        'key_management.factory',
        'key_management.flysystem',
        'ldap',
        'lock.factory',
        'mailer.transport_factory',
        'messenger.bus',
        'messenger.message_handler',
        'messenger.middleware',
        'messenger.receiver',
        'messenger.stamp_header_mapper',
        'messenger.transport_factory',
        'mime.mime_type_guesser',
        'monolog.logger',
        'notifier.channel',
        'object_mapper.condition_callable',
        'object_mapper.transform_callable',
        'property_info.access_extractor',
        'property_info.constructor_extractor',
        'property_info.initializable_extractor',
        'property_info.list_extractor',
        'property_info.name_extractor',
        'property_info.type_extractor',
        'property_info.warmup_class_provider',
        'proxy',
        'rate_limiter',
        'remote_event.consumer',
        'routing.condition_service',
        'routing.controller',
        'routing.expression_language_function',
        'routing.expression_language_provider',
        'routing.loader',
        'routing.route_loader',
        'scheduler.one_time_task',
        'scheduler.schedule_provider',
        'scheduler.task',
        'security.access_token_handler.oidc.encryption_algorithm',
        'security.access_token_handler.oidc.signature_algorithm',
        'security.authenticator.login_linker',
        'security.expression_language_provider',
        'security.remember_me_handler',
        'security.voter',
        'serializer',
        'serializer.encoder',
        'serializer.normalizer',
        'serializer.warmup_class_provider',
        'texter.transport_factory',
        'translation.dumper',
        'translation.extractor',
        'translation.extractor.visitor',
        'translation.loader',
        'translation.provider_factory',
        'twig.extension',
        'twig.loader',
        'twig.runtime',
        'validator.attribute_metadata',
        'validator.auto_mapper',
        'validator.constraint_validator',
        'validator.group_provider',
        'validator.initializer',
        'validator.warmup_class_provider',
        'workflow',
    ];

    public function process(ContainerBuilder $container): void
    {
        $tags = array_unique(array_merge($container->findTags(), self::KNOWN_TAGS));

        foreach ($container->findUnusedTags() as $tag) {
            // skip known tags
            if (\in_array($tag, self::KNOWN_TAGS, true)) {
                continue;
            }

            // check for typos
            $candidates = [];
            foreach ($tags as $definedTag) {
                if ($definedTag === $tag) {
                    continue;
                }

                if (str_contains($definedTag, $tag) || levenshtein($tag, $definedTag) <= \strlen($tag) / 3) {
                    $candidates[] = $definedTag;
                }
            }

            $services = array_keys($container->findTaggedServiceIds($tag));
            $message = \sprintf('Tag "%s" was defined on service(s) "%s", but was never used.', $tag, implode('", "', $services));
            if ($candidates) {
                $message .= \sprintf(' Did you mean "%s"?', implode('", "', $candidates));
            }

            $container->log($this, $message);
        }
    }
}
