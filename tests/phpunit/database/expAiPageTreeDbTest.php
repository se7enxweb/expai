<?php
/**
 * The hidden page tree on a throwaway database: an accepted page plan is written level by level as the editor, the
 * page object published into a hidden location (remote id prefix expai-page-), its containers and entries below it,
 * translations as further hidden versions. Nothing of the tree is ever visible to an anonymous visitor or to the
 * frontend search, and with a classic approval workflow nothing is written below the page that waits.
 *
 * Run (installation root, its phpunit.xml): EXP_TEST_DB_USER=... EXP_TEST_DB_PASSWORD=... php vendor/bin/phpunit --no-coverage --group database --testsuite expai-database
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */
use PHPUnit\Framework\Attributes\Group;

#[Group( 'database' )]
class expAiPageTreeDbTest extends ezpDatabaseTestCase
{
    const ADMIN_ID = 14;
    const ANONYMOUS_ID = 10;

    private ?eZUser $previousUser = null;
    private static int $counter = 0;
    /** @var array visibility of the main node of each object at every content/publish event */
    private array $seen = array();
    private $listenerId = null;
    private array $triggers = array();
    private $writable = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ( array( 'expServiceBase', 'expLayoutsServices', 'expLayoutsCoreLayoutService', 'expLayoutsInstall' ) as $class )
            if ( !class_exists( $class ) )
                $this->markTestSkipped( "needs $class (expservices, explayouts, explayouts_core)" );
        $db = eZDB::instance();
        if ( !expLayoutsSchemaUpgrade::tableExists( $db, 'explayouts_layout' ) )
        {
            $result = expLayoutsInstall::runSqlFile( 'extension/explayouts/sql/mysql/schema.sql' );
            if ( isset( $result['error'] ) )
                $this->fail( $result['error'] );
        }
        expLayoutsSchemaUpgrade::forgetPending();
        if ( expAiSchema::missingTables( $db ) )
        {
            list( , $errors ) = expAiSchema::ensure( $db );
            $this->assertSame( array(), $errors, 'the expai tables could not be created' );
        }
        $this->assertTrue( expAiThread::available(), 'the thread tables exist' );
        eZContentLanguage::fetchByLocale( 'eng-GB', true );
        eZContentLanguage::fetchByLocale( 'ger-DE', true );
        eZContentLanguage::expireCache();
        // the package's datatypes the assistant writes; the test siteaccess does not load the package settings
        $ini = eZINI::instance( 'expai.ini' );
        $this->writable = $ini->hasVariable( 'ToolSettings', 'WritableDatatypes' ) ? $ini->variable( 'ToolSettings', 'WritableDatatypes' ) : null;
        $ini->setVariable( 'ToolSettings', 'WritableDatatypes',
                           eZINI::fetchFromFile( 'extension/expai/settings/expai.ini.append.php' )->variable( 'ToolSettings', 'WritableDatatypes' ) );
        $this->previousUser = eZUser::currentUser();
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $this->seen = array();
        $seen = &$this->seen;
        $this->listenerId = ezpEvent::getInstance()->attach( 'content/publish', function ( $objectId, $version ) use ( &$seen ) {
            $rows = eZDB::instance()->arrayQuery( 'SELECT is_hidden, is_invisible FROM ezcontentobject_tree WHERE node_id = main_node_id AND contentobject_id = ' . (int)$objectId );
            $seen[] = array( 'object' => (int)$objectId, 'version' => (int)$version,
                             'is_hidden' => $rows ? (int)$rows[0]['is_hidden'] : null, 'is_invisible' => $rows ? (int)$rows[0]['is_invisible'] : null );
        } );
    }

    protected function tearDown(): void
    {
        if ( $this->listenerId !== null )
            ezpEvent::getInstance()->detach( 'content/publish', $this->listenerId );
        foreach ( $this->triggers as $trigger )
            $trigger->remove();
        $this->triggers = array();
        eZINI::instance( 'expai.ini' )->setVariable( 'ToolSettings', 'WritableDatatypes', $this->writable ?? array() );
        if ( $this->previousUser instanceof eZUser )
            $this->actAs( $this->previousUser );
        parent::tearDown();
    }

    private function actAs( eZUser $user ): void
    {
        eZContentObject::clearCache();
        eZUser::setCurrentlyLoggedInUser( $user, (int)$user->attribute( 'contentobject_id' ) );
    }

    /** A user of its own (no groups): only the policies given here apply. */
    private function editor(): eZUser
    {
        $policies = array( array( 'content', 'read' ), array( 'content', 'create' ), array( 'content', 'edit' ), array( 'content', 'publish' ),
                           array( 'expai', 'write' ), array( 'expai', 'vector' ), array( 'explayouts', 'read' ), array( 'explayouts', 'edit' ) );
        $class = eZContentClass::fetchByIdentifier( 'user' );
        $object = $class->instantiate( self::ADMIN_ID );
        $userId = (int)$object->attribute( 'id' );
        $user = eZUser::create( $userId );
        $user->setAttribute( 'login', 'ai-tree-' . ++self::$counter . '-' . bin2hex( random_bytes( 3 ) ) );
        $user->setAttribute( 'email', $user->attribute( 'login' ) . '@example.invalid' );
        $user->store();
        $role = eZRole::create( 'AI page tree ' . $user->attribute( 'login' ) );
        $role->store();
        foreach ( $policies as $policy )
            $role->appendPolicy( $policy[0], $policy[1] );
        $role->assignToUser( $userId );
        eZRole::expireCache();
        eZUser::purgeUserCacheByUserId( $userId );
        return eZUser::fetch( $userId );
    }

    private function folder( int $parentNodeId, string $name ): eZContentObject
    {
        $object = eZContentFunctions::createAndPublishObject( array( 'parent_node_id' => $parentNodeId, 'class_identifier' => 'folder',
            'creator_id' => self::ADMIN_ID, 'attributes' => array( 'name' => $name ) ) );
        $this->assertInstanceOf( 'eZContentObject', $object );
        return $object;
    }

    /** A location of the site with a visible page in it (anonymous visitors read section 1) */
    private function location(): int
    {
        return (int)$this->folder( 2, 'Tree location ' . ++self::$counter )->attribute( 'main_node_id' );
    }

    /** The page, an FAQ container and five entries below it; translations for the page and the first entry. */
    private function tree( int $parentNodeId ): array
    {
        $entries = array();
        for ( $i = 1; $i <= 5; $i++ )
            $entries[] = array( 'class' => 'folder', 'ref' => 'item:' . ( $i + 2 ), 'fields' => array( 'name' => "Question $i" ),
                                'translations' => $i === 1 ? array( 'ger-DE' => array( 'name' => 'Frage 1' ) ) : array() );
        return array( 'parent_node_id' => $parentNodeId, 'language' => 'eng-GB', 'class' => 'folder', 'ref' => 'item:1',
                      'fields' => array( 'name' => 'Landing page ' . ++self::$counter ),
                      'translations' => array( 'ger-DE' => array( 'name' => 'Startseite ' . self::$counter ) ),
                      'children' => array( array( 'class' => 'folder', 'ref' => 'item:2', 'fields' => array( 'name' => 'FAQ' ), 'children' => $entries ) ) );
    }

    private function plan(): array
    {
        $items = array();
        for ( $i = 3; $i <= 7; $i++ )
            $items[] = array( 'object' => "item:$i" );
        return array( 'plan' => 1, 'name' => 'Tree landing ' . ++self::$counter, 'layout_type' => '1_column', 'main_language' => 'eng-GB',
                      'zones' => array( 'main' => array( array( 'definition' => 'hero', 'parameters' => array( 'title' => 'Welcome', 'level' => '1' ) ),
                                                         array( 'definition' => 'list', 'collection' => array( 'type' => 'manual', 'items' => $items ) ) ) ) );
    }

    /** @return array( expAiThread, expAiChange ) an accepted layout change that carries the page tree */
    private function acceptedPageChange( int $locationNodeId, array $sources = array() ): array
    {
        $thread = expAiThread::create( array( 'user_id' => (int)eZUser::currentUserID(), 'title' => 'Page tree ' . self::$counter,
                                              'run_mode' => 'write', 'review_policy' => 'staged' ) );
        $config = new expAiConfig( eZINI::fetchFromFile( 'extension/expai/settings/expai.ini.append.php' ) );
        $context = new expAiToolContext( $config, $locationNodeId, $thread->conversation() );
        $context->staged = true;
        $plan = $this->plan();
        $payload = expAiLayoutChange::createPayload( $plan, array(), 0, $this->tree( $locationNodeId ), $sources );
        $staged = ( new expAiChangeStager( $context, $thread ) )->stageLayout( $payload, expAiLayoutChange::createPreview( $plan, 0 ), 'eng-GB', 0, 0, '' );
        $change = expAiChange::fetchByID( $staged['change_ids'][0] );
        $change->decide( '', 'accepted', (int)eZUser::currentUserID() );
        $change->store();
        return array( expAiThread::fetchByID( (int)$thread->attribute( 'id' ) ), $change );
    }

    private function nodeRow( int $objectId ): array
    {
        $rows = eZDB::instance()->arrayQuery( 'SELECT node_id, parent_node_id, is_hidden, is_invisible FROM ezcontentobject_tree WHERE contentobject_id = ' . $objectId );
        $this->assertCount( 1, $rows, "one location of object $objectId" );
        return array_map( 'intval', $rows[0] );
    }

    /** @return int[] the node ids an anonymous visitor's fetch of the subtree returns (the frontend's visibility) */
    private function anonymousSubtree( int $nodeId ): array
    {
        $this->actAs( eZUser::fetch( self::ANONYMOUS_ID ) );
        $nodes = eZContentObjectTreeNode::subTreeByNodeID( array( 'IgnoreVisibility' => false ), $nodeId );
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        return array_map( function ( $node ) { return (int)$node->attribute( 'node_id' ); }, is_array( $nodes ) ? $nodes : array() );
    }

    public function testFaqBelowThePage(): void
    {
        $location = $this->location();
        $editor = $this->editor();
        $this->actAs( $editor );
        list( $thread, $change ) = $this->acceptedPageChange( $location );

        $result = ( new expAiChangeApplier( $thread ) )->apply();
        $this->assertSame( array(), $result['errors'], json_encode( $result['errors'] ) );
        $this->assertCount( 1, $result['pages'] );
        $page = $result['pages'][0];
        $this->assertSame( 'written', $page['state'] );
        $this->assertCount( 7, $page['objects'], 'page, container, five entries' );

        // the page: published, owned by the editor, in a hidden location, marked by its remote id
        $pageObject = eZContentObject::fetch( $page['page']['object_id'] );
        $this->assertSame( eZContentObject::STATUS_PUBLISHED, (int)$pageObject->attribute( 'status' ) );
        $this->assertSame( (int)$editor->attribute( 'contentobject_id' ), (int)$pageObject->attribute( 'owner_id' ) );
        $this->assertStringStartsWith( expAiPageTree::PAGE_PREFIX, (string)$pageObject->attribute( 'remote_id' ) );
        $this->assertStringStartsWith( 'Landing page ', (string)$pageObject->name( false, 'eng-GB' ) );
        $pageRow = $this->nodeRow( (int)$pageObject->attribute( 'id' ) );
        $this->assertSame( array( $location, 1, 1 ), array( $pageRow['parent_node_id'], $pageRow['is_hidden'], $pageRow['is_invisible'] ) );

        // the container below the page, the five entries below the container: published, invisible with the page
        $byRef = array();
        foreach ( $page['objects'] as $row )
            $byRef[$row['ref']] = $row;
        $faq = $this->nodeRow( $byRef['item:2']['object_id'] );
        $this->assertSame( array( $pageRow['node_id'], 0, 1 ), array( $faq['parent_node_id'], $faq['is_hidden'], $faq['is_invisible'] ) );
        $this->assertStringStartsNotWith( expAiPageTree::PAGE_PREFIX, (string)eZContentObject::fetch( $byRef['item:2']['object_id'] )->attribute( 'remote_id' ),
                                          'only the page carries the mark' );
        for ( $i = 3; $i <= 7; $i++ )
        {
            $entry = $this->nodeRow( $byRef["item:$i"]['object_id'] );
            $this->assertSame( array( $faq['node_id'], 0, 1 ), array( $entry['parent_node_id'], $entry['is_hidden'], $entry['is_invisible'] ) );
            $this->assertSame( eZContentObject::STATUS_PUBLISHED, (int)eZContentObject::fetch( $byRef["item:$i"]['object_id'] )->attribute( 'status' ) );
        }

        // translations are later versions, published hidden as well
        eZContentObject::clearCache();
        $pageObject = eZContentObject::fetch( $page['page']['object_id'] );
        $this->assertContains( 'ger-DE', array_keys( $pageObject->allLanguages() ) );
        $this->assertGreaterThan( 1, (int)$pageObject->attribute( 'current_version' ) );
        $this->assertSame( 'Frage 1', (string)eZContentObject::fetch( $byRef['item:3']['object_id'] )->name( false, 'ger-DE' ) );
        $this->assertSame( array( 1, 1 ), array( $this->nodeRow( (int)$pageObject->attribute( 'id' ) )['is_hidden'], $this->nodeRow( (int)$pageObject->attribute( 'id' ) )['is_invisible'] ) );

        // the layout: attached to the page node, its collection holds the hidden entries
        $this->assertCount( 1, $result['layouts'] );
        $this->assertSame( $pageRow['node_id'], (int)$result['layouts'][0]['attached']['node_id'] );
        $this->assertFalse( $result['layouts'][0]['attached']['active'], 'the rule waits for the release' );
        $this->assertSame( 'applied', expAiChange::fetchByID( (int)$change->attribute( 'id' ) )->attribute( 'decision' ) );
        $items = array();
        foreach ( expLayoutsZone::fetchByLayout( (int)$result['layouts'][0]['layout_id'], 1 ) as $zone )
            foreach ( expLayoutsBlock::fetchByZone( (int)$zone->attribute( 'id' ), 1 ) as $block )
            {
                $collection = expLayoutsCollection::fetchByBlock( (int)$block->attribute( 'id' ) );
                if ( $collection )
                    foreach ( expLayoutsCollectionItem::fetchByCollection( (int)$collection->attribute( 'id' ) ) as $item )
                        $items[] = array( (string)$item->attribute( 'value_type' ), (int)$item->attribute( 'value_id' ) );
            }
        $expected = array();
        for ( $i = 3; $i <= 7; $i++ )
            $expected[] = array( 'ez_content', $this->nodeRow( $byRef["item:$i"]['object_id'] )['node_id'] );
        $this->assertSame( $expected, $items, 'the entries as real (hidden) nodes, not pending items' );

        // a second apply writes nothing again: the change is applied
        $again = ( new expAiChangeApplier( expAiThread::fetchByID( (int)$thread->attribute( 'id' ) ) ) )->apply();
        $this->assertSame( array(), $again['pages'] );
    }

    public function testEveryDraftOfTheTreeNotesTheWebSources(): void
    {
        $location = $this->location();
        $this->actAs( $this->editor() );
        $sources = array( array( 'url' => 'https://example.org/opening-hours', 'title' => 'Opening hours', 'used_for' => 'the contact block' ),
                          array( 'url' => 'javascript:alert(1)', 'title' => 'Not a web page', 'used_for' => '' ) );
        list( $thread ) = $this->acceptedPageChange( $location, $sources );

        $result = ( new expAiChangeApplier( $thread ) )->apply();
        $this->assertSame( array(), $result['errors'], json_encode( $result['errors'] ) );
        $objectIDs = array_column( $result['pages'][0]['objects'], 'object_id' );
        $this->assertCount( 7, $objectIDs );
        $logs = eZPersistentObject::fetchObjectList( expAiDraftLog::definition(), null, array( 'contentobject_id' => array( $objectIDs ) ) );
        $this->assertNotEmpty( $logs );
        foreach ( $logs as $log )
            $this->assertSame( array( array( 'url' => 'https://example.org/opening-hours', 'title' => 'Opening hours', 'used_for' => 'the contact block' ) ),
                               $log->sourceList(), 'object ' . $log->attribute( 'contentobject_id' ) . ' version ' . $log->attribute( 'version' ) );
        $this->assertGreaterThan( 7, count( $logs ), 'the translations are logged as well' );
    }

    public function testFrontendRequestBeforeTheRelease(): void
    {
        $location = $this->location();
        $visible = (int)$this->folder( $location, 'Visible neighbour' )->attribute( 'main_node_id' );
        $hidden = $this->folder( $location, 'Hidden neighbour' );
        $hiddenNode = eZContentObjectTreeNode::fetch( (int)$hidden->attribute( 'main_node_id' ) );
        eZContentObjectTreeNode::hideSubTree( $hiddenNode );
        $this->actAs( $this->editor() );
        $this->seen = array();

        $result = ( new expAiPageTree() )->write( $this->tree( $location ) + array( 'key' => bin2hex( random_bytes( 8 ) ) ) );
        $this->assertSame( 'written', $result['state'] );
        $treeObjects = array_map( function ( $row ) { return (int)$row['object_id']; }, $result['objects'] );
        $treeNodes = array_map( function ( $row ) { return (int)$row['node_id']; }, $result['objects'] );

        // never visible: at every publish of the tree (first versions and translations) the node was already invisible
        $published = array_filter( $this->seen, function ( $row ) use ( $treeObjects ) { return in_array( $row['object'], $treeObjects, true ); } );
        $this->assertCount( 7 + 2, $published, 'seven objects, two translations' );
        foreach ( $published as $row )
            $this->assertSame( 1, $row['is_invisible'], 'object ' . $row['object'] . ' version ' . $row['version'] . ' was visible after its publish' );

        // the anonymous visitor's fetch: the visible neighbour, nothing of the tree, as for any hidden node
        $anonymous = $this->anonymousSubtree( $location );
        $this->assertContains( $visible, $anonymous, 'the anonymous visitor reads this location' );
        $this->assertNotContains( (int)$hiddenNode->attribute( 'node_id' ), $anonymous );
        $this->assertSame( array(), array_values( array_intersect( $treeNodes, $anonymous ) ) );
        $hiddenRow = $this->nodeRow( (int)$hidden->attribute( 'id' ) );
        $pageRow = $this->nodeRow( (int)$result['page']['object_id'] );
        $this->assertSame( array( $hiddenRow['is_hidden'], $hiddenRow['is_invisible'] ), array( $pageRow['is_hidden'], $pageRow['is_invisible'] ),
                           'the page answers as any hidden node of the site' );

        // the frontend search: an anonymous query filters on meta_is_invisible_b:false, and every node of the tree is
        // indexed with is_invisible true (the search plugin indexes the node attribute as it is)
        $this->assertArrayHasKey( 'is_invisible', eZSolr::nodeAttributes() );
        $this->actAs( eZUser::fetch( self::ANONYMOUS_ID ) );
        $filter = ezfeZPSolrQueryBuilder::currentUserPolicyFilterQuery( false );
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $this->assertStringContainsString( eZSolr::getMetaFieldName( 'is_invisible' ) . ':false', $filter );
        foreach ( $treeNodes as $nodeId )
            $this->assertTrue( (bool)eZContentObjectTreeNode::fetch( $nodeId )->attribute( 'is_invisible' ), "node $nodeId is indexed as visible" );
    }

    public function testApprovalWorkflowOnPublishing(): void
    {
        $location = $this->location();
        $workflow = eZWorkflow::create( self::ADMIN_ID );
        $workflow->setAttribute( 'name', 'Approval ' . self::$counter );
        $workflow->setAttribute( 'version', 0 );
        $workflow->store();
        $event = eZWorkflowEvent::create( (int)$workflow->attribute( 'id' ), 'event_ezapprove' );
        $event->setAttribute( 'version', 0 );
        $event->setAttribute( 'placement', 1 );
        $event->setAttribute( 'data_text1', '-1' );
        $event->setAttribute( 'data_text3', (string)self::ADMIN_ID );
        $event->store();
        $this->triggers[] = eZTrigger::createNew( 'content', 'publish', 'b', (int)$workflow->attribute( 'id' ) );

        $this->actAs( $this->editor() );
        list( $thread, $change ) = $this->acceptedPageChange( $location );
        $layouts = eZDB::instance()->arrayQuery( 'SELECT COUNT(*) AS n FROM explayouts_layout' );

        $result = ( new expAiChangeApplier( $thread ) )->apply();
        $this->assertSame( array(), $result['errors'], json_encode( $result['errors'] ) );
        $page = $result['pages'][0];
        $this->assertSame( 'waiting', $page['state'] );
        $this->assertCount( 1, $page['objects'], 'only the page object' );
        $this->assertSame( (int)$page['page']['object_id'], (int)$page['waiting'][0]['object_id'] );

        // the page object waits for approval like any publication; nothing below it, no layout
        $pageObject = eZContentObject::fetch( $page['page']['object_id'] );
        $this->assertNotSame( eZContentObject::STATUS_PUBLISHED, (int)$pageObject->attribute( 'status' ) );
        $this->assertSame( eZContentObjectVersion::STATUS_PENDING, (int)$pageObject->version( $page['page']['version'] )->attribute( 'status' ) );
        $this->assertSame( array(), eZDB::instance()->arrayQuery( 'SELECT node_id FROM ezcontentobject_tree WHERE contentobject_id = ' . (int)$pageObject->attribute( 'id' ) ) );
        $this->assertSame( array(), eZDB::instance()->arrayQuery( "SELECT id FROM ezcontentobject WHERE remote_id LIKE '" . expAiPageTree::ITEM_PREFIX . $change->attribute( 'new_key' ) . "%'" ),
                           'nothing written below the waiting page' );
        $this->assertSame( $layouts, eZDB::instance()->arrayQuery( 'SELECT COUNT(*) AS n FROM explayouts_layout' ) );
        $this->assertSame( 'accepted', expAiChange::fetchByID( (int)$change->attribute( 'id' ) )->attribute( 'decision' ), 'written once the page is approved' );

        // applying again while it waits: the same page, still nothing below it
        $again = ( new expAiChangeApplier( expAiThread::fetchByID( (int)$thread->attribute( 'id' ) ) ) )->apply();
        $this->assertSame( 'waiting', $again['pages'][0]['state'] );
        $this->assertSame( (int)$page['page']['object_id'], (int)$again['pages'][0]['page']['object_id'] );
        $this->assertCount( 1, eZDB::instance()->arrayQuery( "SELECT id FROM ezcontentobject WHERE remote_id = '" . expAiPageTree::PAGE_PREFIX . $change->attribute( 'new_key' ) . "'" ) );
    }

    public function testAnInvalidTreeWritesNothing(): void
    {
        $location = $this->location();
        $this->actAs( $this->editor() );
        $before = eZDB::instance()->arrayQuery( 'SELECT COUNT(*) AS n FROM ezcontentobject' );
        $tree = $this->tree( $location ) + array( 'key' => bin2hex( random_bytes( 8 ) ) );
        $tree['children'][0]['class'] = 'no_such_class';
        $tree['children'][0]['children'][1]['fields'] = array( 'no_such_field' => 'x' );
        $tree['children'][0]['children'][2]['ref'] = 'item:1';
        try
        {
            ( new expAiPageTree() )->write( $tree );
            $this->fail( 'an invalid tree was written' );
        }
        catch ( expAiException $e )
        {
            $this->assertSame( 422, $e->getCode() );
            $message = strtr( $e->getMessage(), $e->arguments() );
            $this->assertStringContainsString( 'children.0.class', $message );
            $this->assertStringContainsString( 'children.0.children.2.ref', $message, 'every problem' );
        }
        $this->assertSame( $before, eZDB::instance()->arrayQuery( 'SELECT COUNT(*) AS n FROM ezcontentobject' ) );
    }
}
