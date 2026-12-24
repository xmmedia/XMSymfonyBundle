<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Tests\DependencyInjection;

use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Xm\SymfonyBundle\Security\CurrentPasswordChecker;
use Xm\SymfonyBundle\Test\BaseTestCase;
use Xm\SymfonyBundle\XmSymfonyBundle;

/**
 * The password_check rate limiter the extension prepends, built by the framework itself: the limiter's service ID &
 * lock factory have to match what the framework makes from that config, which the extension's own tests can't show.
 */
class PasswordCheckContainerTest extends BaseTestCase
{
    private string $dir;
    private Kernel $kernel;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/xm_symfony_password_check_'.bin2hex(random_bytes(4));
        $this->kernel = $this->kernel();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        new Filesystem()->remove($this->dir);

        parent::tearDown();
    }

    public function testTheCheckerGetsTheFrameworksPasswordCheckLimiter(): void
    {
        $this->kernel->boot();

        $container = $this->kernel->getContainer();

        $this->assertInstanceOf(CurrentPasswordChecker::class, $container->get(CurrentPasswordChecker::class));
        $limiter = $container->get('limiter.password_check');
        $this->assertInstanceOf(RateLimiterFactoryInterface::class, $limiter);
        // the framework builds the limiter from the prepended config, so a bad option would throw here
        $this->assertTrue($limiter->create('user')->consume(0)->isAccepted());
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
                // the security bundle's, which the checker needs
                $container->services()->set(UserPasswordHasherInterface::class)->synthetic();
            }

            #[\Override]
            public function process(ContainerBuilder $container): void
            {
                // only the checker: the bundle's other services need bundles this kernel doesn't have
                foreach ($container->getDefinitions() as $id => $definition) {
                    $isBundles = str_contains($id, 'Xm\\SymfonyBundle\\')
                        || str_starts_with($definition->getClass() ?? '', 'Xm\\SymfonyBundle\\');
                    if ($isBundles && CurrentPasswordChecker::class !== $id) {
                        $container->removeDefinition($id);
                    }
                }
                $container->getDefinition(CurrentPasswordChecker::class)->setPublic(true);
                // whichever the framework made it: a missing one fails the test here
                if ($container->hasAlias('limiter.password_check')) {
                    $container->getAlias('limiter.password_check')->setPublic(true);
                } else {
                    $container->getDefinition('limiter.password_check')->setPublic(true);
                }
            }

            #[\Override]
            public function boot(): void
            {
                parent::boot();
                $this->getContainer()->set(UserPasswordHasherInterface::class, \Mockery::mock(UserPasswordHasherInterface::class));
            }
        };
    }
}
