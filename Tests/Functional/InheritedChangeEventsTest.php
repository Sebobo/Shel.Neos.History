<?php

declare(strict_types=1);

namespace Shel\Neos\History\Tests\Functional;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Repository\WorkspaceRepository;
use Neos\ContentRepository\Domain\Service\ContentDimensionCombinator;
use Neos\ContentRepository\Domain\Service\ContextFactoryInterface;
use Neos\ContentRepository\Domain\Service\NodeTypeManager;
use Neos\Flow\Persistence\QueryInterface;
use Neos\Flow\Tests\FunctionalTestCase;
use Neos\Neos\Domain\Model\Domain;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Repository\DomainRepository;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\EventLog\Domain\Model\NodeEvent;
use Shel\Neos\History\Domain\Repository\NodeEventRepository;

/**
 * The history of a document that travelled through more than one workspace.
 *
 * A "Node.Published" event only carries the change events that were still unattached in the
 * workspace it was published from. A document that passes through the topic workspace and the
 * review workspace on its way to the live workspace therefore arrives in the live workspace
 * with a publish event that has no change events at all: they are bound to the publish events
 * of the hops before it.
 *
 * The history has to show those changes nevertheless - they are resolved through the chain of
 * workspaces the document travelled through.
 */
class InheritedChangeEventsTest extends FunctionalTestCase
{
    protected static $testablePersistenceEnabled = true;

    private const DOCUMENT_NODE_TYPE = 'Shel.Neos.History:Testing:Document.Page';

    private const EDITOR_WORKSPACE = 'editor';
    private const TOPIC_WORKSPACE = 'topic';
    private const REVIEW_WORKSPACE = 'review';
    private const LIVE_WORKSPACE = 'live';

    private ContextFactoryInterface $contextFactory;
    private NodeTypeManager $nodeTypeManager;
    private WorkspaceRepository $workspaceRepository;
    private SiteRepository $siteRepository;
    private DomainRepository $domainRepository;
    private NodeEventRepository $nodeEventRepository;

    private Workspace $liveWorkspace;
    private Workspace $reviewWorkspace;
    private Workspace $topicWorkspace;
    private Workspace $editorWorkspace;

    private Site $site;

    /**
     * The identifier of the document of the tests - it is the same in every workspace.
     */
    private string $documentIdentifier = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->contextFactory = $this->objectManager->get(ContextFactoryInterface::class);
        $this->nodeTypeManager = $this->objectManager->get(NodeTypeManager::class);
        $this->workspaceRepository = $this->objectManager->get(WorkspaceRepository::class);
        $this->siteRepository = $this->objectManager->get(SiteRepository::class);
        $this->domainRepository = $this->objectManager->get(DomainRepository::class);
        $this->nodeEventRepository = $this->objectManager->get(NodeEventRepository::class);

        // The chain of workspaces a document travels through on its way to the live workspace:
        // the personal workspace of the editor, the topic workspace, the review workspace and
        // the live workspace.
        $this->liveWorkspace = new Workspace(self::LIVE_WORKSPACE);
        $this->workspaceRepository->add($this->liveWorkspace);
        $this->reviewWorkspace = new Workspace(self::REVIEW_WORKSPACE, $this->liveWorkspace);
        $this->workspaceRepository->add($this->reviewWorkspace);
        $this->topicWorkspace = new Workspace(self::TOPIC_WORKSPACE, $this->reviewWorkspace);
        $this->workspaceRepository->add($this->topicWorkspace);
        $this->editorWorkspace = new Workspace(self::EDITOR_WORKSPACE, $this->topicWorkspace);
        $this->workspaceRepository->add($this->editorWorkspace);

        $this->createSite();
        $this->createSiteNodeInLiveWorkspace();

