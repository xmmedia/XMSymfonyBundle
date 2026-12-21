<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * This is very similar to to:
 * https://github.com/prooph/event-store-symfony-bundle/blob/master/src/DependencyInjection/Configuration.php#L107.
 */
final class Configuration implements ConfigurationInterface
{
    #[\Override]
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('xm_symfony');
        $rootNode = $treeBuilder->getRootNode();

        $rootNode
            ->children()
                ->append($this->addRepositoriesSection())
                ->append($this->addSessionExpirySection())
                ->append($this->addMaintenanceSection())
                ->append($this->addSentryScrubberSection())
                ->append($this->addPasswordCheckSection())
            ->end();

        return $treeBuilder;
    }

    private function addRepositoriesSection(): NodeDefinition
    {
        $treeBuilder = new TreeBuilder('repositories');
        $repositoriesNode = $treeBuilder->getRootNode();

        $beginsWithAt = static fn (string $v): bool => str_starts_with($v, '@');
        $removeFirstCharacter = static fn (string $v): string => substr($v, 1);

        $repositoriesNode
            ->requiresAtLeastOneElement()
            ->useAttributeAsKey('name')
            ->prototype('array')
            ->children()
                ->scalarNode('repository_class')->end()
                ->scalarNode('aggregate_type')->isRequired()->end()
                ->scalarNode('aggregate_translator')->isRequired()
                    ->beforeNormalization()
                        ->ifTrue($beginsWithAt)
                        ->then($removeFirstCharacter)
                    ->end()
                ->end()
                ->scalarNode('stream_name')->defaultNull()->end()
                ->scalarNode('store')->defaultValue('default')->end()
            ->end();

        return $repositoriesNode;
    }

    private function addSessionExpirySection(): NodeDefinition
    {
        $treeBuilder = new TreeBuilder('session_expiry');
        $sessionExpiryNode = $treeBuilder->getRootNode();

        $sessionExpiryNode
            ->info('Signs out users idle for longer than framework.session.gc_maxlifetime.')
            ->canBeDisabled();

        return $sessionExpiryNode;
    }

    private function addMaintenanceSection(): NodeDefinition
    {
        $treeBuilder = new TreeBuilder('maintenance');
        $maintenanceNode = $treeBuilder->getRootNode();

        $maintenanceNode
            ->info(
                'While the file exists, everyone except the allowed IPs gets a 503 & messenger workers pause.'
                .' Turned on & off with app:maintenance.',
            )
            ->canBeDisabled()
            ->children()
                ->scalarNode('file')
                    ->info('Must survive deploys, eg in var/ when it\'s shared between releases.')
                    ->defaultValue('%kernel.project_dir%/var/maintenance')
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('time_zone')
                    ->info('For reading & showing when it\'s expected to be over. Defaults to PHP\'s.')
                    ->defaultNull()
                ->end()
            ->end();

        return $maintenanceNode;
    }

    private function addSentryScrubberSection(): NodeDefinition
    {
        $treeBuilder = new TreeBuilder('sentry_scrubber');
        $scrubberNode = $treeBuilder->getRootNode();

        $isInvalidRegex = static fn (?string $v): bool => null !== $v && false === @preg_match($v, '');
        $isInvalidSegment = static fn (?string $v): bool => null !== $v && false === @preg_match('~'.$v.'~', '');

        $scrubberNode
            ->info(
                'Replaces tokens in URLs in what\'s sent to Sentry. Set'
                .' Xm\\SymfonyBundle\\Infrastructure\\Sentry\\TokenScrubber as sentry.options.before_send.',
            )
            ->canBeEnabled()
            ->children()
                ->arrayNode('paths')
                    ->info('The path segment after the prefix, eg /activate/{token}.')
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('prefix')
                                ->info('Up to & including the slash before the token, eg "/activate/".')
                                ->isRequired()
                                ->cannotBeEmpty()
                            ->end()
                            ->scalarNode('segment')
                                ->info(
                                    'A regex (without delimiters) the token must match as the whole segment, so other'
                                    .' values after the prefix are kept. Defaults to the whole segment.',
                                )
                                ->defaultNull()
                                ->validate()
                                    ->ifTrue($isInvalidSegment)
                                    ->thenInvalid('The segment %s isn\'t a valid regex.')
                                ->end()
                            ->end()
                            ->scalarNode('replacement')->defaultValue('[Filtered]')->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('query_params')
                    ->info('A query param on one path, eg the "hash" of /login-link.')
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('path')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('param')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('replacement')->defaultValue('[Filtered]')->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('patterns')
                    ->info('Anything else: a regex (with delimiters) & its preg_replace() replacement.')
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('regex')
                                ->isRequired()
                                ->cannotBeEmpty()
                                ->validate()
                                    ->ifTrue($isInvalidRegex)
                                    ->thenInvalid('The regex %s isn\'t valid.')
                                ->end()
                            ->end()
                            ->scalarNode('replacement')->defaultValue('[Filtered]')->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('body_keys')
                    ->info(
                        'Fields in the request body (form fields & JSON at any depth, eg GraphQL variables) whose'
                        .' values are replaced with [Filtered], matched by the whole name, ignoring case. Sentry'
                        .' already filters names containing password, auth, token, key, secret etc, so only list'
                        .' the others, eg a two-factor "code".',
                    )
                    ->scalarPrototype()->cannotBeEmpty()->end()
                ->end()
            ->end();

        return $scrubberNode;
    }

    private function addPasswordCheckSection(): NodeDefinition
    {
        $treeBuilder = new TreeBuilder('password_check');
        $passwordCheckNode = $treeBuilder->getRootNode();

        $passwordCheckNode
            ->info(
                'Limits wrong current passwords per user (Xm\\SymfonyBundle\\Security\\CurrentPasswordChecker),'
                .' with the framework\'s password_check rate limiter. Always on: the code that checks a current'
                .' password needs it.',
            )
            ->addDefaultsIfNotSet()
            ->children()
                ->integerNode('limit')->defaultValue(10)->min(1)->end()
                ->scalarNode('interval')
                    ->info('A relative time of at least a second, eg "15 minutes".')
                    ->defaultValue('15 minutes')
                    ->cannotBeEmpty()
                    // checked here, as the framework only parses it when the limiter's first used (a 500)
                    ->validate()
                        ->ifTrue(static fn (mixed $interval): bool => !self::isInterval($interval))
                        ->thenInvalid('%s isn\'t a relative time of at least a second, eg "15 minutes".')
                    ->end()
                ->end()
            ->end();

        return $passwordCheckNode;
    }

    /**
     * Whether the rate limiter can read it as an interval (as RateLimiterFactory does) & it's at least a second.
     */
    private static function isInterval(mixed $interval): bool
    {
        if (!\is_string($interval)) {
            return false;
        }

        $start = new \DateTimeImmutable('@0');

        try {
            $end = @$start->modify('+'.$interval);
        } catch (\DateMalformedStringException) {
            return false;
        }

        return false !== $end && $end->getTimestamp() - $start->getTimestamp() >= 1;
    }
}
