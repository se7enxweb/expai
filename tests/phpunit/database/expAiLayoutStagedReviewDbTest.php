<?php
/**
 * Staged review of layouts against the real layout services, the real thread tables and real policies, on a throwaway
 * database: a layout proposed in a thread with staged review is listed block by block and nothing is stored in the
 * layouts before the editor accepts it; accepting writes the whole layout draft as the editor (rights checked again),
 * rejecting drops it, a second proposal replaces the open one, and a draft that changed meanwhile is not written over.
 *
 * Run (installation root, its phpunit.xml): EXP_TEST_DB_USER=... EXP_TEST_DB_PASSWORD=... php vendor/bin/phpunit --no-coverage --group database --testsuite expai-database
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */
use PHPUnit\Framework\Attributes\Group;

#[Group( 'database' )]
class expAiLayoutStagedReviewDbTest extends ezpDatabaseTestCase
{
    const ADMIN_ID = 14;

    private ?eZUser $previousUser = null;
    private static int $counter = 0;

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
        $this->previousUser = eZUser::currentUser();
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
    }

    protected function tearDown(): void
    {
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
    private function editor( bool $layouts = true ): eZUser
    {
        $policies = array( array( 'content', 'read' ), array( 'content', 'create' ), array( 'content', 'edit' ),
                           array( 'expai', 'write' ), array( 'expai', 'vector' ), array( 'explayouts', 'read' ) );
        if ( $layouts )
            $policies[] = array( 'explayouts', 'edit' );
        $class = eZContentClass::fetchByIdentifier( 'user' );
        $object = $class->instantiate( self::ADMIN_ID );
        $userId = (int)$object->attribute( 'id' );
        $user = eZUser::create( $userId );
        $user->setAttribute( 'login', 'ai-staged-' . ++self::$counter . '-' . bin2hex( random_bytes( 3 ) ) );
        $user->setAttribute( 'email', $user->attribute( 'login' ) . '@example.invalid' );
        $user->store();
        $role = eZRole::create( 'AI staged layout ' . $user->attribute( 'login' ) );
        $role->store();
        foreach ( $policies as $policy )
            $role->appendPolicy( $policy[0], $policy[1] );
        $role->assignToUser( $userId );
        eZRole::expireCache();
        eZUser::purgeUserCacheByUserId( $userId );
        return eZUser::fetch( $userId );
    }

    private function page(): int
    {
        $object = eZContentFunctions::createAndPublishObject( array( 'parent_node_id' => 2, 'class_identifier' => 'folder',
            'creator_id' => self::ADMIN_ID, 'attributes' => array( 'name' => 'Staged page ' . ++self::$counter ) ) );
        $this->assertInstanceOf( 'eZContentObject', $object );
        return (int)$object->attribute( 'main_node_id' );
    }

    /** @return array( expAiThread, expAiToolContext ) a thread of the current user with staged review */
    private function stagedThread( int $nodeId ): array
    {
        $thread = expAiThread::create( array( 'user_id' => (int)eZUser::currentUserID(), 'title' => 'Staged layout ' . self::$counter,
                                              'run_mode' => 'write', 'review_policy' => 'staged' ) );
        $config = new expAiConfig( eZINI::fetchFromFile( 'extension/expai/settings/expai.ini.append.php' ) );
        $context = new expAiToolContext( $config, $nodeId, $thread->conversation() );
        $context->staged = true;
        return array( $thread, $context );
    }

    private function plan( string $title = 'Welcome' ): array
    {
        return array( 'plan' => 1, 'name' => 'Staged landing ' . ++self::$counter, 'layout_type' => '1_column', 'main_language' => 'eng-GB',
                      'zones' => array( 'main' => array( array( 'definition' => 'hero', 'parameters' => array( 'title' => $title, 'level' => '1' ),
                                                                'translations' => array( 'ger-DE' => array( 'title' => 'Willkommen' ) ) ) ) ) );
    }

    private function counts(): array
    {
        $counts = array();
        foreach ( array( 'explayouts_layout', 'explayouts_block', 'explayouts_block_parameter', 'explayouts_rule' ) as $table )
        {
            $rows = eZDB::instance()->arrayQuery( "SELECT COUNT(*) AS n FROM $table" );
            $counts[$table] = (int)$rows[0]['n'];
        }
        return $counts;
    }

    private function decide( int $changeId, string $decision ): void
    {
        $change = expAiChange::fetchByID( $changeId );
        $change->decide( '', $decision, (int)eZUser::currentUserID() );
        $change->store();
    }

    private function heroOf( int $layoutId ): expLayoutsBlock
    {
        foreach ( expLayoutsZone::fetchByLayout( $layoutId, 1 ) as $zone )
            foreach ( expLayoutsBlock::fetchByZone( (int)$zone->attribute( 'id' ), 1 ) as $block )
                return $block;
        $this->fail( "no block in the layout $layoutId" );
    }

    private function title( int $blockId ): string
    {
        foreach ( expLayoutsBlockParameter::fetchByBlock( $blockId ) as $parameter )
            if ( $parameter->attribute( 'name' ) === 'title' )
                return (string)$parameter->attribute( 'value' );
        return '';
    }

    public function testStagedReview(): void
    {
        $nodeId = $this->page();
        $this->actAs( $this->editor() );
        list( $thread, $context ) = $this->stagedThread( $nodeId );
        $before = $this->counts();

        // proposed: listed block by block, nothing stored in the layouts
        $create = new expAiToolCreateLayoutDraft( 'create_layout_draft' );
        $first = $create->execute( array( 'plan' => $this->plan(), 'node_id' => $nodeId ), $context );
        $this->assertStringStartsWith( 'staged for the editor', $first['status'] );
        $this->assertSame( $before, $this->counts(), 'nothing is stored before the editor accepts' );
        $this->assertSame( 0, $context->draftCount(), 'a proposal is not a draft' );
        $groups = expAiVector::changeGroups( $thread );
        $this->assertCount( 1, $groups );
        $this->assertSame( array( 'layout', true, $nodeId ), array( $groups[0]['kind'], $groups[0]['is_new'], (int)expAiChange::fetchByID( $first['change_ids'][0] )->attribute( 'parent_node_id' ) ) );
        $layout = $groups[0]['fields'][0]['hunks'][0]['layout'];
        $this->assertSame( 'main', $layout['zones'][0]['zone'] );
        $this->assertSame( 'hero', $layout['zones'][0]['blocks'][0]['definition'] );
        $this->assertSame( array( 'title', 'Welcome' ), array( $layout['zones'][0]['blocks'][0]['parameters'][0]['name'], $layout['zones'][0]['blocks'][0]['parameters'][0]['prop'] ) );
        $this->assertSame( 'ger-DE', $layout['zones'][0]['blocks'][0]['translations'][0]['language'] );

        // a second proposal of the same layout replaces the open one
        $plan = $this->plan( 'Welcome, again' );
        $second = $create->execute( array( 'plan' => $plan, 'node_id' => $nodeId, 'layout_key' => $first['layout_key'] ), $context );
        $this->assertSame( $first['change_ids'], $second['change_ids'] );
        $this->assertCount( 1, expAiChange::fetchForThread( (int)$thread->attribute( 'id' ), expAiChange::$open ) );
        $this->assertSame( $before, $this->counts() );

        // accepted: the whole layout written in one call as the editor, a draft attached by a waiting rule
        $this->decide( $second['change_ids'][0], 'accepted' );
        $result = ( new expAiChangeApplier( expAiThread::fetchByID( (int)$thread->attribute( 'id' ) ) ) )->apply();
        $this->assertSame( array(), $result['errors'], json_encode( $result['errors'] ) );
        $this->assertCount( 1, $result['layouts'] );
        $written = $result['layouts'][0];
        $layoutId = (int)$written['layout_id'];
        $this->assertSame( 1, (int)expLayoutsLayout::fetch( $layoutId )->attribute( 'status' ), 'a draft' );
        $this->assertSame( $plan['name'], (string)expLayoutsLayout::fetch( $layoutId )->attribute( 'name' ) );
        $this->assertEmpty( expLayoutsLayout::fetchByIdentifier( $written['identifier'], 2 ), 'nothing published' );
        $this->assertFalse( $written['attached']['active'], 'the rule waits for the publish' );
        $this->assertSame( 0, (int)expLayoutsRule::fetch( $written['attached']['rule_id'] )->attribute( 'enabled' ) );
        $change = expAiChange::fetchByID( $second['change_ids'][0] );
        $this->assertSame( array( 'applied', $layoutId ), array( $change->attribute( 'decision' ), (int)$change->attribute( 'applied_version' ) ) );
        $block = $this->heroOf( $layoutId );
        $blockId = (int)$block->attribute( 'id' );
        $this->assertSame( 'Welcome, again', $this->title( $blockId ) );

        // a change of that draft, proposed and rejected: dropped, nothing written
        $update = new expAiToolUpdateLayoutDraft( 'update_layout_draft' );
        $patch = array( 'blocks' => array( (string)$blockId => array( 'parameters' => array( 'title' => 'Rejected title' ) ) ) );
        $proposal = $update->execute( array( 'layout_id' => $layoutId, 'patch' => $patch ), $context );
        $this->assertSame( 'Welcome, again', $this->title( $blockId ), 'staged, not written' );
        $row = null;
        foreach ( expAiVector::changeGroups( $thread ) as $group )
            if ( $group['fields'][0]['id'] === $proposal['change_ids'][0] )
                $row = $group['fields'][0];
        $this->assertSame( array( 'name' => 'title', 'base' => 'Welcome, again', 'prop' => 'Rejected title' ), $row['hunks'][0]['layout']['zones'][0]['blocks'][0]['parameters'][0],
                           'a diff per parameter against the draft' );
        $this->decide( $proposal['change_ids'][0], 'rejected' );
        $none = ( new expAiChangeApplier( expAiThread::fetchByID( (int)$thread->attribute( 'id' ) ) ) )->apply();
        $this->assertSame( array(), $none['layouts'] );
        $this->assertSame( 'Welcome, again', $this->title( $blockId ) );

        // accepted, but the draft changed meanwhile: a conflict, not written over
        $patch = array( 'blocks' => array( (string)$blockId => array( 'parameters' => array( 'title' => 'Proposed title' ) ) ) );
        $proposal = $update->execute( array( 'layout_id' => $layoutId, 'patch' => $patch ), $context );
        expServiceBase::$trustRequest = true;
        expServiceBase::$postData = array( 'patch' => json_encode( array( 'blocks' => array( (string)$blockId => array( 'parameters' => array( 'title' => 'Edited in the layout editor' ) ) ) ) ) );
        $edited = expServiceBase::invoke( 'expLayoutsServices', 'updateDraft', array( (string)$layoutId ) );
        expServiceBase::$trustRequest = null;
        expServiceBase::$postData = null;
        $this->assertTrue( $edited['ok'], json_encode( $edited ) );
        $this->decide( $proposal['change_ids'][0], 'accepted' );
        $conflict = ( new expAiChangeApplier( expAiThread::fetchByID( (int)$thread->attribute( 'id' ) ) ) )->apply();
        $this->assertSame( $proposal['change_ids'], $conflict['conflicts'] );
        $this->assertSame( 'conflict', expAiChange::fetchByID( $proposal['change_ids'][0] )->attribute( 'decision' ) );
        $this->assertSame( 'Edited in the layout editor', $this->title( $blockId ) );

        // proposed again against the current draft and accepted: written into the same draft, still unpublished
        $again = $update->execute( array( 'layout_id' => $layoutId, 'patch' => $patch ), $context );
        $this->assertSame( $proposal['change_ids'], $again['change_ids'], 'the open proposal of the layout is replaced' );
        $this->assertSame( 'pending', expAiChange::fetchByID( $again['change_ids'][0] )->attribute( 'decision' ), 'compared with another draft: reviewed again' );
        $this->decide( $again['change_ids'][0], 'accepted' );
        $done = ( new expAiChangeApplier( expAiThread::fetchByID( (int)$thread->attribute( 'id' ) ) ) )->apply();
        $this->assertSame( array( 'update', $layoutId, 1 ), array( $done['layouts'][0]['action'], $done['layouts'][0]['layout_id'], $done['layouts'][0]['changed'] ) );
        $this->assertSame( 'Proposed title', $this->title( $blockId ) );
        $this->assertSame( 1, (int)expLayoutsLayout::fetch( $layoutId )->attribute( 'status' ), 'still a draft' );
    }

    public function testAcceptingChecksTheRightsOfTheAcceptingUser(): void
    {
        $nodeId = $this->page();
        $this->actAs( $this->editor() );
        list( $thread, $context ) = $this->stagedThread( $nodeId );
        $staged = ( new expAiToolCreateLayoutDraft( 'create_layout_draft' ) )->execute( array( 'plan' => $this->plan(), 'node_id' => $nodeId ), $context );
        $this->decide( $staged['change_ids'][0], 'accepted' );
        $before = $this->counts();

        // the user who writes it now lacks the layout right: the proposal grants nothing
        $this->actAs( $this->editor( false ) );
        $result = ( new expAiChangeApplier( expAiThread::fetchByID( (int)$thread->attribute( 'id' ) ) ) )->apply();
        $this->assertCount( 1, $result['errors'] );
        $this->assertStringContainsString( 'explayouts/edit', $result['errors'][0]['message'] );
        $this->assertSame( array(), $result['layouts'] );
        $this->assertSame( $before, $this->counts(), 'nothing written' );
        $this->assertSame( 'accepted', expAiChange::fetchByID( $staged['change_ids'][0] )->attribute( 'decision' ), 'still waiting to be written' );
    }

    public function testAnInvalidPlanIsNotStaged(): void
    {
        $nodeId = $this->page();
        $this->actAs( $this->editor() );
        list( $thread, $context ) = $this->stagedThread( $nodeId );
        $plan = $this->plan();
        $plan['zones']['main'][] = array( 'definition' => 'no_such_block' );
        $plan['zones']['main'][0]['translations']['eng-GB'] = array( 'title' => 'Main' );
        try
        {
            ( new expAiToolCreateLayoutDraft( 'create_layout_draft' ) )->execute( array( 'plan' => $plan, 'node_id' => $nodeId ), $context );
            $this->fail( 'an invalid plan was staged' );
        }
        catch ( expAiException $e )
        {
            $this->assertSame( 422, $e->getCode() );
            $this->assertStringContainsString( 'zones.main.1.definition', $e->arguments()['%error'] );
            $this->assertStringContainsString( 'zones.main.0.translations.eng-GB', $e->arguments()['%error'], 'every problem' );
        }
        $this->assertSame( array(), expAiChange::fetchForThread( (int)$thread->attribute( 'id' ) ) );
    }
}