        $this->persistenceManager->persistAll();
    }

    protected function tearDown(): void
    {
        $this->contextFactory->reset();
        parent::tearDown();
    }

    /**
     * A document that is created in the personal workspace of the editor and published through
     * the topic workspace and the review workspace into the live workspace.
     */
    public function testTheChangesAreFoundThroughTheChainOfWorkspaces(): void
    {
        $this->createDocumentInWorkspace(self::EDITOR_WORKSPACE);

        $this->publishDocument(self::EDITOR_WORKSPACE, $this->topicWorkspace);
        $this->publishDocument(self::TOPIC_WORKSPACE, $this->reviewWorkspace);
        $this->publishDocument(self::REVIEW_WORKSPACE, $this->liveWorkspace);

        $this->readTheHistoryInAnotherRequest();

        $topicPublishEvent = $this->publishEventIn(self::TOPIC_WORKSPACE);
        $changeEvents = $topicPublishEvent->getChildEvents();
        self::assertNotEmpty($changeEvents, 'The publish event in the topic workspace carries the change events of the editor workspace.');

        $reviewPublishEvent = $this->publishEventIn(self::REVIEW_WORKSPACE);
        self::assertCount(0, $reviewPublishEvent->getChildEvents(), 'The publish event in the review workspace has no change events of its own - they are bound to the publish event of the topic workspace.');

        $livePublishEvent = $this->publishEventIn(self::LIVE_WORKSPACE);
        self::assertCount(0, $livePublishEvent->getChildEvents(), 'The publish event in the live workspace has no change events of its own - they are bound to the publish event of the review workspace.');

        $inheritedEvents = $this->nodeEventRepository->findInheritedChangeEvents($livePublishEvent);
        self::assertCount(count($changeEvents), $inheritedEvents, 'The change events of the document are found through the chain of workspaces.');
        self::assertSame('Node.Added', $inheritedEvents[0]->getEventType(), 'The change event is the one the document was created with.');
    }

    /**
     * A document that is created in the workspace it is published from: the publish event
     * carries the change events itself, there is nothing to inherit.
     */
    public function testTheChangeEventsOfTheSourceWorkspaceAreOnThePublishEvent(): void
    {
        $this->createDocumentInWorkspace(self::REVIEW_WORKSPACE);

        $this->publishDocument(self::REVIEW_WORKSPACE, $this->liveWorkspace);

        $this->readTheHistoryInAnotherRequest();

        $livePublishEvent = $this->publishEventIn(self::LIVE_WORKSPACE);
        self::assertNotEmpty($livePublishEvent->getChildEvents(), 'The publish event in the live workspace carries the change events of the review workspace.');

        $inheritedEvents = $this->nodeEventRepository->findInheritedChangeEvents($livePublishEvent);
        self::assertSame([], $inheritedEvents, 'There is nothing to inherit: the change events are on the publish event itself.');
    }

    /**
     * The history is read in another request than the one the document was published in.
     *
     * The change events are bound to the publish event by a query that writes to the database
     * directly, so the objects of the request that published the document do not know about it -
     * the state of the persistence manager is cleared, so that the events are read from the
     * database, the way the history module reads them.
     */
    private function readTheHistoryInAnotherRequest(): void
    {
        $this->persistenceManager->clearState();
        $this->contextFactory->reset();
    }

    /**
     * Publishes the document of the tests from the given workspace into the target workspace.
     */
    private function publishDocument(string $sourceWorkspaceName, Workspace $targetWorkspace): void
    {
        $document = $this->documentIn($sourceWorkspaceName);
        self::assertNotNull($document, sprintf('The document is in the workspace "%s".', $sourceWorkspaceName));

        $sourceWorkspace = $this->workspaceRepository->findOneByName($sourceWorkspaceName);
        self::assertInstanceOf(Workspace::class, $sourceWorkspace);

        $sourceWorkspace->publishNode($document, $targetWorkspace);
        $this->persistenceManager->persistAll();
    }

    /**
     * The publish event of the workspace a document was published into.
     *
     * A publish can leave more than one publish event behind - the event log binds the change
     * events with a query that writes to the database, and the flush that follows can create
     * the event a second time. The events are the same, so the latest one is the one that is
     * looked at.
     */
    private function publishEventIn(string $workspaceName): NodeEvent
    {
        $events = $this->nodeEventRepository->findBy(
            [
                'workspaceName' => $workspaceName,
                'eventType' => 'Node.Published',
                'documentNodeIdentifier' => $this->documentIdentifier,
            ],
            ['uid' => QueryInterface::ORDER_DESCENDING]
        );
        self::assertNotEmpty($events, sprintf('There is a publish event in the workspace "%s".', $workspaceName));

        $publishEvent = reset($events);
        self::assertInstanceOf(NodeEvent::class, $publishEvent);

        return $publishEvent;
    }

    /**
     * A document in the given workspace.
     */
    private function createDocumentInWorkspace(string $workspaceName): NodeInterface
    {
        $context = $this->contextFactory->create([
            'workspaceName' => $workspaceName,
            'dimensions' => $this->dimensions(),
            'currentSite' => $this->site,
        ]);
        $siteNode = $context->getNode('/sites/' . $this->site->getNodeName());
        self::assertNotNull($siteNode);

        $document = $siteNode->createNode('home', $this->nodeTypeManager->getNodeType(self::DOCUMENT_NODE_TYPE));
        $document->setProperty('title', 'Home');
        $this->persistenceManager->persistAll();

        $this->documentIdentifier = $document->getIdentifier();

        return $document;
    }

    /**
     * The document of the tests, in the given workspace.
     */
    private function documentIn(string $workspaceName): ?NodeInterface
    {
        $context = $this->contextFactory->create([
            'workspaceName' => $workspaceName,
            'dimensions' => $this->dimensions(),
            'currentSite' => $this->site,
        ]);

        return $context->getNode('/sites/' . $this->site->getNodeName() . '/home');
    }

    /**
     * The site of the tests, with the domain it is reached on.
     */
    private function createSite(): void
    {
        $site = new Site('example');
        $site->setState(Site::STATE_ONLINE);
        $site->setSiteResourcesPackageKey('Neos.Fusion');
        $this->siteRepository->add($site);

        $domain = new Domain();
        $domain->setHostname('localhost');
        $domain->setSite($site);
        $domain->setActive(true);
        $this->domainRepository->add($domain);
        $site->setPrimaryDomain($domain);

        $this->site = $site;
    }

    /**
     * The node of the site in the live workspace - the other workspaces inherit it.
     */
    private function createSiteNodeInLiveWorkspace(): void
    {
        $context = $this->contextFactory->create([
            'workspaceName' => $this->liveWorkspace->getName(),
            'dimensions' => $this->dimensions(),
            'currentSite' => $this->site,
        ]);
        $rootNode = $context->getRootNode();
        $sitesNode = $rootNode->createNode('sites', $this->nodeTypeManager->getNodeType('Neos.Neos:Sites'));
        $sitesNode->createNode('example', $this->nodeTypeManager->getNodeType('Neos.Neos:Site'));
    }

    /**
     * The dimensions of the content of the tests - the dimensions of the installation the tests
     * run in, so that the tests do not depend on a dimension that may not exist.
     *
     * @return array<string,list<string>>
     */
    private function dimensions(): array
    {
        $combinations = $this->objectManager->get(ContentDimensionCombinator::class)->getAllAllowedCombinations();
        $firstCombination = \reset($combinations);

        $dimensions = [];
        foreach ($firstCombination ?: [] as $dimensionName => $dimensionValues) {
            $dimensions[$dimensionName] = [(string)\reset($dimensionValues)];
        }

        return $dimensions;
    }
}
