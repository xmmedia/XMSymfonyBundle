<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Tests\DependencyInjection;

use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\Kernel;
use Xm\SymfonyBundle\Test\BaseTestCase;
use Xm\SymfonyBundle\Util\Assert;
use Xm\SymfonyBundle\XmSymfonyBundle;

/**
 * The app's logger the bundle gives to Assert when it boots, from a container built by the framework.
 */
class AssertLoggerContainerTest extends BaseTestCase
{
    private string $dir;
    private Kernel $kernel;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/xm_symfony_assert_logger_'.bin2hex(random_bytes(4));
        $this->kernel = $this->kernel();
        $this->kernel->boot();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        new Filesystem()->remove($this->dir);

        parent::tearDown();
    }

    public function testAssertUsesTheAppsLogger(): void
    {
        $logger = $this->logger(1);
        $this->kernel->getContainer()->set('app.logger', $logger);

        $this->checkPasswordWhenUnavailable();
    }

    public function testAssertUsesThePassedLoggerInstead(): void
    {
        $this->kernel->getContainer()->set('app.logger', $this->logger(0));

        $this->checkPasswordWhenUnavailable($this->logger(1));
    }

    public function testAssertDoesNotKeepTheLoggerAfterShutdown(): void
    {
        $this->kernel->getContainer()->set('app.logger', $this->logger(0));
        $this->kernel->shutdown();

        $this->checkPasswordWhenUnavailable();
    }

    public function testAssertKeepsTheLoggerOfAKernelBootedLater(): void
    {
        $this->kernel->getContainer()->set('app.logger', $this->logger(0));

        $laterKernel = $this->kernel();
        $laterKernel->boot();

        try {
            $laterKernel->getContainer()->set('app.logger', $this->logger(1));
            $this->kernel->shutdown();

            $this->checkPasswordWhenUnavailable();
        } finally {
            $laterKernel->shutdown();
        }
    }

    private function checkPasswordWhenUnavailable(?LoggerInterface $logger = null): void
    {
        $httpClient = new MockHttpClient([new MockResponse('', ['http_code' => 503])]);

        Assert::compromisedPassword($this->faker()->password(), $httpClient, $logger);

        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    private function logger(int $errors): LoggerInterface
    {
        $logger = \Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();
        $logger->shouldReceive('error')
            ->times($errors);

        return $logger;
    }

    private function kernel(): Kernel
    {
        return new class('test', false, $this->dir) extends Kernel implements CompilerPassInterface {
            use MicroKernelTrait;

            public function __construct(string $environment, bool $debug, private readonly string $dir)
            {
                parent::__construct($environment, $debug);
            }

            #[\Override]
            public function registerBundles(): iterable
            {
                return [new FrameworkBundle(), new XmSymfonyBundle()];
            }

            #[\Override]
            public function getProjectDir(): string
            {
                return $this->dir;
            }

            protected function configureContainer(ContainerConfigurator $container): void
            {
                $container->extension('framework', [
                    'secret' => 'test',
                    'test'   => true,
                    'lock'   => 'flock://'.$this->dir.'/lock',
                ]);
                // private, like Monolog's
                $container->services()->set('app.logger', LoggerInterface::class)->synthetic();
                $container->services()->alias('logger', 'app.logger');
            }

            #[\Override]
            public function process(ContainerBuilder $container): void
            {
                // the bundle's services need bundles this kernel doesn't have
                foreach ($container->getDefinitions() as $id => $definition) {
                    if (
                        str_contains($id, 'Xm\\SymfonyBundle\\')
                        || str_starts_with($definition->getClass() ?? '', 'Xm\\SymfonyBundle\\')
                    ) {
                        $container->removeDefinition($id);
                    }
                }
            }
        };
    }
}
