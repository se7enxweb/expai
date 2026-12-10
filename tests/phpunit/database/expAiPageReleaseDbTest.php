<?php
/**
 * Release and discard of a hidden page tree on a throwaway database: releasing shows the page node through the
 * kernel's hide operation as the editor, which makes the tree visible and lets the layouts package publish the
 * layout and enable its rule; discarding moves the never released tree to the trash and removes the layout draft
 * and its waiting rule. A visible page, a node the assistant did not write and a user without the rights are refused.
 *
 * Run (installation root, its phpunit.xml): EXP_TEST_DB_USER=... EXP_TEST_DB_PASSWORD=... php vendor/bin/phpunit --no-coverage --group database --filter expAiPageReleaseDbTest
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */
use PHPUnit\Framework\Attributes\Group;

#[Group( 'database' )]
class expAiPageReleaseDbTest extends ezpDatabaseTestCase
{
    const ADMIN_ID = 14;
    const ANONYMOUS_ID = 10;
    const HIDE_LISTENER = 'content/hide@expLayoutsContentPublishListener::shown';
    const SHOWN_LISTENER = 'content/hide@expAiPublisher::nodeShown';

    private ?eZUser $previousUser = null;
    private static int $counter = 0;
    private $writable = null;
    private $publishWithContent = null;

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
        eZContentLanguage::fetchByLocale( 'eng-GB', true );
        eZContentLanguage::fetchByLocale( 'ger-DE', true );
        eZContentLanguage::expireCache();
        $ini = eZINI::instance( 'expai.ini' );
        $this->writable = $ini->hasVariable( 'ToolSettings', 'WritableDatatypes' ) ? $ini->variable( 'ToolSettings', 'WritableDatatypes' ) : null;
        $ini->setVariable( 'ToolSettings', 'WritableDatatypes',
                           eZINI::fetchFromFile( 'extension/expai/settings/expai.ini.append.php' )->variable( 'ToolSettings', 'WritableDatatypes' ) );

        // the package's listener of content/hide publishes the layout when the page is shown; the test siteaccess
        // does not load the package settings, so the listener the package declares is attached here
        $listeners = eZINI::fetchFromFile( 'extension/explayouts/settings/site.ini.append.php' )->variable( 'Event', 'Listeners' );
        $this->assertContains( self::HIDE_LISTENER, is_array( $listeners ) ? $listeners : array(), 'site.ini [Event] Listeners[] of explayouts' );
        ezpEvent::resetInstance();
        ezpEvent::getInstance()->registerEventListeners();
        $registered = eZINI::instance()->variable( 'Event', 'Listeners' );
        if ( !in_array( self::HIDE_LISTENER, is_array( $registered ) ? $registered : array(), true ) )
            ezpEvent::getInstance()->attach( 'content/hide', array( 'expLayoutsContentPublishListener', 'shown' ) );
        // and expai's own listener, which records that a page was shown
        $own = eZINI::fetchFromFile( 'extension/expai/settings/site.ini.append.php' )->variable( 'Event', 'Listeners' );
        $this->assertContains( self::SHOWN_LISTENER, is_array( $own ) ? $own : array(), 'site.ini [Event] Listeners[] of expai' );
        if ( !in_array( self::SHOWN_LISTENER, is_array( $registered ) ? $registered : array(), true ) )
            ezpEvent::getInstance()->attach( 'content/hide', array( 'expAiPublisher', 'nodeShown' ) );
        $layouts = eZINI::instance( 'explayouts.ini' );
        $this->publishWithContent = $layouts->hasVariable( 'ServiceSettings', 'PublishWithContent' ) ? $layouts->variable( 'ServiceSettings', 'PublishWithContent' ) : null;
        $layouts->setVariable( 'ServiceSettings', 'PublishWithContent', 'enabled' );

