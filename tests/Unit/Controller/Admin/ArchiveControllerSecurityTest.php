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
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sulu\Bundle\ActivityBundle\Application\Collector\DomainEventCollectorInterface;
use Sulu\Bundle\SecurityBundle\EventListener\SuluSecurityListener;
use Sulu\Bundle\TrashBundle\Application\TrashManager\TrashManagerInterface;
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

    public function testCopyLocaleAndRestoreDoNotRequireLive(): void
    {
        foreach (['copy_locale', 'restore'] as $action) {
            $controller = $this->createController(denied: [PermissionTypes::LIVE]);
            $this->contentManager->method('copy')->willReturn(new ArchiveDimensionContent($this->archive));

            $controller->postTriggerAction(
                new Request(['action' => $action, 'locale' => 'de', 'src' => 'de', 'dest' => 'en', 'version' => '1']),
                'uuid-1'
            );

            $this->assertSame([], $this->checks, $action);
        }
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
     */
    private function createController(array $denied = []): ArchiveController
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
        $this->contentManager->method('resolve')->willReturn(new ArchiveDimensionContent($this->archive));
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
            $this->createSecurityChecker($denied),
        );
    }

    /**
     * @param string[] $denied
     */
    private function createSecurityChecker(array $denied = []): SecurityCheckerInterface
    {
        $securityChecker = $this->createStub(SecurityCheckerInterface::class);
        $securityChecker->method('checkPermission')->willReturnCallback(
            function ($subject, $permission) use ($denied): bool {
                $this->assertInstanceOf(SecurityCondition::class, $subject);
                $this->checks[] = [$subject->getSecurityContext(), $subject->getLocale(), $permission];

                if (\in_array($permission, $denied, true)) {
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
