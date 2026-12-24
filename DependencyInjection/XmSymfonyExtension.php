<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\DependencyInjection;

use Doctrine\Migrations\Version\Comparator;
use Monolog\Handler\AbstractProcessingHandler;
use Sentry\Event;
use Symfony\Bundle\MakerBundle\MakerBundle;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Xm\SymfonyBundle\Command\MaintenanceCommand;
use Xm\SymfonyBundle\EventListener\ScheduledJobLogListener;
use Xm\SymfonyBundle\EventListener\WorkerLogListener;
use Xm\SymfonyBundle\EventSubscriber\MaintenanceSubscriber;
use Xm\SymfonyBundle\EventSubscriber\MaintenanceWorkerSubscriber;
use Xm\SymfonyBundle\EventSubscriber\SessionExpirySubscriber;
use Xm\SymfonyBundle\Infrastructure\Logger\ScheduledJobLogHandler;
use Xm\SymfonyBundle\Infrastructure\Sentry\TokenScrubber;
use Xm\SymfonyBundle\Infrastructure\Service\MaintenanceGate;
use Xm\SymfonyBundle\Infrastructure\Service\MaintenanceMode;
use Xm\SymfonyBundle\Infrastructure\Service\MaintenancePage;
use Xm\SymfonyBundle\Maker\AggregateRootMaker;
use Xm\SymfonyBundle\Migrations\VersionComparator;
use Xm\SymfonyBundle\Security\CurrentPasswordChecker;
use Xm\SymfonyBundle\Security\SessionExpiry;

class XmSymfonyExtension extends Extension implements PrependExtensionInterface
{
    public const string PASSWORD_CHECK_LIMITER = 'password_check';
    public const string LOGGER = 'xm_symfony.logger';

    /**
     * Adds the password_check rate limiter to the framework's config.
     */
    #[\Override]
    public function prepend(ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(
            new Configuration(),
            $container->getExtensionConfig($this->getAlias()),
        );
        $container->prependExtensionConfig('framework', [
            'rate_limiter' => [
                self::PASSWORD_CHECK_LIMITER => [
                    'policy'     => 'sliding_window',
                    'limit'      => $config['password_check']['limit'],
                    'interval'   => $config['password_check']['interval'],
                    // not auto, which is no lock when there's no lock.factory: requests sent at the same time could
                    // then all read the same count & get through
                    'lock_factory' => 'lock.factory',
                ],
            ],
        ]);
    }

    #[\Override]
    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new YamlFileLoader(
            $container,
            new FileLocator(__DIR__.'/../Resources/config'),
        );
        $loader->load('services.yaml');

        // public so the bundle can get it from the container for Assert, which is static
        $container->setAlias(self::LOGGER, 'logger')
            ->setPublic(true);

        $config = $this->processConfiguration(
            $this->getConfiguration($configs, $container),
            $configs,
        );

        if (!empty($config['repositories'])) {
            $this->loadRepositories($config, $container);
        }

        if ($config['session_expiry']['enabled']) {
            $this->loadSessionExpiry($container);
        }

        if ($config['maintenance']['enabled']) {
            $this->loadMaintenance($config['maintenance'], $container);
        }

        if ($config['sentry_scrubber']['enabled']) {
            $this->loadSentryScrubber($config['sentry_scrubber'], $container);
        }

        $this->loadPasswordCheck($container);

        // maker-bundle is usually a dev dependency, so it's missing from a --no-dev install
        if (class_exists(MakerBundle::class)) {
            $container->register(AggregateRootMaker::class)
                ->setAutowired(true)
                ->setAutoconfigured(true);
        }

        // logs the Messenger workers starting, stopping & handling messages to the worker channel
        $container->register(WorkerLogListener::class)
            ->setAutowired(true)
            ->setAutoconfigured(true);

        // writes each scheduled job's runs to its own file, so only with Monolog & the Scheduler
        if (class_exists(AbstractProcessingHandler::class)) {
            $container->register(ScheduledJobLogHandler::class)
                ->setAutowired(true);
        }
        if (class_exists(PreRunEvent::class)) {
            $container->register(ScheduledJobLogListener::class)
                ->setAutowired(true)
                ->setAutoconfigured(true);
        }

        // for doctrine_migrations.services, so only when doctrine/migrations is installed
        if (interface_exists(Comparator::class)) {
            $container->register(VersionComparator::class);
        }
    }

    private function loadMaintenance(array $config, ContainerBuilder $container): void
    {
        $container->register(MaintenanceMode::class)
            ->setArgument('$file', $config['file']);

        $container->register(MaintenanceGate::class)
            ->setAutowired(true);

        $container->register(MaintenancePage::class)
            ->setAutowired(true)
            ->setArgument('$timeZone', $config['time_zone']);

        $container->register(MaintenanceSubscriber::class)
            ->setAutowired(true)
            ->setAutoconfigured(true);

        $container->register(MaintenanceWorkerSubscriber::class)
            ->setAutowired(true)
            ->setAutoconfigured(true)
            // only exists when messenger is enabled
            ->setArgument(
                '$restartSignalCachePool',
                new Reference('cache.messenger.restart_workers_signal', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            );

        $container->register(MaintenanceCommand::class)
            ->setAutowired(true)
            ->setAutoconfigured(true)
            ->setArgument('$timeZone', $config['time_zone']);
    }

    private function loadSentryScrubber(array $config, ContainerBuilder $container): void
    {
        if (!class_exists(Event::class)) {
            throw new \LogicException(
                'xm_symfony.sentry_scrubber needs sentry/sentry: composer require sentry/sentry.',
            );
        }

        $container->register(TokenScrubber::class)
            ->setArguments([
                $config['paths'],
                $config['query_params'],
                $config['patterns'],
                array_values(array_unique($config['body_keys'])),
            ]);
    }

    private function loadPasswordCheck(ContainerBuilder $container): void
    {
        $container->register(CurrentPasswordChecker::class)
            ->setAutowired(true)
            ->setArgument('$passwordCheckLimiter', new Reference('limiter.'.self::PASSWORD_CHECK_LIMITER));
    }

    private function loadSessionExpiry(ContainerBuilder $container): void
    {
        $container->register(SessionExpiry::class)
            ->setAutowired(true);

        $container->register(SessionExpirySubscriber::class)
            ->setAutowired(true)
            ->setAutoconfigured(true);
    }

    private function loadRepositories(
        array $config,
        ContainerBuilder $container,
    ): void {
        if (!empty($config['repositories'])) {
            foreach ($config['repositories'] as $repositoryName => $repositoryConfig) {
                $repositoryClass = $repositoryConfig['repository_class'] ?? $repositoryName;
                $eventStoreId = 'prooph_event_store.'.$repositoryConfig['store'];

                if (!class_exists($repositoryClass)) {
                    throw new \RuntimeException(\sprintf('You must configure the class of repository "%s" either by configuring the \'repository_class\' key or by directly using the FQCN as the repository key.', $repositoryClass));
                }

                $container
                    ->setDefinition(
                        $repositoryName,
                        new ChildDefinition(\Xm\SymfonyBundle\EventSourcing\Aggregate\AggregateRepository::class),
                    )
                    ->setArguments(
                        [
                            $repositoryClass,
                            new Reference($eventStoreId),
                            $repositoryConfig['aggregate_type'],
                            new Reference($repositoryConfig['aggregate_translator']),
                            $repositoryConfig['stream_name'],
                        ],
                    );
            }
        }
    }
}
