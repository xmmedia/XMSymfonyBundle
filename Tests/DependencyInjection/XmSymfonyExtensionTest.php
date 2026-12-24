<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Tests\DependencyInjection;

use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Xm\SymfonyBundle\Command\MaintenanceCommand;
use Xm\SymfonyBundle\DependencyInjection\XmSymfonyExtension;
use Xm\SymfonyBundle\EventListener\ScheduledJobLogListener;
use Xm\SymfonyBundle\EventListener\WorkerLogListener;
use Xm\SymfonyBundle\EventStore\EventStoreMessengerPlugin;
use Xm\SymfonyBundle\EventSubscriber\MaintenanceSubscriber;
use Xm\SymfonyBundle\EventSubscriber\MaintenanceWorkerSubscriber;
use Xm\SymfonyBundle\EventSubscriber\SessionExpirySubscriber;
use Xm\SymfonyBundle\Infrastructure\Logger\ScheduledJobLogHandler;
use Xm\SymfonyBundle\Infrastructure\Sentry\TokenScrubber;
use Xm\SymfonyBundle\Infrastructure\Service\MaintenanceGate;
use Xm\SymfonyBundle\Infrastructure\Service\MaintenanceMode;
use Xm\SymfonyBundle\Infrastructure\Service\MaintenancePage;
use Xm\SymfonyBundle\Infrastructure\Service\ProjectionRunner;
use Xm\SymfonyBundle\Infrastructure\Stripe\StripeWebhookIps;
use Xm\SymfonyBundle\Maker\AggregateRootMaker;
use Xm\SymfonyBundle\Security\CurrentPasswordChecker;
use Xm\SymfonyBundle\Security\SessionExpiry;
use Xm\SymfonyBundle\Test\BaseTestCase;

class XmSymfonyExtensionTest extends BaseTestCase
{
    public function testSessionExpiryEnabledByDefault(): void
    {
        $container = $this->load([]);

        $this->assertTrue($container->getDefinition(SessionExpiry::class)->isAutowired());

        $subscriber = $container->getDefinition(SessionExpirySubscriber::class);
        $this->assertTrue($subscriber->isAutowired());
        $this->assertTrue($subscriber->isAutoconfigured());
    }

    public function testSessionExpiryDisabled(): void
    {
        $container = $this->load(['session_expiry' => false]);

        $this->assertFalse($container->hasDefinition(SessionExpiry::class));
        $this->assertFalse($container->hasDefinition(SessionExpirySubscriber::class));
    }

    public function testMaintenanceEnabledByDefault(): void
    {
        $container = $this->load([]);

        $this->assertSame(
            '%kernel.project_dir%/var/maintenance',
            $container->getDefinition(MaintenanceMode::class)->getArgument('$file'),
        );

        foreach ([MaintenanceSubscriber::class, MaintenanceWorkerSubscriber::class, MaintenanceCommand::class] as $id) {
            $definition = $container->getDefinition($id);
            $this->assertTrue($definition->isAutowired());
            $this->assertTrue($definition->isAutoconfigured());
        }

        $this->assertTrue($container->hasDefinition(MaintenanceGate::class));
        $this->assertNull($container->getDefinition(MaintenancePage::class)->getArgument('$timeZone'));
    }

    public function testMaintenanceConfigured(): void
    {
        $container = $this->load([
            'maintenance' => ['file' => '/tmp/maintenance', 'time_zone' => 'America/Edmonton'],
        ]);

        $this->assertSame('/tmp/maintenance', $container->getDefinition(MaintenanceMode::class)->getArgument('$file'));
        $this->assertSame(
            'America/Edmonton',
            $container->getDefinition(MaintenancePage::class)->getArgument('$timeZone'),
        );
        $this->assertSame(
            'America/Edmonton',
            $container->getDefinition(MaintenanceCommand::class)->getArgument('$timeZone'),
        );
    }

    public function testMaintenanceDisabled(): void
    {
        $container = $this->load(['maintenance' => false]);

        $this->assertFalse($container->hasDefinition(MaintenanceMode::class));
        $this->assertFalse($container->hasDefinition(MaintenanceSubscriber::class));
        $this->assertFalse($container->hasDefinition(MaintenanceGate::class));
        $this->assertFalse($container->hasDefinition(MaintenanceWorkerSubscriber::class));
        $this->assertFalse($container->hasDefinition(MaintenanceCommand::class));
    }

