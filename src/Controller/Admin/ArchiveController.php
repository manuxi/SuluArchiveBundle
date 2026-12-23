<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use FOS\RestBundle\View\ViewHandlerInterface;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\CreatedEvent;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\ModifiedEvent;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\PublishedEvent;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\RemovedEvent;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\RestoredEvent;
use Manuxi\SuluArchiveBundle\Domain\Event\Archive\UnpublishedEvent;
use Manuxi\SuluArchiveBundle\Entity\Archive;
use Manuxi\SuluArchiveBundle\Entity\ArchiveDimensionContent;
use Manuxi\SuluArchiveBundle\ListBuilder\DoctrineListRepresentationFactory;
use Manuxi\SuluArchiveBundle\Repository\ArchiveRepository;
use Sulu\Bundle\ActivityBundle\Application\Collector\DomainEventCollectorInterface;
use Sulu\Bundle\TrashBundle\Application\TrashManager\TrashManagerInterface;
use Sulu\Component\Rest\AbstractRestController;
use Sulu\Component\Rest\Exception\MissingParameterException;
use Sulu\Component\Rest\Exception\RestException;
use Sulu\Component\Rest\ListBuilder\Doctrine\DoctrineListBuilder;
use Sulu\Component\Rest\ListBuilder\Doctrine\DoctrineListBuilderFactoryInterface;
use Sulu\Component\Rest\ListBuilder\Doctrine\FieldDescriptor\DoctrineFieldDescriptorInterface;
use Sulu\Component\Rest\ListBuilder\Metadata\FieldDescriptorFactoryInterface;
use Sulu\Component\Rest\ListBuilder\PaginatedRepresentation;
use Sulu\Component\Rest\RestHelperInterface;
use Sulu\Component\Security\Authorization\PermissionTypes;
use Sulu\Component\Security\Authorization\SecurityCheckerInterface;
use Sulu\Component\Security\Authorization\SecurityCondition;
use Sulu\Component\Security\SecuredControllerInterface;
use Sulu\Content\Application\ContentManager\ContentManagerInterface;
use Sulu\Content\Application\ContentWorkflow\ContentWorkflowInterface;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Sulu\Content\Domain\Model\WorkflowInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

#[Route('/admin/api')]
class ArchiveController extends AbstractRestController implements SecuredControllerInterface
{
    /**
     * Workflow actions that need the LIVE permission on top of the permission
     * derived from the HTTP method (same as the Sulu core content controllers).
     */
    private const LIVE_ACTIONS = [
        WorkflowInterface::WORKFLOW_TRANSITION_PUBLISH,
        WorkflowInterface::WORKFLOW_TRANSITION_UNPUBLISH,
        WorkflowInterface::WORKFLOW_TRANSITION_REMOVE_DRAFT,
    ];

    public function __construct(
        ViewHandlerInterface $viewHandler,
        TokenStorageInterface $tokenStorage,
        private FieldDescriptorFactoryInterface $fieldDescriptorFactory,
        private DoctrineListBuilderFactoryInterface $listBuilderFactory,
        private RestHelperInterface $restHelper,
        private ContentManagerInterface $contentManager,
        private EntityManagerInterface $entityManager,
        private DoctrineListRepresentationFactory $doctrineListRepresentationFactory,
        private DomainEventCollectorInterface $domainEventCollector,
        private TrashManagerInterface $trashManager,
        private ContentWorkflowInterface $contentWorkflow,
        private SecurityCheckerInterface $securityChecker,
    ) {
        parent::__construct($viewHandler, $tokenStorage);
    }