        $this->previousUser = eZUser::currentUser();
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
    }

    protected function tearDown(): void
    {
        eZINI::instance( 'expai.ini' )->setVariable( 'ToolSettings', 'WritableDatatypes', $this->writable ?? array() );
        if ( $this->publishWithContent !== null )
            eZINI::instance( 'explayouts.ini' )->setVariable( 'ServiceSettings', 'PublishWithContent', $this->publishWithContent );
        ezpEvent::resetInstance();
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
    private function user( array $policies ): eZUser
    {
        $object = eZContentClass::fetchByIdentifier( 'user' )->instantiate( self::ADMIN_ID );
        $userId = (int)$object->attribute( 'id' );
        $user = eZUser::create( $userId );
        $user->setAttribute( 'login', 'ai-release-' . ++self::$counter . '-' . bin2hex( random_bytes( 3 ) ) );
        $user->setAttribute( 'email', $user->attribute( 'login' ) . '@example.invalid' );
        $user->store();
        $role = eZRole::create( 'AI page release ' . $user->attribute( 'login' ) );
        $role->store();
        foreach ( $policies as $policy )
            $role->appendPolicy( $policy[0], $policy[1] );
        $role->assignToUser( $userId );
        eZRole::expireCache();
        eZUser::purgeUserCacheByUserId( $userId );
        return eZUser::fetch( $userId );
    }

    private static function writePolicies(): array
    {
        return array( array( 'content', 'read' ), array( 'content', 'create' ), array( 'content', 'edit' ), array( 'content', 'publish' ),
                      array( 'expai', 'write' ), array( 'expai', 'vector' ), array( 'explayouts', 'read' ), array( 'explayouts', 'edit' ) );
    }

    private function editor(): eZUser
    {
        return $this->user( array_merge( self::writePolicies(), array( array( 'content', 'hide' ), array( 'content', 'remove' ) ) ) );
    }

    private function location(): int
    {
        $object = eZContentFunctions::createAndPublishObject( array( 'parent_node_id' => 2, 'class_identifier' => 'folder',
            'creator_id' => self::ADMIN_ID, 'attributes' => array( 'name' => 'Release location ' . ++self::$counter ) ) );
        $this->assertInstanceOf( 'eZContentObject', $object );
        return (int)$object->attribute( 'main_node_id' );
    }

    /** The page, an FAQ container and three entries; the layout lists the entries. */
    private function tree( int $parentNodeId ): array
    {
        $entries = array();
        for ( $i = 1; $i <= 3; $i++ )
            $entries[] = array( 'class' => 'folder', 'ref' => 'item:' . ( $i + 2 ), 'fields' => array( 'name' => "Question $i" ) );
        return array( 'parent_node_id' => $parentNodeId, 'language' => 'eng-GB', 'class' => 'folder', 'ref' => 'item:1',
                      'fields' => array( 'name' => 'Landing page ' . ++self::$counter ),
                      'children' => array( array( 'class' => 'folder', 'ref' => 'item:2', 'fields' => array( 'name' => 'FAQ' ), 'children' => $entries ) ) );
    }

    private function plan(): array
    {
        $items = array();
        for ( $i = 3; $i <= 5; $i++ )
            $items[] = array( 'object' => "item:$i" );
        return array( 'plan' => 1, 'name' => 'Release landing ' . ++self::$counter, 'layout_type' => '1_column', 'main_language' => 'eng-GB',
                      'zones' => array( 'main' => array( array( 'definition' => 'hero', 'parameters' => array( 'title' => 'Welcome', 'level' => '1' ) ),
                                                         array( 'definition' => 'list', 'collection' => array( 'type' => 'manual', 'items' => $items ) ) ) ) );
    }

    /**
     * The tree written hidden by an accepted layout change, as the current user.
     * @return array page_node, objects (ids), layout_id, identifier, rule_id
     */
    private function writtenPage( int $locationNodeId ): array
    {
        $thread = expAiThread::create( array( 'user_id' => (int)eZUser::currentUserID(), 'title' => 'Release ' . self::$counter,
                                              'run_mode' => 'write', 'review_policy' => 'staged' ) );
        $config = new expAiConfig( eZINI::fetchFromFile( 'extension/expai/settings/expai.ini.append.php' ) );
        $context = new expAiToolContext( $config, $locationNodeId, $thread->conversation() );
        $context->staged = true;
        $plan = $this->plan();
        $payload = expAiLayoutChange::createPayload( $plan, array(), 0, $this->tree( $locationNodeId ) );
        $staged = ( new expAiChangeStager( $context, $thread ) )->stageLayout( $payload, expAiLayoutChange::createPreview( $plan, 0 ), 'eng-GB', 0, 0, '' );
        $change = expAiChange::fetchByID( $staged['change_ids'][0] );
        $change->decide( '', 'accepted', (int)eZUser::currentUserID() );
        $change->store();

        $result = ( new expAiChangeApplier( expAiThread::fetchByID( (int)$thread->attribute( 'id' ) ) ) )->apply();
        $this->assertSame( array(), $result['errors'], json_encode( $result['errors'] ) );
        $this->assertSame( 'written', $result['pages'][0]['state'] );
        $this->assertCount( 1, $result['layouts'] );
        $attached = $result['layouts'][0]['attached'];
        $this->assertFalse( $attached['active'], 'the rule waits for the release' );
        $layout = expLayoutsLayout::fetch( (int)$result['layouts'][0]['layout_id'] );
        return array( 'page_node' => (int)$result['pages'][0]['page']['node_id'],
                      'objects' => array_map( function ( $row ) { return (int)$row['object_id']; }, $result['pages'][0]['objects'] ),
                      'layout_id' => (int)$layout->attribute( 'id' ), 'identifier' => (string)$layout->attribute( 'identifier' ),
                      'rule_id' => (int)$attached['rule_id'] );
    }

    /** @return array object id => array( is_hidden, is_invisible ) of its locations (none: the object has no node) */
    private function visibility( array $objectIds ): array
    {
        $out = array();
        foreach ( $objectIds as $id )
        {
            $rows = eZDB::instance()->arrayQuery( 'SELECT is_hidden, is_invisible FROM ezcontentobject_tree WHERE contentobject_id = ' . (int)$id );
            $out[$id] = $rows ? array( (int)$rows[0]['is_hidden'], (int)$rows[0]['is_invisible'] ) : null;
        }
        return $out;
    }

    private function refused( callable $call, string $expected, ?int $code = null ): void
    {
        try
        {
            $call();
            $this->fail( 'not refused: ' . $expected );
        }
        catch ( expAiException $e )
        {
            $this->assertStringStartsWith( $expected, $e->getMessage() );
            if ( $code !== null )
                $this->assertSame( $code, $e->getCode(), $e->getMessage() );
        }
    }

    /** A disabled rule that waits for the layout $identifier, with the given targets and conditions. */
    private function waitingRule( int $layoutId, string $identifier, array $targets, array $conditions = array() ): int
    {
        $service = new expLayoutsCoreRuleService();
        $rule = $service->create( $layoutId, null, 0 );
        $rule->setAttribute( 'activate_with_layout', $identifier );
        $rule->store();
        $id = (int)$rule->attribute( 'id' );
        $service->setTargets( $id, $targets );
        if ( $conditions )
            $service->setConditions( $id, $conditions );
        return $id;
    }

    /** @return array enabled, activate_with_layout, targets (type:value), conditions (count) of a rule */
    private function ruleState( int $ruleId ): array
    {
        $rule = expLayoutsRule::fetch( $ruleId );
        $this->assertInstanceOf( 'expLayoutsRule', $rule, "rule $ruleId exists" );
        return array( (int)$rule->attribute( 'enabled' ), (string)$rule->attribute( 'activate_with_layout' ),
                      array_map( function ( $t ) { return $t->attribute( 'target_type' ) . ':' . $t->attribute( 'target_value' ); }, $rule->targets() ),
                      count( $rule->conditions() ) );
    }

    private function assertTreeStays( array $page ): void
    {
        $this->assertNotNull( eZContentObjectTreeNode::fetch( $page['page_node'] ), 'the page is still there' );
        foreach ( $this->visibility( $page['objects'] ) as $id => $state )
            $this->assertNotNull( $state, "object $id still has its location" );
    }

    public function testReleaseShowsTheTreeAndPublishesTheLayout(): void
    {
        $location = $this->location();
        $this->actAs( $this->editor() );
        $page = $this->writtenPage( $location );
        $this->assertNotInstanceOf( 'expLayoutsLayout', expLayoutsLayout::fetchByIdentifier( $page['identifier'], 2 ), 'nothing published before the release' );

        $result = expAiPublisher::release( $page['page_node'] );
        $this->assertSame( 'released', $result['state'] );
        $this->assertSame( 0, $result['layouts_waiting'] );

        // page, container and entries visible
        $this->assertCount( 5, $page['objects'] );
        foreach ( $this->visibility( $page['objects'] ) as $id => $state )
            $this->assertSame( array( 0, 0 ), $state, "object $id is visible" );
        // the layout published, its rule enabled and no longer waiting
        $published = expLayoutsLayout::fetchByIdentifier( $page['identifier'], 2 );
        $this->assertInstanceOf( 'expLayoutsLayout', $published );
        $rule = expLayoutsRule::fetch( $page['rule_id'] );
        $this->assertSame( 1, (int)$rule->attribute( 'enabled' ) );
        $this->assertSame( '', (string)$rule->attribute( 'activate_with_layout' ) );
        $this->assertSame( (int)$published->attribute( 'id' ), (int)$rule->attribute( 'layout_id' ) );
        $this->assertNotNull( eZSiteData::fetchByName( expAiPublisher::RELEASED_MARK . $page['objects'][0] ), 'the release is recorded' );

        // a second release (a double click) does not hide the page again, and a released page is not discarded
        $this->refused( function () use ( $page ) { expAiPublisher::release( $page['page_node'] ); }, 'The page of node %id is already visible.', 409 );
        $this->refused( function () use ( $page ) { expAiPublisher::discardPage( $page['page_node'] ); }, 'The page of node %id is already visible.', 409 );
        foreach ( $this->visibility( $page['objects'] ) as $id => $state )
            $this->assertSame( array( 0, 0 ), $state, "object $id is still visible" );
        $this->assertInstanceOf( 'expLayoutsLayout', expLayoutsLayout::fetchByIdentifier( $page['identifier'], 2 ) );
    }

    public function testAPageHiddenAgainAfterTheReleaseIsNotDiscarded(): void
    {
        $location = $this->location();
        $this->actAs( $this->editor() );
        $page = $this->writtenPage( $location );
        $this->assertSame( 'released', expAiPublisher::release( $page['page_node'] )['state'] );
        // hidden again by hand: the layout is published, the rule enabled, the mark set
        eZContentOperationCollection::changeHideStatus( $page['page_node'] );
        $this->assertSame( array( 1, 1 ), $this->visibility( array( $page['objects'][0] ) )[$page['objects'][0]] );

        $this->refused( function () use ( $page ) { expAiPublisher::discardPage( $page['page_node'] ); }, 'The page of node %id was released once', 409 );
        $this->assertTreeStays( $page );
        $this->assertInstanceOf( 'expLayoutsLayout', expLayoutsLayout::fetchByIdentifier( $page['identifier'], 2 ) );
        $this->assertSame( 1, $this->ruleState( $page['rule_id'] )[0] );
    }

    public function testAPageShownInTheAdministrationIsNotDiscarded(): void
    {
        $location = $this->location();
        $this->actAs( $this->editor() );
        $page = $this->writtenPage( $location );
        // shown and hidden again through the kernel, without expai: the listener records it
        eZContentOperationCollection::changeHideStatus( $page['page_node'] );
        eZContentOperationCollection::changeHideStatus( $page['page_node'] );
        $this->assertNotNull( eZSiteData::fetchByName( expAiPublisher::RELEASED_MARK . $page['objects'][0] ) );

        $this->refused( function () use ( $page ) { expAiPublisher::discardPage( $page['page_node'] ); }, 'The page of node %id was released once', 409 );
        $this->assertTreeStays( $page );
    }

    /**
     * Shown and hidden again without the hide operation (the kernel's edit form, the content job reveal): no event, no
     * mark. The page node's modified_subnode, younger than the assistant's last write, still refuses the discard.
     */
    public function testAPageShownWithoutTheHideOperationIsNotDiscarded(): void
    {
        $location = $this->location();
        $this->actAs( $this->editor() );
        $page = $this->writtenPage( $location );
        // the writes lie a moment back, so the visibility change below is younger (the stamp has seconds)
        eZDB::instance()->query( 'UPDATE expai_draft_log SET created = created - 10 WHERE '
            . eZDB::instance()->generateSQLINStatement( $page['objects'], 'contentobject_id', false, true, 'int' ) );
        eZContentObjectTreeNode::unhideSubTree( eZContentObjectTreeNode::fetch( $page['page_node'] ) );
        eZContentObjectTreeNode::hideSubTree( eZContentObjectTreeNode::fetch( $page['page_node'] ) );
        $this->assertNull( eZSiteData::fetchByName( expAiPublisher::RELEASED_MARK . $page['objects'][0] ), 'no event, no mark' );

        $this->refused( function () use ( $page ) { expAiPublisher::discardPage( $page['page_node'] ); }, 'The page of node %id was changed after the assistant wrote it', 409 );
        $this->assertTreeStays( $page );
    }

    /** Content published into the page by someone else (a version without a draft log row) refuses the discard. */
    public function testAPageWithContentFromOutsideIsNotDiscarded(): void
    {
        $location = $this->location();
        $this->actAs( $this->editor() );
        $page = $this->writtenPage( $location );
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $this->assertTrue( eZContentFunctions::updateAndPublishObject( eZContentObject::fetch( $page['objects'][0] ),
            array( 'attributes' => array( 'name' => 'Changed by hand' ) ) ) );
        $this->actAs( $this->editor() );

        $this->refused( function () use ( $page ) { expAiPublisher::discardPage( $page['page_node'] ); }, 'The page of node %id was changed after the assistant wrote it', 409 );
        $this->assertTreeStays( $page );
    }

    public function testAnEnabledRuleInTheTreeRefusesTheDiscard(): void
    {
        $location = $this->location();
        $this->actAs( $this->editor() );
        $page = $this->writtenPage( $location );
        // a live rule on an entry of the hidden tree (set up in the rule editor, not by the release)
        $entryNode = (int)eZContentObject::fetch( $page['objects'][4] )->attribute( 'main_node_id' );
        $live = ( new expLayoutsCoreRuleService() )->create( $page['layout_id'], null, 1 );
        ( new expLayoutsCoreRuleService() )->setTargets( (int)$live->attribute( 'id' ), array( array( 'type' => 'node', 'value' => (string)$entryNode ) ) );

        $this->refused( function () use ( $page ) { expAiPublisher::discardPage( $page['page_node'] ); }, 'The page of node %id was released once', 409 );
        $this->assertTreeStays( $page );
        $this->assertInstanceOf( 'expLayoutsLayout', expLayoutsLayout::fetch( $page['layout_id'] ) );
        $this->assertSame( array( 0, $page['identifier'] ), array_slice( $this->ruleState( $page['rule_id'] ), 0, 2 ) );
    }

    public function testReleaseBelowAHiddenLocationShowsThePageOnly(): void
    {
        $location = $this->location();
        $this->actAs( $this->editor() );
        $page = $this->writtenPage( $location );
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        eZContentOperationCollection::changeHideStatus( $location );

        $result = expAiPublisher::release( $page['page_node'] );
        $this->assertSame( 'hidden_above', $result['state'] );
        $this->assertSame( array( 0, 1 ), $this->visibility( array( $page['objects'][0] ) )[$page['objects'][0]], 'shown, still invisible' );
        $this->assertNotInstanceOf( 'expLayoutsLayout', expLayoutsLayout::fetchByIdentifier( $page['identifier'], 2 ), 'the layout waits' );
        $this->assertSame( 1, $result['layouts_waiting'] );
    }

    public function testPageDiscarded(): void
    {
        $location = $this->location();
        $editor = $this->editor();
        $this->actAs( $editor );
        $page = $this->writtenPage( $location );
        $before = $this->visibility( $page['objects'] );

        $result = expAiPublisher::discardPage( $page['page_node'] );
        $this->assertSame( 'discarded', $result['status'] );
        $this->assertArrayNotHasKey( 'error', $result );
        $this->assertEqualsCanonicalizing( $page['objects'], $result['objects'] );
        $this->assertSame( array( $page['rule_id'] ), $result['rules'] );
        $this->assertSame( array( $page['layout_id'] ), $result['layouts'] );
        $this->assertSame( array(), $result['rules_kept'] );

        // the hidden tree is in the trash: no node left, every object archived
        foreach ( $this->visibility( $page['objects'] ) as $id => $state )
            $this->assertNull( $state, "object $id has no location" );
        foreach ( $page['objects'] as $id )
            $this->assertSame( eZContentObject::STATUS_ARCHIVED, (int)eZContentObject::fetch( $id )->attribute( 'status' ), "object $id is in the trash" );
        $trash = eZDB::instance()->arrayQuery( 'SELECT contentobject_id FROM ezcontentobject_trash WHERE '
            . eZDB::instance()->generateSQLINStatement( $page['objects'], 'contentobject_id', false, true, 'int' ) );
        $this->assertCount( count( $page['objects'] ), $trash );

        // the layout draft and its waiting rule are gone, nothing was published
        $this->assertNotInstanceOf( 'expLayoutsLayout', expLayoutsLayout::fetch( $page['layout_id'] ) );
        $this->assertNotInstanceOf( 'expLayoutsLayout', expLayoutsLayout::fetchByIdentifier( $page['identifier'], 2 ) );
        $this->assertNotInstanceOf( 'expLayoutsRule', expLayoutsRule::fetch( $page['rule_id'] ) );
        $this->assertSame( array(), expLayoutsRuleTarget::fetchByTarget( 'node', (string)$page['page_node'] ) );

        // nothing was ever visible
        foreach ( $before as $id => $state )
            $this->assertSame( 1, $state[1], "object $id was visible before the discard" );

        // the log says so
        foreach ( eZPersistentObject::fetchObjectList( expAiDraftLog::definition(), null, array( 'contentobject_id' => array( $page['objects'] ) ) ) as $log )
            $this->assertSame( expAiDraftLog::STATUS_DISCARDED, $log->attribute( 'status' ) );
    }

    public function testALayoutDraftTheAssistantDidNotWriteForThePageIsKept(): void
    {
        $location = $this->location();
        $this->actAs( $this->editor() );
        $page = $this->writtenPage( $location );
        // the log no longer ties the page to its change: the draft is not known as the page's own
        eZDB::instance()->query( 'UPDATE expai_draft_log SET change_id = 0 WHERE contentobject_id = ' . (int)$page['objects'][0] );

        $result = expAiPublisher::discardPage( $page['page_node'] );
        $this->assertSame( array( $page['rule_id'] ), $result['rules'], 'the waiting rule of the tree goes' );
        $this->assertSame( array(), $result['layouts'] );
        $this->assertInstanceOf( 'expLayoutsLayout', expLayoutsLayout::fetch( $page['layout_id'] ), 'the draft stays' );
        $this->assertNotInstanceOf( 'expLayoutsRule', expLayoutsRule::fetch( $page['rule_id'] ) );
    }

    public function testARuleThatAlsoTargetsOutsideTheTreeIsLeftAsItIs(): void
    {
        $location = $this->location();
        $this->actAs( $this->editor() );
        $page = $this->writtenPage( $location );
        $mixed = $this->waitingRule( $page['layout_id'], $page['identifier'], array(
            array( 'type' => 'node', 'value' => (string)$page['page_node'] ), array( 'type' => 'node', 'value' => (string)$location ) ) );
        $before = $this->ruleState( $mixed );

        $result = expAiPublisher::discardPage( $page['page_node'] );
        $this->assertSame( array( $page['rule_id'] ), $result['rules'] );
        $this->assertSame( array( $mixed ), $result['rules_kept'] );
        $this->assertSame( $before, $this->ruleState( $mixed ), 'the rule with a target outside is not touched' );
        $this->assertSame( array(), $result['layouts'], 'the draft stays: a rule still waits for it' );
        $this->assertInstanceOf( 'expLayoutsLayout', expLayoutsLayout::fetch( $page['layout_id'] ) );
    }

    public function testARuleOfTheSameLayoutOutsideTheTreeKeepsTheDraft(): void
    {
        $location = $this->location();
        $this->actAs( $this->editor() );
        $page = $this->writtenPage( $location );
        $outside = $this->waitingRule( $page['layout_id'], $page['identifier'], array( array( 'type' => 'node', 'value' => (string)$location ) ) );
        $before = $this->ruleState( $outside );

        $result = expAiPublisher::discardPage( $page['page_node'] );
        $this->assertSame( array( $page['rule_id'] ), $result['rules'] );
        $this->assertSame( array(), $result['rules_kept'], 'the rule outside is not in the tree' );
        $this->assertSame( $before, $this->ruleState( $outside ), 'the rule outside is not touched' );
        $this->assertSame( array(), $result['layouts'] );
        $this->assertInstanceOf( 'expLayoutsLayout', expLayoutsLayout::fetch( $page['layout_id'] ) );
    }

    public function testARuleWithAConditionIsLeftAsItIs(): void
    {
        $location = $this->location();
        $this->actAs( $this->editor() );
        $page = $this->writtenPage( $location );
        $conditional = $this->waitingRule( $page['layout_id'], $page['identifier'], array( array( 'type' => 'node', 'value' => (string)$page['page_node'] ) ),
                                           array( array( 'type' => 'siteaccess', 'value' => 'some_siteaccess' ) ) );
        $before = $this->ruleState( $conditional );

        $result = expAiPublisher::discardPage( $page['page_node'] );
        $this->assertSame( array( $page['rule_id'] ), $result['rules'] );
        $this->assertSame( array( $conditional ), $result['rules_kept'] );
        $this->assertSame( $before, $this->ruleState( $conditional ), 'the rule with a condition is not touched' );
        $this->assertSame( array(), $result['layouts'] );
    }

    public function testANodeTheAssistantDidNotWriteIsRefused(): void
    {
        $location = $this->location();
        $hidden = eZContentFunctions::createAndPublishObject( array( 'parent_node_id' => $location, 'class_identifier' => 'folder',
            'creator_id' => self::ADMIN_ID, 'attributes' => array( 'name' => 'Hidden by hand' ) ) );
        $nodeId = (int)$hidden->attribute( 'main_node_id' );
        eZContentObjectTreeNode::hideSubTree( eZContentObjectTreeNode::fetch( $nodeId ) );
        $this->actAs( $this->editor() );

        $this->refused( function () use ( $nodeId ) { expAiPublisher::release( $nodeId ); }, 'Node %id is not a page written by', 409 );
        $this->refused( function () use ( $nodeId ) { expAiPublisher::discardPage( $nodeId ); }, 'Node %id is not a page written by', 409 );
        $this->assertSame( array( 1, 1 ), $this->visibility( array( (int)$hidden->attribute( 'id' ) ) )[(int)$hidden->attribute( 'id' )] );

        // the remote id prefix alone (settable through services, imports, tools) is no page: the site data row is missing
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $hidden = eZContentObject::fetch( (int)$hidden->attribute( 'id' ) );
        $hidden->setAttribute( 'remote_id', expAiPageTree::PAGE_PREFIX . bin2hex( random_bytes( 6 ) ) );
        $hidden->store();
        $this->assertFalse( expAiPageTree::isPreparedObject( $hidden ) );
        $this->assertFalse( expAiPageTree::inHiddenPageTree( eZContentObjectTreeNode::fetch( $nodeId ) ) );
        $this->actAs( $this->editor() );
        $this->refused( function () use ( $nodeId ) { expAiPublisher::discardPage( $nodeId ); }, 'Node %id is not a page written by', 409 );
        $this->assertSame( array( 1, 1 ), $this->visibility( array( (int)$hidden->attribute( 'id' ) ) )[(int)$hidden->attribute( 'id' )] );

        // the site data row alone marks a page: with it the object counts whatever its remote id says
        $mark = eZSiteData::createNew( expAiPageTree::PREPARED_MARK . (int)$hidden->attribute( 'id' ), 'any value' );
        try
        {
            $this->assertTrue( expAiPageTree::isPreparedObject( eZContentObject::fetch( (int)$hidden->attribute( 'id' ) ) ) );
        }
        finally
        {
            $mark->remove();
        }
    }

    public function testAnObjectWithALocationOutsideTheTreeIsNotLoggedAsDiscarded(): void
    {
        $location = $this->location();
        $other = $this->location();
        $this->actAs( $this->editor() );
        $page = $this->writtenPage( $location );
        $this->assertGreaterThan( 1, count( $page['objects'] ) );
        $kept = $page['objects'][count( $page['objects'] ) - 1];
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $this->assertInstanceOf( 'eZContentObjectTreeNode', eZContentObject::fetch( $kept )->addLocation( $other, true ) );
        $this->actAs( $this->editor() );

        $result = expAiPublisher::discardPage( $page['page_node'] );
        $this->assertArrayNotHasKey( 'error', $result );
        $this->assertNotContains( $kept, $result['objects'], 'an object that keeps a location is not reported as moved to the trash' );
        $logs = eZPersistentObject::fetchObjectList( expAiDraftLog::definition(), null, array( 'contentobject_id' => $kept ) );
        foreach ( $logs as $log )
            $this->assertNotSame( expAiDraftLog::STATUS_DISCARDED, $log->attribute( 'status' ), 'the log of an object that is still there stays' );
    }

    public function testASecondLocationOfThePageIsRefused(): void
    {
        $location = $this->location();
        $other = $this->location();
        $this->actAs( $this->editor() );
        $page = $this->writtenPage( $location );
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $second = eZContentObject::fetch( $page['objects'][0] )->addLocation( $other, true );
        $this->assertInstanceOf( 'eZContentObjectTreeNode', $second );
        $secondId = (int)$second->attribute( 'node_id' );
        $this->assertNotSame( $page['page_node'], $secondId );
        $this->actAs( $this->editor() );

        $this->refused( function () use ( $secondId ) { expAiPublisher::release( $secondId ); }, 'Node %id is not a page written by', 409 );
        $this->refused( function () use ( $secondId ) { expAiPublisher::discardPage( $secondId ); }, 'Node %id is not a page written by', 409 );
        $this->assertTreeStays( $page );
        $this->assertSame( 1, $this->visibility( array( $page['objects'][0] ) )[$page['objects'][0]][0], 'the main node stays hidden' );
    }

    public function testUsersWithoutTheRightsAreRefused(): void
    {
        $location = $this->location();
        $this->actAs( $this->editor() );
        $page = $this->writtenPage( $location );

        // anonymous: reads section 1, may neither show nor remove
        $this->actAs( eZUser::fetch( self::ANONYMOUS_ID ) );
        $this->refused( function () use ( $page ) { expAiPublisher::release( $page['page_node'] ); }, 'You may not show node %id.', 403 );
        $this->refused( function () use ( $page ) { expAiPublisher::discardPage( $page['page_node'] ); }, 'You may not remove node %id.', 403 );

        // without content/hide and content/remove
        $this->actAs( $this->user( self::writePolicies() ) );
        $this->refused( function () use ( $page ) { expAiPublisher::release( $page['page_node'] ); }, 'You may not show node %id.', 403 );
        $this->refused( function () use ( $page ) { expAiPublisher::discardPage( $page['page_node'] ); }, 'You may not remove node %id.', 403 );

        // may remove the tree, but not the layout draft: nothing is removed
        $noLayout = array_values( array_filter( self::writePolicies(), function ( $p ) { return $p !== array( 'explayouts', 'edit' ); } ) );
        $this->actAs( $this->user( array_merge( $noLayout, array( array( 'content', 'remove' ) ) ) ) );
        $this->refused( function () use ( $page ) { expAiPublisher::discardPage( $page['page_node'] ); },
                        'You may not remove the layout draft of node %id: the policy explayouts/edit is missing.', 403 );

        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
        $this->assertTreeStays( $page );
        foreach ( $this->visibility( $page['objects'] ) as $id => $state )
            $this->assertSame( 1, $state[1], "object $id is still invisible" );
        $this->assertInstanceOf( 'expLayoutsLayout', expLayoutsLayout::fetch( $page['layout_id'] ) );
        $this->assertSame( array( 0, $page['identifier'] ), array_slice( $this->ruleState( $page['rule_id'] ), 0, 2 ) );
    }
}
