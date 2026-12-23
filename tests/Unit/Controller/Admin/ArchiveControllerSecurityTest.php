<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Tests\Unit\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use FOS\RestBundle\View\ViewHandlerInterface;
use Manuxi\SuluArchiveBundle\Controller\Admin\ArchiveController;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\CreatedEvent;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\PublishedEvent;
use Manuxi\SuluArchiveBundle\Entity\Archive;
use Manuxi\SuluArchiveBundle\Entity\ArchiveDimensionContent;
use Manuxi\SuluArchiveBundle\ListBuilder\DoctrineListRepresentationFactory;
use Manuxi\SuluArchiveBundle\Repository\ArchiveRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sulu\Bundle\ActivityBundle\Application\Collector\DomainEventCollectorInterface;
use Sulu\Bundle\SecurityBundle\EventListener\SuluSecurityListener;
use Sulu\Bundle\TrashBundle\Application\TrashManager\TrashManagerInterface;
use Sulu\Component\Rest\Exception\MissingParameterException;
use Sulu\Component\Rest\ListBuilder\Doctrine\DoctrineListBuilderFactoryInterface;
use Sulu\Component\Rest\ListBuilder\Metadata\FieldDescriptorFactoryInterface;
use Sulu\Component\Rest\RestHelperInterface;
use Sulu\Component\Security\Authorization\PermissionTypes;
use Sulu\Component\Security\Authorization\SecurityCheckerInterface;
use Sulu\Component\Security\Authorization\SecurityCondition;
use Sulu\Component\Security\SecuredControllerInterface;
use Sulu\Content\Application\ContentManager\ContentManagerInterface;
use Sulu\Content\Application\ContentWorkflow\ContentWorkflowInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class ArchiveControllerSecurityTest extends TestCase
{
    /** @var list<array{string, string|null, string}> security context, locale, permission */
    private array $checks = [];

    /** @var list<string> */
    private array $calls = [];

    private ContentManagerInterface&MockObject $contentManager;

    private ContentWorkflowInterface&MockObject $contentWorkflow;

    private Archive $archive;

    public function testControllerIsSecuredWithTheArchiveContext(): void
    {
        $controller = $this->createController();

        $this->assertInstanceOf(SecuredControllerInterface::class, $controller);
        $this->assertSame(Archive::SECURITY_CONTEXT, $controller->getSecurityContext());
        $this->assertSame('de', $controller->getLocale(new Request(['locale' => 'de'])));

        $request = new Request();
        $request->setLocale('en');
        $this->assertSame('en', $controller->getLocale($request));
    }

    public function testSuluSecurityListenerChecksTheArchiveContextForEveryAction(): void
    {
        $cases = [
            ['GET', 'cgetAction', PermissionTypes::VIEW],
            ['GET', 'getAction', PermissionTypes::VIEW],
            ['GET', 'getVersionsAction', PermissionTypes::VIEW],
            ['POST', 'postAction', PermissionTypes::ADD],
            ['PUT', 'putAction', PermissionTypes::EDIT],
            ['POST', 'postTriggerAction', PermissionTypes::EDIT],
            ['DELETE', 'deleteAction', PermissionTypes::DELETE],
        ];

        $controller = $this->createController();
        $listener = new SuluSecurityListener($this->createSecurityChecker());

        foreach ($cases as [$method, $action, $permission]) {
            $this->checks = [];
            $request = Request::create('/admin/api/archives?locale=de', $method);

            $listener->onKernelController(new ControllerEvent(
                $this->createStub(HttpKernelInterface::class),
                [$controller, $action],
                $request,
                HttpKernelInterface::MAIN_REQUEST
            ));

            $this->assertSame([[Archive::SECURITY_CONTEXT, 'de', $permission]], $this->checks, $action);
        }
    }

    public function testPublishUnpublishAndRemoveDraftTriggersRequireLive(): void
    {
        foreach (['publish', 'unpublish', 'remove_draft'] as $action) {
            $controller = $this->createController(denied: [PermissionTypes::LIVE]);
            $this->contentWorkflow->expects($this->never())->method('apply');

            try {
                $controller->postTriggerAction(new Request(['action' => $action, 'locale' => 'de']), 'uuid-1');
                $this->fail('Expected AccessDeniedException for action ' . $action);
            } catch (AccessDeniedException) {
            }

            $this->assertSame([[Archive::SECURITY_CONTEXT, 'de', PermissionTypes::LIVE]], $this->checks, $action);
        }
    }

    public function testPublishTriggerWithLivePermissionIsApplied(): void
    {
        $controller = $this->createController();
        $this->contentWorkflow->expects($this->once())->method('apply');

        $response = $controller->postTriggerAction(new Request(['action' => 'publish', 'locale' => 'de']), 'uuid-1');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([[Archive::SECURITY_CONTEXT, 'de', PermissionTypes::LIVE]], $this->checks);
    }

    public function testRestoreNeedsNoExtraPermission(): void
    {
        $controller = $this->createController(denied: [PermissionTypes::LIVE]);
        $this->contentManager->method('copy')->willReturn(new ArchiveDimensionContent($this->archive));

        $controller->postTriggerAction(
            new Request(['action' => 'restore', 'locale' => 'de', 'version' => '1']),
            'uuid-1'
        );

        $this->assertSame([], $this->checks);
    }

    /**
     * @return array<string, array{string, string[]}>
     */
    public static function destLocalesProvider(): array
    {
        return [
            'one locale' => ['en', ['en']],
            'comma separated, as the Sulu admin sends a list' => ['en,fr', ['en', 'fr']],
            'spaces and empty entries' => [' en , ,fr,', ['en', 'fr']],
            'a locale listed twice' => ['en,fr,en', ['en', 'fr']],
        ];
    }

    /**
     * copy_locale reads the source and writes into the target locales: the listener only checks the locale
     * of the request.
     *
     * @param string[] $expectedLocales
     */
    #[DataProvider('destLocalesProvider')]
    public function testCopyLocaleCopiesIntoEveryTargetLocale(string $dest, array $expectedLocales): void
    {
        $controller = $this->createController(denied: [PermissionTypes::LIVE]);

        $copies = [];
        $this->contentManager->method('copy')->willReturnCallback(
            function ($source, array $sourceAttributes, $target, array $targetAttributes) use (&$copies) {
                $copies[] = [$sourceAttributes['locale'], $targetAttributes['locale']];
                $this->calls[] = 'copy';

                return new ArchiveDimensionContent($this->archive);
            }
        );

        $response = $controller->postTriggerAction(
            new Request(['action' => 'copy_locale', 'locale' => 'de', 'src' => 'de', 'dest' => $dest]),
            'uuid-1'
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            \array_map(static fn (string $locale): array => ['de', $locale], $expectedLocales),
            $copies
        );
        $this->assertSame(
            [
                [Archive::SECURITY_CONTEXT, 'de', PermissionTypes::VIEW],
                ...\array_map(
                    static fn (string $locale): array => [Archive::SECURITY_CONTEXT, $locale, PermissionTypes::EDIT],
                    $expectedLocales
                ),
            ],
            $this->checks
        );
        // one flush after all copies
        $this->assertSame([...\array_fill(0, \count($expectedLocales), 'copy'), 'flush'], $this->calls);
    }

    public function testCopyLocaleAnswersWithTheContentOfTheRequestLocale(): void
    {
        $controller = $this->createController(resolves: false);
        $this->contentManager->method('copy')->willReturn(new ArchiveDimensionContent($this->archive));

        $resolved = [];
        $this->contentManager->method('resolve')->willReturnCallback(
            function ($resource, array $attributes) use (&$resolved) {
                $resolved[] = $attributes['locale'];

                return new ArchiveDimensionContent($this->archive);
            }
        );

        $controller->postTriggerAction(
            new Request(['action' => 'copy_locale', 'locale' => 'de', 'src' => 'fr', 'dest' => 'en']),
            'uuid-1'
        );

        // the source to look for its url, then the answer
        $this->assertSame(['fr', 'de'], $resolved);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function missingCopyParameterProvider(): array
    {
        return [
            'dest' => [['src' => 'de']],
            'empty dest' => [['src' => 'de', 'dest' => '']],
            'only commas and spaces in dest' => [['src' => 'de', 'dest' => ' , ,']],
        ];
    }

    /**
     * Sulu answers a MissingParameterException with 400.
     *
     * @param array<string, string> $parameters
     */
    #[DataProvider('missingCopyParameterProvider')]
    public function testCopyLocaleNeedsATarget(array $parameters): void
    {
        $controller = $this->createController();
        $this->contentManager->expects($this->never())->method('copy');

        $this->expectException(MissingParameterException::class);
        $controller->postTriggerAction(
            new Request(['action' => 'copy_locale', 'locale' => 'de'] + $parameters),
            'uuid-1'
        );
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function withoutSrcProvider(): array
    {
        return [
            'no src' => [[]],
            'empty src' => [['src' => '']],
            'blank src' => [['src' => ' ']],
        ];
    }

    /**
     * As in Sulu 3.1 and the Sulu 2 version, the locale of the request is the source then.
     *
     * @param array<string, string> $parameters
     */
    #[DataProvider('withoutSrcProvider')]
    public function testCopyLocaleCopiesFromTheRequestLocaleWithoutSrc(array $parameters): void
    {
        $controller = $this->createController(denied: [PermissionTypes::LIVE]);

        $copies = [];
        $this->contentManager->method('copy')->willReturnCallback(
            function ($source, array $sourceAttributes, $target, array $targetAttributes) use (&$copies) {
                $copies[] = [$sourceAttributes['locale'], $targetAttributes['locale']];

                return new ArchiveDimensionContent($this->archive);
            }
        );

        $controller->postTriggerAction(
            new Request(['action' => 'copy_locale', 'locale' => 'de', 'dest' => 'en'] + $parameters),
            'uuid-1'
        );

        $this->assertSame([['de', 'en']], $copies);
        $this->assertSame(
            [
                [Archive::SECURITY_CONTEXT, 'de', PermissionTypes::VIEW],
                [Archive::SECURITY_CONTEXT, 'en', PermissionTypes::EDIT],
            ],
            $this->checks
        );
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function withoutSrcAndLocaleProvider(): array
    {
        return [
            'no src' => [['locale' => '']],
            'empty src' => [['locale' => '', 'src' => '']],
            'blank locale' => [['locale' => ' ']],
        ];
    }

    /**
     * @param array<string, string> $parameters
     */
    #[DataProvider('withoutSrcAndLocaleProvider')]
    public function testCopyLocaleNeedsALocaleWithoutSrc(array $parameters): void
    {
        $controller = $this->createController();
        $this->contentManager->expects($this->never())->method('copy');

        try {
            $controller->postTriggerAction(
                new Request(['action' => 'copy_locale', 'dest' => 'en'] + $parameters),
                'uuid-1'
            );
            $this->fail('A MissingParameterException was expected.');
        } catch (MissingParameterException $e) {
            $this->assertSame('locale', $e->getName());
        }

        // no permission is checked for an empty locale
        $this->assertSame([], $this->checks);
    }

    public function testCopyLocaleIsDeniedWithoutEditInATargetLocale(): void
    {
        $controller = $this->createController(deniedLocales: ['fr']);
        $this->contentManager->expects($this->never())->method('copy');

        $this->expectException(AccessDeniedException::class);
        $controller->postTriggerAction(
            new Request(['action' => 'copy_locale', 'locale' => 'de', 'src' => 'de', 'dest' => 'en,fr']),
            'uuid-1'
        );
    }

    public function testCopyLocaleIsDeniedWithoutViewInTheSourceLocale(): void
    {
        $controller = $this->createController(deniedLocales: ['fr']);
        $this->contentManager->expects($this->never())->method('copy');

        $this->expectException(AccessDeniedException::class);
        $controller->postTriggerAction(
            new Request(['action' => 'copy_locale', 'locale' => 'de', 'src' => 'fr', 'dest' => 'en']),
            'uuid-1'
        );
    }

    public function testSavingWithPublishRequiresLive(): void
    {
        $controller = $this->createController(denied: [PermissionTypes::LIVE]);
        $this->contentManager->expects($this->never())->method('persist');

        try {
            $controller->putAction($this->createJsonRequest(['action' => 'publish', 'locale' => 'de']), 'uuid-1');
            $this->fail('Expected AccessDeniedException for PUT with publish');
        } catch (AccessDeniedException) {
        }

        try {
            $controller->postAction($this->createJsonRequest(['action' => 'publish', 'locale' => 'de']));
            $this->fail('Expected AccessDeniedException for POST with publish');
        } catch (AccessDeniedException) {
        }
    }

    public function testSavingWithoutPublishDoesNotRequireLive(): void
    {
        $controller = $this->createController(denied: [PermissionTypes::LIVE]);
        $this->contentManager->method('persist')->willReturn(new ArchiveDimensionContent($this->archive));

        $controller->putAction($this->createJsonRequest(['locale' => 'de']), 'uuid-1');
        $controller->postAction($this->createJsonRequest(['locale' => 'de']));

        $this->assertSame([], $this->checks);
    }

    public function testCreateAndPublishCollectsThePublishedEventBeforeFlushing(): void
    {
        // The domain event collector dispatches collected events on flush.
        $controller = $this->createController();
        $this->contentManager->method('persist')->willReturn(new ArchiveDimensionContent($this->archive));

        $controller->postAction($this->createJsonRequest(['action' => 'publish', 'locale' => 'de']));

        $this->assertSame(
            ['collect ' . CreatedEvent::class, 'flush', 'publish', 'collect ' . PublishedEvent::class, 'flush'],
            $this->calls
        );
    }

    /**
     * @param string[] $denied
     * @param string[] $deniedLocales
     */
    private function createController(array $denied = [], array $deniedLocales = [], bool $resolves = true): ArchiveController
    {
        $this->checks = [];
        $this->calls = [];
        $this->archive = new Archive('uuid-1');

        $viewHandler = $this->createStub(ViewHandlerInterface::class);
        $viewHandler->method('handle')->willReturnCallback(
            static fn ($view): Response => new Response('', $view->getStatusCode() ?? 200)
        );

        $repository = $this->createStub(ArchiveRepository::class);
        $repository->method('findByUuid')->willReturn($this->archive);

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);
        $entityManager->method('flush')->willReturnCallback(function (): void {
            $this->calls[] = 'flush';
        });

        $this->contentManager = $this->createMock(ContentManagerInterface::class);
        if ($resolves) {
            $this->contentManager->method('resolve')->willReturn(new ArchiveDimensionContent($this->archive));
        }
        $this->contentManager->method('normalize')->willReturn([]);

        $this->contentWorkflow = $this->createMock(ContentWorkflowInterface::class);
        $this->contentWorkflow->method('apply')->willReturnCallback(function ($object, $attributes, string $transition) {
            $this->calls[] = $transition;

            return new ArchiveDimensionContent($this->archive);
        });

        $domainEventCollector = $this->createStub(DomainEventCollectorInterface::class);
        $domainEventCollector->method('collect')->willReturnCallback(function (object $event): void {
            $this->calls[] = 'collect ' . $event::class;
        });

        return new ArchiveController(
            $viewHandler,
            $this->createStub(TokenStorageInterface::class),
            $this->createStub(FieldDescriptorFactoryInterface::class),
            $this->createStub(DoctrineListBuilderFactoryInterface::class),
            $this->createStub(RestHelperInterface::class),
            $this->contentManager,
            $entityManager,
            $this->createStub(DoctrineListRepresentationFactory::class),
            $domainEventCollector,
            $this->createStub(TrashManagerInterface::class),
            $this->contentWorkflow,
            $this->createSecurityChecker($denied, $deniedLocales),
        );
    }

    /**
     * @param string[] $denied
     * @param string[] $deniedLocales
     */
    private function createSecurityChecker(array $denied = [], array $deniedLocales = []): SecurityCheckerInterface
    {
        $securityChecker = $this->createStub(SecurityCheckerInterface::class);
        $securityChecker->method('checkPermission')->willReturnCallback(
            function ($subject, $permission) use ($denied, $deniedLocales): bool {
                $this->assertInstanceOf(SecurityCondition::class, $subject);
                $this->checks[] = [$subject->getSecurityContext(), $subject->getLocale(), $permission];

                if (\in_array($permission, $denied, true) || \in_array($subject->getLocale(), $deniedLocales, true)) {
                    throw new AccessDeniedException('denied');
                }

                return true;
            }
        );

        return $securityChecker;
    }

    /**
     * @param array<string, string> $query
     */
    private function createJsonRequest(array $query): Request
    {
        return new Request($query, [], [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"title":"Minutes"}');
    }
}
