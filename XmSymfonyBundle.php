<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;
use Xm\SymfonyBundle\DependencyInjection\Compiler\EmailSuppressionQueryPass;
use Xm\SymfonyBundle\DependencyInjection\Compiler\SessionExpiryPass;
use Xm\SymfonyBundle\DependencyInjection\XmSymfonyExtension;
use Xm\SymfonyBundle\Util\Assert;

class XmSymfonyBundle extends Bundle
{
    /** @var (\Closure(): ?LoggerInterface)|null */
    private ?\Closure $assertLogger = null;

    #[\Override]
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(new EmailSuppressionQueryPass());
        $container->addCompilerPass(new SessionExpiryPass());
    }

    #[\Override]
    public function boot(): void
    {
        parent::boot();

        $container = $this->container;
        // a closure so the logger's only created if it's needed
        $this->assertLogger = static fn (): ?LoggerInterface => $container?->get(XmSymfonyExtension::LOGGER);
        Assert::setDefaultLogger($this->assertLogger);
    }

    #[\Override]
    public function shutdown(): void
    {
        if (null !== $this->assertLogger) {
            Assert::clearDefaultLogger($this->assertLogger);
            $this->assertLogger = null;
        }

        parent::shutdown();
    }
}
