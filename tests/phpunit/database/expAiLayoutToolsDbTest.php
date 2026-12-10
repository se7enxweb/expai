<?php
/**
 * The layout tools against the real layout services and real policies, on a throwaway database: an editor who may
 * write content but not layouts is refused the layout with the missing policy and the roles that have it, while the
 * content draft is still written; an editor with the layout right gets a layout draft attached to the page by a
 * waiting rule, and nothing is published.
 *
 * Run (installation root, its phpunit.xml): EXP_TEST_DB_USER=... EXP_TEST_DB_PASSWORD=... php vendor/bin/phpunit --no-coverage --group database --testsuite expai-database
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */
use PHPUnit\Framework\Attributes\Group;

#[Group( 'database' )]
class expAiLayoutToolsDbTest extends ezpDatabaseTestCase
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
        // the throwaway database has the tables of the active extensions only: the draft log of the content writer
        if ( expAiSchema::missingTables( $db ) )
        {
            list( , $errors ) = expAiSchema::ensure( $db );
            $this->assertSame( array(), $errors, 'the expai tables could not be created' );
        }
        eZContentLanguage::fetchByLocale( 'eng-GB', true );
        eZContentLanguage::fetchByLocale( 'ger-DE', true );
        eZContentLanguage::expireCache();
        $this->previousUser = eZUser::currentUser();
        $this->actAs( eZUser::fetch( self::ADMIN_ID ) );
    }

    /** @var array|null the request state a test changed: $_POST, trustRequest, postData */
    private ?array $request = null;

    protected function tearDown(): void
    {
        if ( $this->request !== null )
        {
            $_POST = $this->request[0];
            expServiceBase::$trustRequest = $this->request[1];
            expServiceBase::$postData = $this->request[2];
        }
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
    private function userWithPolicies( array $policies ): eZUser
    {
        $class = eZContentClass::fetchByIdentifier( 'user' );
        $object = $class->instantiate( self::ADMIN_ID );
        $userId = (int)$object->attribute( 'id' );
        $user = eZUser::create( $userId );
        $user->setAttribute( 'login', 'ai-layout-' . ++self::$counter . '-' . bin2hex( random_bytes( 3 ) ) );
        $user->setAttribute( 'email', $user->attribute( 'login' ) . '@example.invalid' );
        $user->store();
        $role = eZRole::create( 'AI layout test ' . $user->attribute( 'login' ) );
        $role->store();
        foreach ( $policies as $policy )
            $role->appendPolicy( $policy[0], $policy[1] );
        $role->assignToUser( $userId );
        eZRole::expireCache();
        eZUser::purgeUserCacheByUserId( $userId );
        return eZUser::fetch( $userId );
    }

    private function contentEditor( bool $layouts ): eZUser
    {
        $policies = array( array( 'content', 'read' ), array( 'content', 'create' ), array( 'content', 'edit' ),
                           array( 'expai', 'write' ), array( 'explayouts', 'read' ) );
        if ( $layouts )
            $policies[] = array( 'explayouts', 'edit' );
        return $this->userWithPolicies( $policies );
    }

    private function page(): eZContentObjectTreeNode
    {
        $object = eZContentFunctions::createAndPublishObject( array( 'parent_node_id' => 2, 'class_identifier' => 'folder',
            'creator_id' => self::ADMIN_ID, 'attributes' => array( 'name' => 'Landing page ' . ++self::$counter ) ) );
        $this->assertInstanceOf( 'eZContentObject', $object );
        return $object->mainNode();
    }

    /** A hidden page as expAiPageTree leaves it: remote id prefix, its site data row, hidden node. */
    private function preparedPage(): eZContentObjectTreeNode
    {
        $node = $this->page();
        $object = $node->object();
        $remoteId = expAiPageTree::PAGE_PREFIX . bin2hex( random_bytes( 6 ) );
        $object->setAttribute( 'remote_id', $remoteId );
        $object->store();
        eZSiteData::createNew( expAiPageTree::PREPARED_MARK . (int)$object->attribute( 'id' ), $remoteId );
        eZContentObjectTreeNode::hideSubTree( $node );
        return eZContentObjectTreeNode::fetch( (int)$node->attribute( 'node_id' ) );
    }

    private function context( int $nodeId ): expAiToolContext
    {
        $config = new expAiConfig( eZINI::fetchFromFile( 'extension/expai/settings/expai.ini.append.php' ) );
        return new expAiToolContext( $config, $nodeId );
    }

    private function plan(): array
    {
        return array( 'plan' => 1, 'name' => 'AI landing ' . ++self::$counter, 'layout_type' => '1_column', 'main_language' => 'eng-GB',
                      'zones' => array( 'main' => array( array( 'definition' => 'hero', 'parameters' => array( 'title' => 'Welcome', 'level' => '1' ),
                                                                'translations' => array( 'ger-DE' => array( 'title' => 'Willkommen' ) ) ) ) ) );
    }

    private function layoutRows(): int
    {
        $rows = eZDB::instance()->arrayQuery( 'SELECT COUNT(*) AS n FROM explayouts_layout' );
        return (int)$rows[0]['n'];
    }

    public function testRightsNarrowerThanThePlan(): void
    {
        $node = $this->page();
        $nodeId = (int)$node->attribute( 'node_id' );
        $this->actAs( $this->contentEditor( false ) );
        $context = $this->context( $nodeId );
        $before = $this->layoutRows();

        try
        {
            ( new expAiToolCreateLayoutDraft( 'create_layout_draft' ) )->execute( array( 'plan' => $this->plan(), 'node_id' => $nodeId ), $context );
            $this->fail( 'a layout was written without explayouts/edit' );
        }
        catch ( expAiException $e )
        {
            $this->assertSame( 403, $e->getCode() );
            $this->assertSame( 'explayouts/edit', $e->arguments()['%missing'] );
            $this->assertStringContainsString( 'Administrator', $e->arguments()['%who'], 'who could do it' );
        }
        $this->assertSame( $before, $this->layoutRows(), 'no layout written' );
        $this->assertSame( 0, $context->draftCount() );

        // reading the options needs only explayouts/read
        $options = ( new expAiToolGetLayoutOptions( 'get_layout_options' ) )->execute( array(), $context );
        $this->assertContains( '1_column', array_column( $options['types'], 'identifier' ) );

        // the content part of the plan is still written: a content draft below the page
        list( $object, $version ) = $context->writer->createDraft( eZContentObjectTreeNode::fetch( $nodeId ), 'folder', array( 'name' => 'FAQ' ) );
        $this->assertSame( eZContentObjectVersion::STATUS_DRAFT, (int)$version->attribute( 'status' ) );
        $this->assertSame( (int)eZUser::currentUserID(), (int)$object->attribute( 'owner_id' ) );
    }

    public function testEditorWithLayoutRightGetsADraftAttached(): void
    {
        $node = $this->preparedPage();
        $nodeId = (int)$node->attribute( 'node_id' );
        $this->actAs( $this->contentEditor( true ) );
        $context = $this->context( $nodeId );

        // the editor's own request carries other fields, and the service state is not the default: the tool's values win
        $this->request = array( $_POST, expServiceBase::$trustRequest, expServiceBase::$postData );
        $_POST['plan'] = json_encode( array( 'plan' => 1, 'name' => 'From the request' ) );
        $_POST['refs'] = json_encode( array( 'item:1' => 999999 ) );
        expServiceBase::$trustRequest = false;
        expServiceBase::$postData = array( 'plan' => 'not a plan' );

        $plan = $this->plan();
        $result = ( new expAiToolCreateLayoutDraft( 'create_layout_draft' ) )->execute( array( 'plan' => $plan, 'node_id' => $nodeId ), $context );
        $this->assertSame( 'layout draft created (not published)', $result['status'] );
        $this->assertSame( 1, $context->draftCount() );
        $this->assertFalse( expServiceBase::$trustRequest, 'the request checks are back as they were' );
        $this->assertSame( array( 'plan' => 'not a plan' ), expServiceBase::$postData, 'the POST fields are back as they were' );
        $layout = expLayoutsLayout::fetch( $result['layout_id'] );
        $this->assertSame( $plan['name'], (string)$layout->attribute( 'name' ), 'the plan of the tool, not of the request' );
        $this->assertSame( 1, (int)$layout->attribute( 'status' ), 'a draft' );
        $this->assertEmpty( expLayoutsLayout::fetchByIdentifier( $result['identifier'], 2 ), 'nothing published' );
        $this->assertArrayNotHasKey( 'attach_error', $result['attached'], json_encode( $result['attached'] ) );
        $this->assertSame( $nodeId, $result['attached']['node_id'] );
        $this->assertFalse( $result['attached']['active'] );
        $rule = expLayoutsRule::fetch( $result['attached']['rule_id'] );
        $this->assertSame( 0, (int)$rule->attribute( 'enabled' ), 'the rule waits for the publish' );
        $this->assertSame( $result['identifier'], (string)$rule->attribute( 'activate_with_layout' ) );

        $blocks = array();
        foreach ( expLayoutsZone::fetchByLayout( $result['layout_id'], 1 ) as $zone )
            foreach ( expLayoutsBlock::fetchByZone( (int)$zone->attribute( 'id' ), 1 ) as $block )
                $blocks[] = (int)$block->attribute( 'id' );
        $this->assertCount( 1, $blocks );
        $changed = ( new expAiToolUpdateLayoutDraft( 'update_layout_draft' ) )->execute(
            array( 'layout_id' => $result['layout_id'], 'patch' => array( 'blocks' => array( (string)$blocks[0] => array( 'parameters' => array( 'title' => 'Hello' ) ) ) ) ), $context );
        $this->assertSame( array( 'status' => 'layout draft changed (not published)', 'layout_id' => $result['layout_id'], 'changed' => 1 ), $changed );
        $this->assertSame( 1, (int)expLayoutsLayout::fetch( $result['layout_id'] )->attribute( 'status' ), 'still a draft' );
        $this->assertFalse( expServiceBase::$trustRequest );
        $this->assertSame( array( 'plan' => 'not a plan' ), expServiceBase::$postData );
    }

    /** Without staged review a visible page (here: any published page) gets the draft but no waiting rule. */
    public function testWithoutReviewAVisiblePageGetsNoRule(): void
    {
        $nodeId = (int)$this->page()->attribute( 'node_id' );
        $this->actAs( $this->contentEditor( true ) );
        $before = (int)eZDB::instance()->arrayQuery( 'SELECT COUNT(*) AS n FROM explayouts_rule' )[0]['n'];

        $result = ( new expAiToolCreateLayoutDraft( 'create_layout_draft' ) )->execute( array( 'plan' => $this->plan(), 'node_id' => $nodeId ), $this->context( $nodeId ) );

        $this->assertSame( 1, (int)expLayoutsLayout::fetch( $result['layout_id'] )->attribute( 'status' ), 'the draft is written' );
        $this->assertSame( $nodeId, $result['attached']['node_id'] );
        $this->assertStringContainsString( 'hidden page prepared by the assistant', $result['attached']['attach_error'] );
        $this->assertSame( $before, (int)eZDB::instance()->arrayQuery( 'SELECT COUNT(*) AS n FROM explayouts_rule' )[0]['n'], 'no rule' );

        // the prefix alone, without the row expai writes with a page, is not enough
        $object = eZContentObjectTreeNode::fetch( $nodeId )->object();
        $object->setAttribute( 'remote_id', expAiPageTree::PAGE_PREFIX . bin2hex( random_bytes( 6 ) ) );
        $object->store();
        eZContentObjectTreeNode::hideSubTree( eZContentObjectTreeNode::fetch( $nodeId ) );
        $forged = ( new expAiToolCreateLayoutDraft( 'create_layout_draft' ) )->execute( array( 'plan' => $this->plan(), 'node_id' => $nodeId ), $this->context( $nodeId ) );
        $this->assertArrayHasKey( 'attach_error', $forged['attached'] );
        $this->assertSame( $before, (int)eZDB::instance()->arrayQuery( 'SELECT COUNT(*) AS n FROM explayouts_rule' )[0]['n'], 'still no rule' );
    }

    public function testAnotherEditorsDraftIsNotChanged(): void
    {
        $nodeId = (int)$this->page()->attribute( 'node_id' );
        $this->actAs( $this->contentEditor( true ) );
        $mine = ( new expAiToolCreateLayoutDraft( 'create_layout_draft' ) )->execute( array( 'plan' => $this->plan(), 'node_id' => $nodeId ), $this->context( $nodeId ) );
        $blockId = 0;
        foreach ( expLayoutsZone::fetchByLayout( $mine['layout_id'], 1 ) as $zone )
            foreach ( expLayoutsBlock::fetchByZone( (int)$zone->attribute( 'id' ), 1 ) as $block )
                $blockId = (int)$block->attribute( 'id' );
        $modified = (int)expLayoutsLayout::fetch( $mine['layout_id'] )->attribute( 'modified' );

        // a second editor with the same rights, in a conversation of its own
        $this->actAs( $this->contentEditor( true ) );
        try
        {
            ( new expAiToolUpdateLayoutDraft( 'update_layout_draft' ) )->execute(
                array( 'layout_id' => $mine['layout_id'], 'patch' => array( 'blocks' => array( (string)$blockId => array( 'parameters' => array( 'title' => 'Taken over' ) ) ) ) ),
                $this->context( $nodeId ) );
            $this->fail( 'changed a draft of another conversation' );
        }
        catch ( expAiException $e )
        {
            $this->assertSame( 403, $e->getCode() );
            $this->assertSame( array( '%id' => $mine['layout_id'] ), $e->arguments() );
        }
        $this->assertSame( $modified, (int)expLayoutsLayout::fetch( $mine['layout_id'] )->attribute( 'modified' ), 'unchanged' );
    }
}