    public function testAggregateRootMakerRegisteredWithMakerBundle(): void
    {
        $definition = $this->load([])->getDefinition(AggregateRootMaker::class);

        $this->assertTrue($definition->isAutowired());
        $this->assertTrue($definition->isAutoconfigured());
    }

    public function testSentryScrubberNotRegisteredByDefault(): void
    {
        $this->assertFalse($this->load([])->hasDefinition(TokenScrubber::class));
    }

    public function testSentryScrubberRegistered(): void
    {
        $paths = ['activate' => ['prefix' => '/activate/']];
        $queryParams = ['login_link' => ['path' => '/login-link', 'param' => 'hash']];

        $container = $this->load([
            'sentry_scrubber' => ['paths' => $paths, 'query_params' => $queryParams, 'body_keys' => ['code', 'code']],
        ]);
        $container->getDefinition(TokenScrubber::class)->setPublic(true);
        // the framework's, for the xm_symfony.logger alias
        $container->register('logger', NullLogger::class);
        $container->compile(true);

        $scrubber = $container->get(TokenScrubber::class);
        $this->assertInstanceOf(TokenScrubber::class, $scrubber);
        $this->assertSame('/activate/[Filtered]', $scrubber->scrub('/activate/abc'));
        $this->assertSame('/login-link?hash=[Filtered]', $scrubber->scrub('/login-link?hash=abc'));
        $this->assertSame(['code'], $container->getDefinition(TokenScrubber::class)->getArgument(3));
    }

    public function testWorkerAndSchedulerLoggingRegistered(): void
    {
        $container = $this->load([]);

        $this->assertTrue($container->hasDefinition(WorkerLogListener::class));
        $this->assertTrue($container->getDefinition(WorkerLogListener::class)->isAutoconfigured());
        $this->assertTrue($container->hasDefinition(ScheduledJobLogListener::class));
        $this->assertTrue($container->hasDefinition(ScheduledJobLogHandler::class));
    }

    public function testEventStoreMessengerPluginPublishesOnTheEventBus(): void
    {
        $plugin = $this->load([])->getDefinition(EventStoreMessengerPlugin::class);

        $this->assertTrue($plugin->hasTag('prooph_event_store.plugin'));
        $this->assertSame('messenger.bus.events', (string) $plugin->getArgument('$eventBus'));
    }

    public function testProjectionRunnerRegistered(): void
    {
        $runner = $this->load([])->getDefinition(ProjectionRunner::class);

        $this->assertTrue($runner->isAutowired());
        $this->assertSame(
            [
                '$projectionsManager'                     => 'prooph_event_store.projection_manager.app',
                '$projectionManagerForProjectionsLocator' => 'prooph_event_store.projection_manager_for_projections_locator',
                '$projectionsLocator'                     => 'prooph_event_store.projections_locator',
                '$projectionReadModelLocator'             => 'prooph_event_store.projection_read_models_locator',
            ],
            array_map(strval(...), $runner->getArguments()),
        );
    }

    public function testStripeWebhookIpsRegistered(): void
    {
        $container = $this->load([]);

        $this->assertTrue($container->getDefinition(StripeWebhookIps::class)->isAutowired());
    }

    public function testPasswordCheckRegisteredByDefault(): void
    {
        $container = $this->load([]);

        $checker = $container->getDefinition(CurrentPasswordChecker::class);
        $this->assertTrue($checker->isAutowired());
        $this->assertSame('limiter.password_check', (string) $checker->getArgument('$passwordCheckLimiter'));
    }

    public function testPasswordCheckAddsTheRateLimiter(): void
    {
        $container = new ContainerBuilder();
        $container->prependExtensionConfig('xm_symfony', ['password_check' => ['limit' => 3]]);

        new XmSymfonyExtension()->prepend($container);

        $this->assertSame(
            [
                [
                    'rate_limiter' => [
                        'password_check' => [
                            'policy'       => 'sliding_window',
                            'limit'        => 3,
                            'interval'     => '15 minutes',
                            'lock_factory' => 'lock.factory',
                        ],
                    ],
                ],
            ],
            $container->getExtensionConfig('framework'),
        );
    }

    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();

        new XmSymfonyExtension()->load([$config], $container);

        return $container;
    }
}
