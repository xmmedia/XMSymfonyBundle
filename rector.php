<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withParallel()
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
        phpunitMockToStub: true,
        doctrineCodeQuality: true,
        symfonyCodeQuality: true,
        symfonyConfigs: true,
        // no typeDeclarationDocblocks, privatization, naming, namedArgs, instanceOf, earlyReturn,
        // rectorPreset, phpunitCodeQuality, and phpunitNarrowAsserts
    )
    ->withAttributesSets(symfony: true, doctrine: true, phpunit: true)
    ->withComposerBased(doctrine: true, phpunit: true, symfony: true)
    ->withPhpSets()
    ->withImportNames(
        importNames: false,
        importDocBlockNames: false,
        importShortClasses: false,
        removeUnusedImports: true,
    )
    ->withRootFiles()
    ->withPaths([
        __DIR__.'/Command',
        __DIR__.'/DataFixtures',
        __DIR__.'/DataProvider',
        __DIR__.'/DependencyInjection',
        __DIR__.'/Doctrine',
        __DIR__.'/EventSourcing',
        __DIR__.'/EventStore',
        __DIR__.'/EventSubscriber',
        __DIR__.'/Exception',
        __DIR__.'/Infrastructure',
        __DIR__.'/Maker',
        __DIR__.'/Messaging',
        __DIR__.'/Messenger',
        __DIR__.'/Migrations',
        __DIR__.'/Model',
        __DIR__.'/Resources',
        __DIR__.'/Security',
        __DIR__.'/Test',
        __DIR__.'/Tests',
        __DIR__.'/Util',
    ])
    ->withSkip([
        // the skeleton files are templates, not valid PHP
        __DIR__.'/Resources/skeleton',
        // the deprecated aliases for the old Tests\ names of the helpers in Test/ (removed in 3.0)
        ...glob(__DIR__.'/Tests/*.php'),
        // the deprecated alias for the old Util\Tests\ name of Test\AggregateRepositoryFactory (removed in 3.0)
        __DIR__.'/Util/Tests',
        // we may not want the property to have a default value
        Rector\Php74\Rector\Property\RestoreDefaultNullToNullableTypePropertyRector::class,
        // from set "codingStyle"
        Rector\CodingStyle\Rector\Catch_\CatchExceptionNameMatchingTypeRector::class,
        Rector\CodingStyle\Rector\Assign\SplitDoubleAssignRector::class,
        Rector\CodingStyle\Rector\String_\SimplifyQuoteEscapeRector::class,
        // from set "codeQuality"
        // prefer a null check: a type check silently flips to false on another valid type
        Rector\CodeQuality\Rector\If_\ExplicitNullableObjectInstanceRector::class,
        // from set "deadCode"
        Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector::class,
        // the tests pass null on purpose, to show what they're testing (eg testToAddressStringWithNullName)
        Rector\DeadCode\Rector\MethodCall\RemoveNullArgOnNullDefaultParamRector::class => [
            __DIR__.'/Tests',
        ],
        // temporarily disabled because it adds newlines between traits
        Rector\CodingStyle\Rector\ClassLike\NewlineBetweenClassLikeStmtsRector::class,
        // from set "symfony" (composer based, so it uses the installed version, not the lowest supported)
        // keep subscribers: the tests check their priorities & projects register some without autoconfigure
        Rector\Symfony\CodeQuality\Rector\Class_\EventSubscriberToAttributeRector::class,
        // UserInterface requires eraseCredentials() before Symfony 8: remove when dropping Symfony 7
        Rector\Symfony\Symfony80\Rector\Class_\RemoveEraseCredentialsRector::class,
    ])
;