    #[Route(
        path: '/archives.{_format}',
        name: 'sulu_archive.get_archives',
        options: ['expose' => true],
        defaults: ['_format' => 'json'],
        methods: ['GET']
    )]
    public function cgetAction(Request $request): Response
    {
        $listKey = null;
        if ($request->query->has('selectedIds')) {
            $listKey = Archive::LIST_KEY_PUBLISHED;
        }

        $filters = [];
        $parameters = $request->query->all();

        $listRepresentation = $this->doctrineListRepresentationFactory->createDoctrineListRepresentation(
            Archive::RESOURCE_KEY,
            $filters,
            $parameters,
            $listKey
        );

        return $this->handleView($this->view($listRepresentation));
    }

    #[Route(
        path: '/archives/{id}.{_format}',
        name: 'sulu_archive.get_archive',
        options: ['expose' => true],
        defaults: ['_format' => 'json'],
        methods: ['GET']
    )]
    public function getAction(Request $request, string $id): Response
    {
        /** @var ArchiveRepository $archiveRepository */
        $archiveRepository = $this->entityManager->getRepository(Archive::class);
        /** @var Archive|null $archive */
        $archive = $archiveRepository->findByUuid($id);

        if (!$archive) {
            throw new NotFoundHttpException();
        }

        $dimensionAttributes = $this->getDimensionAttributes($request);
        $dimensionContent = $this->contentManager->resolve($archive, $dimensionAttributes);

        return $this->handleView($this->view($this->normalize($archive, $dimensionContent)));
    }

    #[Route(
        path: '/archives.{_format}',
        name: 'sulu_archive.post_archive',
        options: ['expose' => true],
        defaults: ['_format' => 'json'],
        methods: ['POST']
    )]
    public function postAction(Request $request): Response
    {
        $this->checkLivePermission($request);

        $archive = new Archive();

        $data = $this->getData($request);
        $dimensionAttributes = $this->getDimensionAttributes($request);

        $this->entityManager->persist($archive);

        /** @var ArchiveDimensionContent $dimensionContent */
        $dimensionContent = $this->contentManager->persist($archive, $data, $dimensionAttributes);

        $this->domainEventCollector->collect(new CreatedEvent($archive, $data));
        $this->entityManager->flush();

        if ('publish' === $request->query->get('action')) {
            $this->contentWorkflow->apply(
                $archive,
                ['locale' => $dimensionAttributes['locale']],
                WorkflowInterface::WORKFLOW_TRANSITION_PUBLISH
            );
            $dimensionContent = $this->contentManager->resolve($archive, $dimensionAttributes);
            // collect before flushing: the collector dispatches the events on flush
            $this->domainEventCollector->collect(new PublishedEvent($archive, $data));
            $this->entityManager->flush();
        }

        return $this->handleView($this->view($this->normalize($archive, $dimensionContent), 201));
    }

    #[Route(
        path: '/archives/{id}.{_format}',
        name: 'sulu_archive.put_archive',
        options: ['expose' => true],
        defaults: ['_format' => 'json'],
        methods: ['PUT']
    )]
    public function putAction(Request $request, string $id): Response
    {
        $this->checkLivePermission($request);

        /** @var ArchiveRepository $archiveRepository */
        $archiveRepository = $this->entityManager->getRepository(Archive::class);
        /** @var Archive|null $archive */
        $archive = $archiveRepository->findByUuid($id);

        if (!$archive) {
            throw new NotFoundHttpException();
        }

        $data = $this->getData($request);
        $dimensionAttributes = $this->getDimensionAttributes($request);

        /** @var ArchiveDimensionContent $dimensionContent */
        $dimensionContent = $this->contentManager->persist($archive, $data, $dimensionAttributes);

        if (WorkflowInterface::WORKFLOW_PLACE_PUBLISHED === $dimensionContent->getWorkflowPlace()) {
            $this->contentWorkflow->apply(
                $archive,
                ['locale' => $dimensionAttributes['locale']],
                WorkflowInterface::WORKFLOW_TRANSITION_CREATE_DRAFT
            );
            $dimensionContent = $this->contentManager->resolve($archive, $dimensionAttributes);
        }

        $this->domainEventCollector->collect(new ModifiedEvent($archive, $data));
        $this->entityManager->flush();

        if ('publish' === $request->query->get('action')) {
            $this->contentWorkflow->apply(
                $archive,
                ['locale' => $dimensionAttributes['locale']],
                WorkflowInterface::WORKFLOW_TRANSITION_PUBLISH
            );
            $dimensionContent = $this->contentManager->resolve($archive, $dimensionAttributes);
            $this->domainEventCollector->collect(new PublishedEvent($archive, $data));
            $this->entityManager->flush();
        }

        return $this->handleView($this->view($this->normalize($archive, $dimensionContent)));
    }

    #[Route(
        path: '/archives/{id}.{_format}',
        name: 'sulu_archive.delete_archive',
        options: ['expose' => true],
        defaults: ['_format' => 'json'],
        methods: ['DELETE']
    )]
    public function deleteAction(Request $request, string $id): Response
    {
        /** @var ArchiveRepository $archiveRepository */
        $archiveRepository = $this->entityManager->getRepository(Archive::class);
        /** @var Archive|null $archive */
        $archive = $archiveRepository->findByUuid($id);

        if (!$archive) {
            throw new NotFoundHttpException();
        }

        $archiveUuid = $archive->getUuid();
        $archiveTitle = '';

        $locale = $request->query->get('locale');
        if ($locale) {
            foreach ($archive->getDimensionContents() as $dc) {
                if ($dc->getLocale() === $locale) {
                    $archiveTitle = $dc->getTitle() ?? '';
                    break;
                }
            }
        }

        $this->trashManager->store(Archive::RESOURCE_KEY, $archive);
        $this->entityManager->remove($archive);
        $this->domainEventCollector->collect(new RemovedEvent($archiveUuid, $archiveTitle));
        $this->entityManager->flush();

        return $this->handleView($this->view(null, 204));
    }

    #[Route(
        path: '/archives/{id}.{_format}',
        name: 'sulu_archive.post_trigger',
        options: ['expose' => true],
        defaults: ['_format' => 'json'],
        methods: ['POST']
    )]
    public function postTriggerAction(Request $request, string $id): Response
    {
        $action = $request->query->get('action');
        $this->checkLivePermission($request);

        /** @var ArchiveRepository $archiveRepository */
        $archiveRepository = $this->entityManager->getRepository(Archive::class);
        /** @var Archive|null $archive */
        $archive = $archiveRepository->findByUuid($id);

        if (!$archive) {
            throw new NotFoundHttpException();
        }

        $dimensionAttributes = $this->getDimensionAttributes($request);
        $locale = $dimensionAttributes['locale'];

        switch ($action) {
            case 'copy_locale':
                // as in the Sulu 2 version: dest may list several locales, comma separated
                $srcLocale = $this->getSrcLocale($request);
                $destLocales = $this->getDestLocales($request);

                // the security listener only checks the locale of the request
                $this->securityChecker->checkPermission(
                    new SecurityCondition($this->getSecurityContext(), $srcLocale),
                    PermissionTypes::VIEW,
                );
                foreach ($destLocales as $destLocale) {
                    $this->securityChecker->checkPermission(
                        new SecurityCondition($this->getSecurityContext(), $destLocale),
                        PermissionTypes::EDIT,
                    );
                }

                $copyOptions = $this->getCopyLocaleOptions($archive, $srcLocale);
                foreach ($destLocales as $destLocale) {
                    $this->contentManager->copy(
                        $archive,
                        [
                            'stage' => DimensionContentInterface::STAGE_DRAFT,
                            'locale' => $srcLocale,
                        ],
                        $archive,
                        [
                            'stage' => DimensionContentInterface::STAGE_DRAFT,
                            'locale' => $destLocale,
                        ],
                        $copyOptions
                    );
                }

                $this->entityManager->flush();
                $dimensionContent = $this->contentManager->resolve($archive, $dimensionAttributes);

                return $this->handleView($this->view($this->normalize($archive, $dimensionContent)));

            case 'publish':
                $this->contentWorkflow->apply(
                    $archive,
                    ['locale' => $locale],
                    WorkflowInterface::WORKFLOW_TRANSITION_PUBLISH
                );
                $dimensionContent = $this->contentManager->resolve($archive, $dimensionAttributes);

                $payload = $request->query->all();
                $payload['title'] = $dimensionContent->getTitle();
                $this->domainEventCollector->collect(new PublishedEvent($archive, $payload));
                $this->entityManager->flush();

                return $this->handleView($this->view($this->normalize($archive, $dimensionContent)));

            case 'unpublish':
                $this->contentWorkflow->apply(
                    $archive,
                    ['locale' => $locale],
                    WorkflowInterface::WORKFLOW_TRANSITION_UNPUBLISH
                );
                $dimensionContent = $this->contentManager->resolve($archive, $dimensionAttributes);

                $payload = $request->query->all();
                $payload['title'] = $dimensionContent->getTitle();
                $this->domainEventCollector->collect(new UnpublishedEvent($archive, $payload));
                $this->entityManager->flush();

                return $this->handleView($this->view($this->normalize($archive, $dimensionContent)));

            case 'remove_draft':
                $this->contentWorkflow->apply(
                    $archive,
                    ['locale' => $dimensionAttributes['locale']],
                    WorkflowInterface::WORKFLOW_TRANSITION_REMOVE_DRAFT
                );
                $dimensionContent = $this->contentManager->resolve($archive, $dimensionAttributes);

                $this->entityManager->flush();

                return $this->handleView($this->view($this->normalize($archive, $dimensionContent)));

            case 'restore':
                $version = (int) $request->query->get('version');
                $dimensionContent = $this->contentManager->copy(
                    $archive,
                    [
                        'stage' => $dimensionAttributes['stage'] ?? DimensionContentInterface::STAGE_DRAFT,
                        'locale' => $dimensionAttributes['locale'],
                        'version' => $version,
                    ],
                    $archive,
                    [
                        'stage' => DimensionContentInterface::STAGE_DRAFT,
                        'locale' => $dimensionAttributes['locale'],
                    ],
                    // versions are stored without url, the locale keeps its own (as Sulu restores articles)
                    ['ignoredAttributes' => ['url']]
                );

                $payload = $request->query->all();
                $payload['title'] = $dimensionContent->getTitle();
                $this->domainEventCollector->collect(new RestoredEvent($archive, $payload));
                $this->entityManager->flush();

                return $this->handleView($this->view($this->normalize($archive, $dimensionContent)));

            default:
                throw new RestException('Unrecognized action: ' . $action);
        }
    }

    #[Route(
        path: '/archives/{id}/versions.{_format}',
        name: 'sulu_archive.get_archive_versions',
        options: ['expose' => true],
        defaults: ['_format' => 'json'],
        methods: ['GET']
    )]
    public function getVersionsAction(Request $request, string $id): Response
    {
        $locale = $request->query->get('locale');

        /** @var DoctrineFieldDescriptorInterface[] $fieldDescriptors */
        $fieldDescriptors = $this->fieldDescriptorFactory->getFieldDescriptors('archives_versions');

        /** @var DoctrineListBuilder $listBuilder */
        $listBuilder = $this->listBuilderFactory->create(Archive::class);
        $listBuilder->setParameter('locale', $locale);
        $listBuilder->setParameter('archiveUuid', $id);
        $listBuilder->setIdField($fieldDescriptors['id']);
        $listBuilder->sort($fieldDescriptors['version'], 'DESC');
        $this->restHelper->initializeListBuilder($listBuilder, $fieldDescriptors);

        $result = $listBuilder->execute();
        $listRepresentation = new PaginatedRepresentation(
            $result,
            'archives_versions',
            (int) $listBuilder->getCurrentPage(),
            (int) $listBuilder->getLimit(),
            $listBuilder->count(),
        );

        return $this->handleView($this->view($listRepresentation));
    }

    public function getSecurityContext(): string
    {
        return Archive::SECURITY_CONTEXT;
    }

    public function getLocale(Request $request): ?string
    {
        return $request->query->get('locale', $request->getLocale());
    }

    /**
     * The Sulu security listener derives only VIEW/ADD/EDIT/DELETE from the
     * HTTP method, so publishing, unpublishing and removing the draft check
     * LIVE here (like the Sulu core does for pages and articles).
     */
    private function checkLivePermission(Request $request): void
    {
        if (!\in_array($request->query->get('action'), self::LIVE_ACTIONS, true)) {
            return;
        }

        $this->securityChecker->checkPermission(
            new SecurityCondition(Archive::SECURITY_CONTEXT, $this->getLocale($request)),
            PermissionTypes::LIVE
        );
    }

    /**
     * Without src the locale of the request is the source, as Sulu 3.1 does for pages and articles. Read from the
     * query like Sulu's RequestParametersTrait, but without the Request::get() deprecated in Symfony 7.4.
     */
    private function getSrcLocale(Request $request): string
    {
        $srcLocale = \trim($request->query->getString('src'));
        if ('' !== $srcLocale) {
            return $srcLocale;
        }

        $locale = \trim((string) $this->getLocale($request));
        if ('' === $locale) {
            throw new MissingParameterException(static::class, 'locale');
        }

        return $locale;
    }

    /**
     * @return string[]
     */
    private function getDestLocales(Request $request): array
    {
        $destLocales = [];
        foreach (\explode(',', $request->query->getString('dest')) as $destLocale) {
            $destLocale = \trim($destLocale);
            if ('' !== $destLocale) {
                $destLocales[$destLocale] = $destLocale;
            }
        }

        if ([] === $destLocales) {
            throw new MissingParameterException(static::class, 'dest');
        }

        return \array_values($destLocales);
    }

    /**
     * The webspaces stay with the target, as in Sulu's copy of an article: the webspace of the source may not have
     * the target locale.
     *
     * Sulu copies the url with the locale (CopyLocalePageMessageHandler, CopyLocaleArticleMessageHandler). A source
     * without a url that can be copied (empty, or not resolvable) would fail the mandatory route field with
     * "Expected a route value". Then the url is left out as in Sulu's CopyPageMessageHandler: the target locale keeps
     * its own route, a new locale gets a draft without url.
     *
     * @return array{ignoredAttributes: string[]}
     */
    private function getCopyLocaleOptions(Archive $archive, string $srcLocale): array
    {
        $source = $this->contentManager->resolve($archive, [
            'stage' => DimensionContentInterface::STAGE_DRAFT,
            'locale' => $srcLocale,
        ]);
        $url = $this->contentManager->normalize($source)['url'] ?? null;

        $ignoredAttributes = ['mainWebspace', 'additionalWebspaces'];
        if (null === $url || '' === $url) {
            $ignoredAttributes[] = 'url';
        }

        return ['ignoredAttributes' => $ignoredAttributes];
    }

    protected function getDimensionAttributes(Request $request): array
    {
        return [
            'locale' => $this->getLocale($request),
            'stage' => DimensionContentInterface::STAGE_DRAFT,
        ];
    }

    protected function getData(Request $request): array
    {
        if ('application/json' === $request->headers->get('Content-Type')) {
            return $request->toArray();
        }

        return $request->request->all();
    }

    protected function normalize(Archive $archive, DimensionContentInterface $dimensionContent): array
    {
        $normalized = $this->contentManager->normalize($dimensionContent);

        return array_merge($normalized, [
            'id' => $archive->getUuid(),
            'uuid' => $archive->getUuid(),
        ]);
    }
}
