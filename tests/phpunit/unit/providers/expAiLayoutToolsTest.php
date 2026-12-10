<?php
/**
 * The layout tools (get_layout_options, create_layout_draft, update_layout_draft) with a fake service seam and fake
 * rights: which services they call with which fields, what they return, and how they refuse (missing rights, staged
 * review threads, published layouts, invalid plans). No database, no model.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expaiprovidertesthelpers.php';

/** The fakes every layout tool of the test shares: the policies the user has, canned service answers, the calls. */
trait expAiLayoutToolFakes
{
    /** @var string[] "module/function" the user has */
    public $has = array( 'expai/write', 'explayouts/read', 'explayouts/edit' );

    /** @var array method => envelope (or a callable( args, post ) returning one) */
    public $answers = array();

    /** @var array list of array( method, args, post ) */
    public $calls = array();

    /** @var string[] the roles rolesWith() reports */
    public $roles = array( 'Layout editors' );

    protected function userHas( expAiToolContext $context, $module, $function )
    {
        return in_array( $module . '/' . $function, $this->has, true );
    }

    protected function callService( $method, array $args = array(), ?array $post = null )
    {
        $this->calls[] = array( $method, $args, $post );
        if ( !isset( $this->answers[$method] ) )
            return array( 'ok' => false, 'error' => array( 'code' => 500, 'message' => 'no fake answer for ' . $method ) );
        $answer = $this->answers[$method];
        return is_callable( $answer ) ? $answer( $args, $post ) : $answer;
    }

    protected function rolesWith( $module, $function )
    {
        return $this->roles;
    }

    /** @var expAiLayoutTestStager|null the stager of a staged thread */
    public $stager = null;

    /** @var array problems the validator reports for a plan or patch */
    public $problems = array();

    /** @var string[] languages the user may not write layouts in */
    public $deniedLanguages = array();

    /** @var array node id => why the user may not attach a layout to it */
    public $nodeRefusals = array();

    /** @var array what the checks were asked: list of array( check, arguments ) */
    public $checks = array();

    protected function layoutStager( expAiToolContext $context )
    {
        return $this->stager;
    }

    protected function planProblems( array $plan, $refs )
    {
        $this->checks[] = array( 'plan', array( $plan, $refs ) );
        return $this->problems;
    }

    protected function patchProblems( $layoutID, array $patch )
    {
        $this->checks[] = array( 'patch', array( $layoutID, $patch ) );
        return $this->problems;
    }

    protected function languagesNotEditable( array $languages )
    {
        $this->checks[] = array( 'languages', $languages );
        return array_values( array_intersect( $languages, $this->deniedLanguages ) );
    }

    protected function nodeRefusal( $nodeID )
    {
        $this->checks[] = array( 'node', (int) $nodeID );
        return isset( $this->nodeRefusals[(int) $nodeID] ) ? $this->nodeRefusals[(int) $nodeID] : '';
    }

    /** @var array node id => why a layout is not attached to it without staged review (not a page in preparation) */
    public $directRefusals = array();

    protected function directAttachRefusal( $nodeID )
    {
        return isset( $this->directRefusals[(int) $nodeID] ) ? $this->directRefusals[(int) $nodeID] : '';
    }
}

/** The stager of a staged thread, in memory: what was staged, and the layouts its accepted changes wrote. */
class expAiLayoutTestStager
{
    public $staged = array();

    public $applied = array();

    public function stageLayout( array $payload, array $preview, $language, $nodeID, $layoutID, $baseValue, $key = '' )
    {
        $this->staged[] = compact( 'payload', 'preview', 'language', 'nodeID', 'layoutID', 'baseValue', 'key' );
        return array( 'status' => 'staged for the editor\'s review', 'change_ids' => array( count( $this->staged ) ),
                      'layout_key' => $key !== '' ? $key : 'abcdef0123456789', 'language' => $language, 'blocks' => expAiLayoutChange::blockCount( $preview ) );
    }

    public function appliedLayoutIDs()
    {
        return $this->applied;
    }
}

class expAiLayoutTestGetOptions extends expAiToolGetLayoutOptions
{
    use expAiLayoutToolFakes;
}

class expAiLayoutTestCreate extends expAiToolCreateLayoutDraft
{
    use expAiLayoutToolFakes;
}

class expAiLayoutTestUpdate extends expAiToolUpdateLayoutDraft
{
    use expAiLayoutToolFakes;
}

/** The registry's view of a siteaccess where explayouts is active, and of one where it is not. */
class expAiLayoutTestActiveOptions extends expAiToolGetLayoutOptions
{
    protected function activeExtensions()
    {
        return array( 'expservices', 'explayouts' );
    }
}

class expAiLayoutTestInactiveOptions extends expAiToolGetLayoutOptions
{
    protected function activeExtensions()
    {
        return array( 'expservices' );
    }
}

class expAiLayoutToolsTest extends expAiProviderTestCase
{
    /** A tool context without a database: no user lookup, no conversation; the layouts 40 and 41 are its own drafts. */
    private function context( $staged = false, array $settings = array(), array $own = array( 40, 41 ) )
    {
        $context = ( new ReflectionClass( 'expAiToolContext' ) )->newInstanceWithoutConstructor();
        $context->config = $this->config( $settings );
        $context->nodeID = 2;
        $context->conversation = null;
        $context->staged = $staged;
        $context->layoutDrafts = $own;
        return $context;
    }

    private static function ok( $data )
    {
        return array( 'ok' => true, 'data' => $data, 'meta' => array() );
    }

    private static function error( $code, $message, array $meta = array() )
    {
        $answer = array( 'ok' => false, 'error' => array( 'code' => $code, 'message' => $message ) );
        if ( $meta )
            $answer['meta'] = $meta;
        return $answer;
    }

    private static function plan()
    {
        return array( 'plan' => 1, 'name' => 'Landing', 'layout_type' => '1_column', 'main_language' => 'eng-GB',
                      'zones' => array( 'main' => array( array( 'definition' => 'hero', 'parameters' => array( 'title' => 'Welcome' ) ) ) ) );
    }

    private function creator()
    {
        $tool = new expAiLayoutTestCreate( 'create_layout_draft' );
        $tool->answers = array(
            'createDraftFromPlan' => self::ok( array( 'id' => 41, 'identifier' => 'landing', 'status' => 1, 'preview' => 'explayouts/layout_preview/41/1', 'blocks' => 1 ) ),
            'attachToNode' => self::ok( array( 'rule_id' => 7, 'enabled' => false, 'activate_with_layout' => 'landing', 'existing_rule' => null ) ),
        );
        return $tool;
    }

    /** @return expAiException the exception $run throws */
    private function refusal( callable $run )
    {
        try
        {
            $run();
        }
        catch ( expAiException $e )
        {
            return $e;
        }
        $this->fail( 'not refused' );
    }

    public function testToolsAreOfferedOnlyWithExplayoutsActive(): void
    {
        $this->assertTrue( class_exists( 'expLayoutsServices' ), 'the services of explayouts are loadable in this run' );
        $this->assertTrue( expAiLayoutTool::layoutsActive( array( 'expservices', 'explayouts' ) ), 'active and its service class defined' );
        $this->assertFalse( expAiLayoutTool::layoutsActive( array( 'expservices' ) ), 'explayouts not active' );
        $this->assertFalse( expAiLayoutTool::layoutsActive( array() ) );

        // the shipped settings list the three tools with their classes
        $config = $this->config();
        foreach ( array( 'get_layout_options' => 'expAiToolGetLayoutOptions', 'create_layout_draft' => 'expAiToolCreateLayoutDraft',
                         'update_layout_draft' => 'expAiToolUpdateLayoutDraft' ) as $name => $class )
        {
            $this->assertContains( $name, $config->arr( 'ToolSettings', 'Tools' ) );
            $this->assertSame( $class, $config->get( 'Tool_' . $name, 'Class' ) );
            $tool = new $class( $name );
            $this->assertSame( expAiLayoutTool::layoutsActive(), $tool->available( $config ), $name . ' follows the extension' );
        }
        $this->assertFalse( ( new expAiToolGetLayoutOptions( 'get_layout_options' ) )->writes() );
        $this->assertTrue( ( new expAiToolCreateLayoutDraft( 'create_layout_draft' ) )->writes() );
        $this->assertTrue( ( new expAiToolUpdateLayoutDraft( 'update_layout_draft' ) )->writes() );

        // the registry leaves them out where explayouts is not active
        $registry = new expAiToolRegistry( $this->config( array( 'ToolSettings' => array( 'Tools' => array( 'create_draft', 'get_layout_options', 'create_layout_draft', 'update_layout_draft' ) ) ) ), false );
        foreach ( array( 'get_layout_options', 'create_layout_draft', 'update_layout_draft' ) as $name )
            $this->assertSame( expAiLayoutTool::layoutsActive(), $registry->get( $name ) !== null, $name );
        $this->assertNotNull( $registry->get( 'create_draft' ), 'the content tools stay' );

        // with explayouts active the registry offers the tool, without it not
        $this->assertTrue( ( new expAiLayoutTestActiveOptions( 'get_layout_options' ) )->available( $config ) );
        $this->assertFalse( ( new expAiLayoutTestInactiveOptions( 'get_layout_options' ) )->available( $config ) );
        foreach ( array( 'expAiLayoutTestActiveOptions' => true, 'expAiLayoutTestInactiveOptions' => false ) as $class => $offered )
        {
            $registry = new expAiToolRegistry( $this->config( array( 'ToolSettings' => array( 'Tools' => array( 'create_draft', 'get_layout_options' ) ),
                                                                     'Tool_get_layout_options' => array( 'Class' => $class ) ) ), false );
            $this->assertSame( $offered, $registry->get( 'get_layout_options' ) instanceof $class, $class );
            $this->assertNotNull( $registry->get( 'create_draft' ) );
        }
    }

    public function testGetLayoutOptionsReturnsTypesAndDefinitions(): void
    {
        $tool = new expAiLayoutTestGetOptions( 'get_layout_options' );
        $hero = array( 'identifier' => 'hero', 'name' => 'Hero', 'category' => 'content', 'view_types' => array( 'default', 'dark' ),
                       'has_collection' => false, 'is_container' => false,
                       'parameters' => array( array( 'name' => 'title', 'label' => 'Title', 'type' => 'text', 'content' => true, 'translatable' => true ),
                                              array( 'name' => 'level', 'label' => 'Level', 'type' => 'select', 'options' => array( '1' => 'H1', '2' => 'H2' ),
                                                     'content' => false, 'translatable' => false ) ),
                       'translatable_fields' => array() );
        $list = array( 'identifier' => 'list', 'name' => 'List', 'category' => 'content', 'view_types' => array( 'default' ), 'has_collection' => true,
                       'is_container' => false, 'parameters' => array(), 'translatable_fields' => array( 'items.title' ) );
        $tool->answers = array( 'types' => self::ok( array( array( 'identifier' => '1_column', 'name' => 'One column', 'zones' => array( 'main' ) ) ) ),
                                'blockDefinitions' => self::ok( array( $hero, $list ) ) );

        $result = $tool->execute( array(), $this->context() );
        $this->assertSame( array( 'types', 'blockDefinitions' ), array_column( $tool->calls, 0 ) );
        $this->assertSame( array( array( 'identifier' => '1_column', 'name' => 'One column', 'zones' => array( 'main' ) ) ), $result['types'] );
        $this->assertSame( array( 'hero', 'list' ), array_column( $result['block_definitions'], 'identifier' ) );
        $this->assertSame( array( 'title' => 'text, translatable', 'level' => 'select' ), $result['block_definitions'][0]['parameters'], 'compact without blocks' );
        $this->assertArrayNotHasKey( 'options', $result['block_definitions'][0] );
        $this->assertStringContainsString( '"plan": 1', $result['plan_format'] );
        $this->assertStringContainsString( 'item:<n>', $result['plan_format'] );

        $tool->calls = array();
        $result = $tool->execute( array( 'blocks' => array( 'hero', 'nope' ) ), $this->context() );
        $this->assertSame( array( 'hero' ), array_column( $result['block_definitions'], 'identifier' ) );
        $this->assertSame( $hero['parameters'], $result['block_definitions'][0]['parameters'], 'full entries for the blocks asked for' );
        $this->assertSame( array( 'nope' ), $result['unknown_blocks'] );
        $this->assertSame( 'Read the layout types and block definitions', $tool->stepText( array() ) );
    }

    public function testGetLayoutOptionsNeedsOnlyTheReadRight(): void
    {
        $tool = new expAiLayoutTestGetOptions( 'get_layout_options' );
        $tool->has = array( 'explayouts/read' );
        $tool->answers = array( 'types' => self::ok( array() ), 'blockDefinitions' => self::ok( array() ) );
        $this->assertSame( array(), $tool->execute( array(), $this->context() )['types'], 'no expai/write, no explayouts/edit needed' );

        $tool->has = array( 'expai/write', 'explayouts/edit' );
        $tool->calls = array();
        $e = $this->refusal( function () use ( $tool ) { $tool->execute( array(), $this->context() ); } );
        $this->assertSame( 403, $e->getCode() );
        $this->assertSame( 'explayouts/read', $e->arguments()['%missing'] );
        $this->assertSame( array(), $tool->calls, 'no service was called' );
    }

    public function testCreateLayoutDraftCreatesAndAttaches(): void
    {
        $tool = $this->creator();
        $context = $this->context( false, array(), array() );
        $refs = array( 'item:1' => 57 );
        $result = $tool->execute( array( 'plan' => self::plan(), 'refs' => $refs, 'node_id' => 99 ), $context );

        $this->assertSame( array( 'createDraftFromPlan', 'attachToNode' ), array_column( $tool->calls, 0 ) );
        $this->assertSame( array(), $tool->calls[0][1] );
        $this->assertSame( array( 'plan' => json_encode( self::plan() ), 'refs' => json_encode( $refs ) ), $tool->calls[0][2], 'plan and refs as POST fields' );
        $this->assertSame( array( 41, 99 ), $tool->calls[1][1], 'the new draft on the node' );
        $this->assertNull( $tool->calls[1][2] );

        $this->assertSame( 'layout draft created (not published)', $result['status'] );
        $this->assertSame( array( 41, 'landing', 'explayouts/layout_preview/41/1', 1 ),
                           array( $result['layout_id'], $result['identifier'], $result['preview'], $result['blocks'] ) );
        $this->assertSame( array( 'node_id' => 99, 'rule_id' => 7, 'active' => false, 'existing_rule' => null ), $result['attached'] );
        $this->assertStringContainsString( 'published', $result['note'] );
        $this->assertSame( 1, $context->draftCount(), 'one draft counted' );
        $this->assertSame( array( 41 ), $context->layoutDrafts, 'the draft belongs to the conversation' );
        $this->assertSame( 'Created the layout draft "%name"', $tool->stepText( array() ) );
        $this->assertSame( array( '%name' => 'landing' ), $tool->stepArguments( array(), $result ) );
    }

    public function testImageNodeIsPassedThroughAndTheOptionsExplainIt(): void
    {
        $plan = self::plan();
        $plan['zones']['main'][0]['parameters'] = array( 'title' => 'Welcome', 'image_node' => 71 );
        $tool = $this->creator();
        $tool->execute( array( 'plan' => $plan ), $this->context( false, array(), array() ) );
        $sent = json_decode( $tool->calls[0][2]['plan'], true );
        $this->assertSame( 71, $sent['zones']['main'][0]['parameters']['image_node'] );
        $this->assertArrayNotHasKey( 'image_url', $sent['zones']['main'][0]['parameters'] );

        $format = expAiToolGetLayoutOptions::PLAN_FORMAT;
        foreach ( array( 'image_node', 'never use an image from the web', 'image_alt empty', 'open point' ) as $needle )
            $this->assertStringContainsString( $needle, $format );
    }

    public function testCreateLayoutDraftWithoutNodeIsNotAttached(): void
    {
        $tool = $this->creator();
        $result = $tool->execute( array( 'plan' => self::plan() ), $this->context() );
        $this->assertSame( array( 'createDraftFromPlan' ), array_column( $tool->calls, 0 ) );
        $this->assertSame( array( 'plan' => json_encode( self::plan() ) ), $tool->calls[0][2], 'no refs field without refs' );
        $this->assertNull( $result['attached'] );
    }

    public function testCreateLayoutDraftReportsAFailedAttachWithTheDraft(): void
    {
        $tool = $this->creator();
        $tool->answers['attachToNode'] = self::error( 403, 'No access to node 99' );
        $result = $tool->execute( array( 'plan' => self::plan(), 'node_id' => 99 ), $this->context() );
        $this->assertSame( 41, $result['layout_id'], 'the draft exists' );
        $this->assertSame( array( 'node_id' => 99, 'attach_error' => 'No access to node 99' ), $result['attached'] );
    }

    /** Without staged review the rule is written only for a page in preparation: any other node gets the draft alone. */
    public function testCreateLayoutDraftAttachesOnlyToAPageInPreparationWithoutReview(): void
    {
        $tool = $this->creator();
        $tool->directRefusals[2] = 'not a page in preparation';
        $result = $tool->execute( array( 'plan' => self::plan(), 'node_id' => 2 ), $this->context() );
        $this->assertSame( array( 'createDraftFromPlan' ), array_column( $tool->calls, 0 ), 'attachToNode is not called' );
        $this->assertSame( array( 'node_id' => 2, 'attach_error' => 'not a page in preparation' ), $result['attached'] );
    }

    public function testInvalidPlanReturnsEveryProblem(): void
    {
        $tool = $this->creator();
        $problems = array( array( 'path' => 'zones.main.0.definition', 'message' => 'Unknown block definition "x".' ),
                           array( 'path' => 'main_language', 'message' => 'The site does not have this language.' ) );
        $tool->answers['createDraftFromPlan'] = self::error( 422, 'The request is not valid: zones.main.0.definition: Unknown block definition "x". | main_language: The site does not have this language.',
                                                             array( 'problems' => $problems ) );
        $context = $this->context();
        $e = $this->refusal( function () use ( $tool, $context ) { $tool->execute( array( 'plan' => self::plan(), 'node_id' => 99 ), $context ); } );
        $this->assertSame( 422, $e->getCode() );
        $this->assertSame( 'The layout service %service refused the call: %error', $e->getMessage() );
        $this->assertStringContainsString( 'Unknown block definition "x".', $e->arguments()['%error'] );
        $this->assertStringContainsString( 'The site does not have this language.', $e->arguments()['%error'] );
        $this->assertSame( array( 'createDraftFromPlan' ), array_column( $tool->calls, 0 ), 'nothing attached' );
        $this->assertSame( 0, $context->draftCount(), 'nothing counted' );

        $e = $this->refusal( function () use ( $tool, $context ) { $tool->execute( array( 'plan' => 'not an object' ), $context ); } );
        $this->assertSame( 'Give the page plan as an object (see get_layout_options).', $e->getMessage() );
    }

    public function testMissingLayoutRightIsReportedWithWhoCouldDoIt(): void
    {
        $tool = $this->creator();
        $tool->has = array( 'expai/write', 'explayouts/read' );
        $tool->roles = array( 'Administrator', 'Layout editors' );
        $context = $this->context();
        $e = $this->refusal( function () use ( $tool, $context ) { $tool->execute( array( 'plan' => self::plan(), 'node_id' => 99 ), $context ); } );
        $this->assertSame( 403, $e->getCode() );
        $this->assertSame( 'explayouts/edit', $e->arguments()['%missing'] );
        $text = strtr( $e->getMessage(), $e->arguments() );
        $this->assertStringContainsString( 'explayouts/edit', $text );
        $this->assertStringContainsString( 'Administrator, Layout editors', $text, 'who could do it' );
        $this->assertStringContainsString( 'content drafts', $text, 'the content tools keep working' );
        $this->assertSame( array(), $tool->calls, 'no service was called' );
        $this->assertSame( 0, $context->draftCount() );

        $tool->roles = array();
        $e = $this->refusal( function () use ( $tool, $context ) { $tool->execute( array( 'plan' => self::plan() ), $context ); } );
        $this->assertStringContainsString( 'an administrator', strtr( $e->getMessage(), $e->arguments() ) );

        $updater = new expAiLayoutTestUpdate( 'update_layout_draft' );
        $updater->has = array( 'expai/write' );
        $e = $this->refusal( function () use ( $updater, $context ) { $updater->execute( array( 'layout_id' => 41, 'patch' => array( 'blocks' => array( '3' => array( 'position' => 0 ) ) ) ), $context ); } );
        $this->assertSame( 'explayouts/edit', $e->arguments()['%missing'] );
        $this->assertSame( array(), $updater->calls );
    }

    public function testMissingExpaiWriteRightIsReported(): void
    {
        $tool = $this->creator();
        $tool->has = array( 'explayouts/read' );
        $e = $this->refusal( function () use ( $tool ) { $tool->execute( array( 'plan' => self::plan() ), $this->context() ); } );
        $this->assertSame( 'expai/write, explayouts/edit', $e->arguments()['%missing'] );
        $this->assertSame( array(), $tool->calls );
    }

    public function testStagedThreadWithoutAThreadRefusesLayoutWrites(): void
    {
        $context = $this->context( true );
        foreach ( array( array( $this->creator(), array( 'plan' => self::plan(), 'node_id' => 99 ) ),
                         array( new expAiLayoutTestUpdate( 'update_layout_draft' ), array( 'layout_id' => 41, 'patch' => array( 'blocks' => array( '3' => array( 'position' => 1 ) ) ) ) ) ) as $case )
        {
            list( $tool, $input ) = $case;
            $e = $this->refusal( function () use ( $tool, $input, $context ) { $tool->execute( $input, $context ); } );
            $this->assertStringContainsString( 'staged review', $e->getMessage() );
            $this->assertSame( array(), $tool->calls, $tool->name() . ' wrote nothing' );
        }
    }

    /** The answer of the service "layout" for the draft 41: hero 3 in main. */
    private static function layoutData( $status = 1 )
    {
        return array( 'id' => 41, 'identifier' => 'landing', 'name' => 'Landing', 'layout_type' => '1_column', 'status' => $status, 'main_language' => 'eng-GB',
                      'zones' => array( array( 'identifier' => 'main', 'blocks' => array(
                          array( 'id' => 3, 'definition' => 'hero', 'view_type' => 'default', 'position' => 0, 'parent_id' => 0,
                                 'parameters' => array( 'title' => 'Welcome' ), 'translations' => array(), 'collection' => null ) ) ) ),
                      'rules' => array( array( 'id' => 7, 'targets' => array( array( 'type' => 'node', 'value' => '99' ) ) ) ), 'translation_status' => array() );
    }

    public function testStagedCreateIsValidatedAndStagedWithoutAWrite(): void
    {
        $tool = $this->creator();
        $tool->stager = new expAiLayoutTestStager();
        $context = $this->context( true, array(), array() );
        $plan = self::plan();
        $plan['zones']['main'][0]['translations'] = array( 'ger-DE' => array( 'title' => 'Willkommen' ) );
        $result = $tool->execute( array( 'plan' => $plan, 'refs' => array( 'item:1' => 57 ), 'node_id' => 99 ), $context );

        $this->assertSame( array(), $tool->calls, 'no layout service is called: nothing is written' );
        $this->assertSame( array( array( 'plan', array( $plan, array( 'item:1' => 57 ) ) ), array( 'languages', array( 'eng-GB', 'ger-DE' ) ), array( 'node', 99 ) ),
                           $tool->checks, 'the plan, the languages and the page are checked when the layout is proposed' );
        $this->assertCount( 1, $tool->stager->staged );
        $staged = $tool->stager->staged[0];
        $this->assertSame( expAiLayoutChange::createPayload( $plan, array( 'item:1' => 57 ), 99 ), $staged['payload'] );
        $this->assertSame( expAiLayoutChange::createPreview( $plan, 99 ), $staged['preview'] );
        $this->assertSame( array( 'eng-GB', 99, 0, '', '' ), array( $staged['language'], $staged['nodeID'], $staged['layoutID'], $staged['baseValue'], $staged['key'] ) );
        $this->assertSame( array( 1 ), $result['change_ids'] );
        $this->assertSame( 'abcdef0123456789', $result['layout_key'] );
        $this->assertStringContainsString( 'layout_key', $result['note'], 'the model learns how to revise the proposal' );
        $this->assertSame( 0, $context->draftCount(), 'a proposal is not a draft' );
        $this->assertSame( array(), $context->layoutDrafts );
        $this->assertSame( 'Proposed the layout "%name" for review', $tool->stepText( array() ) );
        $this->assertSame( array( '%name' => 'Landing' ), $tool->stepArguments( array( 'plan' => $plan ), $result ) );

        // a revision names the key of the open proposal
        $tool->execute( array( 'plan' => $plan, 'layout_key' => 'abcdef0123456789' ), $context );
        $this->assertSame( 'abcdef0123456789', $tool->stager->staged[1]['key'] );
        $this->assertSame( 0, $tool->stager->staged[1]['nodeID'] );
    }

    public function testStagedCreateReportsEveryProblemAndStagesNothing(): void
    {
        $tool = $this->creator();
        $tool->stager = new expAiLayoutTestStager();
        $tool->problems = array( array( 'path' => 'zones.main.0.definition', 'message' => 'Unknown block definition "x".' ),
                                 array( 'path' => 'main_language', 'message' => 'The site does not have this language.' ) );
        $e = $this->refusal( function () use ( $tool ) { $tool->execute( array( 'plan' => self::plan(), 'node_id' => 99 ), $this->context( true ) ); } );
        $this->assertSame( 422, $e->getCode() );
        $this->assertSame( 'The layout service %service refused the call: %error', $e->getMessage() );
        $this->assertSame( 'layouts::createDraftFromPlan', $e->arguments()['%service'] );
        $this->assertSame( 'The request is not valid: zones.main.0.definition: Unknown block definition "x". | main_language: The site does not have this language.',
                           $e->arguments()['%error'], 'every problem, as the service words them' );
        $this->assertSame( array(), $tool->stager->staged );
        $this->assertSame( array(), $tool->calls );
    }

    public function testStagedCreateChecksTheLayoutRightsOfTheEditor(): void
    {
        $tool = $this->creator();
        $tool->stager = new expAiLayoutTestStager();
        $tool->has = array( 'expai/write', 'explayouts/read' );
        $e = $this->refusal( function () use ( $tool ) { $tool->execute( array( 'plan' => self::plan() ), $this->context( true ) ); } );
        $this->assertSame( 'explayouts/edit', $e->arguments()['%missing'], 'staged or not, the layout right is needed' );

        $tool->has = array( 'expai/write', 'explayouts/read', 'explayouts/edit' );
        $tool->deniedLanguages = array( 'eng-GB' );
        $e = $this->refusal( function () use ( $tool ) { $tool->execute( array( 'plan' => self::plan() ), $this->context( true ) ); } );
        $this->assertSame( 403, $e->getCode() );
        $this->assertSame( array( '%languages' => 'eng-GB' ), $e->arguments() );

        $tool->deniedLanguages = array();
        $tool->nodeRefusals = array( 99 => 'No edit access to node 99' );
        $e = $this->refusal( function () use ( $tool ) { $tool->execute( array( 'plan' => self::plan(), 'node_id' => 99 ), $this->context( true ) ); } );
        $this->assertSame( 403, $e->getCode() );
        $this->assertSame( 'No edit access to node 99', $e->arguments()['%why'] );
        $this->assertSame( array(), $tool->stager->staged );
    }

    public function testStagedUpdateIsComparedWithTheDraftAndStaged(): void
    {
        $tool = new expAiLayoutTestUpdate( 'update_layout_draft' );
        $tool->stager = new expAiLayoutTestStager();
        $tool->answers = array( 'layout' => self::ok( self::layoutData() ) );
        $patch = array( 'blocks' => array( '3' => array( 'parameters' => array( 'title' => 'Hello' ) ) ) );
        $context = $this->context( true, array(), array() );
        $tool->stager->applied = array( 41 );
        $result = $tool->execute( array( 'layout_id' => 41, 'patch' => $patch ), $context );

        $this->assertSame( array( array( 'layout', array( 41 ), null ) ), $tool->calls, 'the draft is read, never written' );
        $this->assertSame( array( array( 'patch', array( 41, $patch ) ), array( 'languages', array( 'eng-GB' ) ) ), $tool->checks );
        $staged = $tool->stager->staged[0];
        $this->assertSame( expAiLayoutChange::updatePayload( 41, $patch ), $staged['payload'] );
        $this->assertSame( expAiLayoutChange::updatePreview( self::layoutData(), $patch ), $staged['preview'] );
        $this->assertSame( array( 'eng-GB', 99, 41, expAiLayoutChange::baseValue( self::layoutData(), $patch ), 'layout-41' ),
                           array( $staged['language'], $staged['nodeID'], $staged['layoutID'], $staged['baseValue'], $staged['key'] ) );
        $this->assertSame( array( 1 ), $result['change_ids'] );
        $this->assertSame( 41, $result['layout_id'] );

        // the values of the draft: nothing to review
        $tool->calls = array();
        $same = $tool->execute( array( 'layout_id' => 41, 'patch' => array( 'blocks' => array( '3' => array( 'parameters' => array( 'title' => 'Welcome' ) ) ) ) ), $context );
        $this->assertSame( 'nothing to stage: the values equal the layout draft', $same['status'] );
        $this->assertCount( 1, $tool->stager->staged );

        // a layout draft this thread did not write is not changed
        $tool->stager->applied = array();
        $e = $this->refusal( function () use ( $tool, $patch, $context ) { $tool->execute( array( 'layout_id' => 41, 'patch' => $patch ), $context ); } );
        $this->assertSame( 403, $e->getCode() );
    }

    public function testStagedUpdateOfAPublishedLayoutOrAnInvalidPatchIsRefused(): void
    {
        $tool = new expAiLayoutTestUpdate( 'update_layout_draft' );
        $tool->stager = new expAiLayoutTestStager();
        $tool->answers = array( 'layout' => self::ok( self::layoutData( 2 ) ) );
        $patch = array( 'blocks' => array( '3' => array( 'parameters' => array( 'title' => 'Hello' ) ) ) );
        $e = $this->refusal( function () use ( $tool, $patch ) { $tool->execute( array( 'layout_id' => 41, 'patch' => $patch ), $this->context( true ) ); } );
        $this->assertSame( 409, $e->getCode() );

        $tool->answers = array( 'layout' => self::ok( self::layoutData() ) );
        $tool->problems = array( array( 'path' => 'blocks.3.parameters.nope', 'message' => 'Unknown parameter "nope".' ) );
        $e = $this->refusal( function () use ( $tool, $patch ) { $tool->execute( array( 'layout_id' => 41, 'patch' => $patch ), $this->context( true ) ); } );
        $this->assertSame( 422, $e->getCode() );
        $this->assertStringContainsString( 'blocks.3.parameters.nope: Unknown parameter "nope".', $e->arguments()['%error'] );
        $this->assertSame( array(), $tool->stager->staged );
    }

    /** A staged layout change as the stager stores it. */
    private static function stagedChange( array $payload, $baseHash = '' )
    {
        return new expAiChange( array( 'id' => 9, 'datatype' => expAiLayoutChange::KIND, 'attribute_identifier' => expAiLayoutChange::KIND,
                                       'new_key' => $payload['action'] === 'create' ? 'abcdef0123456789' : expAiLayoutChange::updateKey( $payload['layout_id'] ),
                                       'proposed' => expAiLayoutChange::encode( $payload ), 'base_hash' => $baseHash, 'decision' => 'accepted' ) );
    }

    public function testAnAcceptedNewLayoutIsWrittenInOneCallAsTheEditor(): void
    {
        $tool = $this->creator();
        $refs = array( 'item:1' => 57 );
        $result = $tool->applyStaged( self::stagedChange( expAiLayoutChange::createPayload( self::plan(), $refs, 99 ) ), $this->context() );
        $this->assertSame( array( 'createDraftFromPlan', 'attachToNode' ), array_column( $tool->calls, 0 ), 'one write of the layout, then the rule that waits' );
        $this->assertSame( array( 'plan' => json_encode( self::plan() ), 'refs' => json_encode( $refs ) ), $tool->calls[0][2] );
        $this->assertSame( array( 41, 99 ), $tool->calls[1][1] );
        $this->assertSame( array( 'create', 41, 'landing', 'explayouts/layout_preview/41/1' ),
                           array( $result['action'], $result['layout_id'], $result['identifier'], $result['preview'] ) );
        $this->assertSame( 7, $result['attached']['rule_id'] );
        $this->assertFalse( $result['attached']['active'], 'nothing goes live' );
    }

    public function testAcceptingChecksTheRightsOfTheEditorAgain(): void
    {
        $tool = $this->creator();
        $tool->has = array( 'expai/write', 'explayouts/read' );
        $e = $this->refusal( function () use ( $tool ) { $tool->applyStaged( self::stagedChange( expAiLayoutChange::createPayload( self::plan(), array(), 99 ) ), $this->context() ); } );
        $this->assertSame( 403, $e->getCode() );
        $this->assertSame( 'explayouts/edit', $e->arguments()['%missing'] );
        $this->assertSame( array(), $tool->calls, 'the staged proposal is no permission' );
    }

    public function testAnAcceptedPatchIsWrittenUnlessTheDraftChangedMeanwhile(): void
    {
        $patch = array( 'blocks' => array( '3' => array( 'parameters' => array( 'title' => 'Hello' ) ) ) );
        $payload = expAiLayoutChange::updatePayload( 41, $patch );
        $hash = expAiChange::hash( expAiLayoutChange::baseValue( self::layoutData(), $patch ) );
        $tool = new expAiLayoutTestUpdate( 'update_layout_draft' );
        $tool->answers = array( 'layout' => self::ok( self::layoutData() ), 'updateDraft' => self::ok( array( 'id' => 41, 'changed' => 1 ) ) );
        $result = $tool->applyStaged( self::stagedChange( $payload, $hash ), $this->context() );
        $this->assertSame( array( 'layout', 'updateDraft' ), array_column( $tool->calls, 0 ) );
        $this->assertSame( array( 'patch' => json_encode( $patch ) ), $tool->calls[1][2] );
        $this->assertSame( array( 'update', 41, 1 ), array( $result['action'], $result['layout_id'], $result['changed'] ) );
        $this->assertArrayNotHasKey( 'conflict', $result );

        $changed = self::layoutData();
        $changed['zones'][0]['blocks'][0]['parameters']['title'] = 'Edited by a colleague';
        $tool->answers['layout'] = self::ok( $changed );
        $tool->calls = array();
        $conflict = $tool->applyStaged( self::stagedChange( $payload, $hash ), $this->context() );
        $this->assertTrue( $conflict['conflict'] );
        $this->assertSame( array( 'layout' ), array_column( $tool->calls, 0 ), 'not written over' );

        $tool->answers['layout'] = self::ok( self::layoutData( 2 ) );
        $e = $this->refusal( function () use ( $tool, $payload, $hash ) { $tool->applyStaged( self::stagedChange( $payload, $hash ), $this->context() ); } );
        $this->assertSame( 409, $e->getCode() );
    }

    public function testUpdateLayoutDraftPassesThePatch(): void
    {
        $tool = new expAiLayoutTestUpdate( 'update_layout_draft' );
        $tool->answers = array( 'updateDraft' => self::ok( array( 'id' => 41, 'changed' => 1 ) ) );
        $patch = array( 'blocks' => array( '3' => array( 'parameters' => array( 'title' => 'Hello' ) ) ) );
        $context = $this->context();
        $result = $tool->execute( array( 'layout_id' => 41, 'patch' => $patch ), $context );
        $this->assertSame( array( array( 'updateDraft', array( 41 ), array( 'patch' => json_encode( $patch ) ) ) ), $tool->calls );
        $this->assertSame( array( 'status' => 'layout draft changed (not published)', 'layout_id' => 41, 'changed' => 1 ), $result );
        $this->assertSame( 0, $context->draftCount(), 'a change of the same draft is not a new draft' );
        $this->assertSame( 'Changed the layout draft %id', $tool->stepText( array() ) );
        $this->assertSame( array( '%id' => 41 ), $tool->stepArguments( array( 'layout_id' => 41 ), $result ) );

        $e = $this->refusal( function () use ( $tool, $context ) { $tool->execute( array( 'layout_id' => 41 ), $context ); } );
        $this->assertSame( 'Give the changes as a patch object with blocks.', $e->getMessage() );
    }

    public function testUpdatePublishedLayoutIsRefused(): void
    {
        $tool = new expAiLayoutTestUpdate( 'update_layout_draft' );
        $tool->answers = array( 'updateDraft' => self::error( 409, 'The layout 40 is published and is not changed. Call createDraftOf with the id 40 and change the draft it returns.' ) );
        $e = $this->refusal( function () use ( $tool ) { $tool->execute( array( 'layout_id' => 40, 'patch' => array( 'blocks' => array( '3' => array( 'position' => 1 ) ) ) ), $this->context() ); } );
        $this->assertSame( 409, $e->getCode() );
        $this->assertSame( 'The layout %id is published; only layout drafts are changed. Tell the editor to make a draft of it in the layout editor first.', $e->getMessage() );
        $this->assertSame( array( '%id' => 40 ), $e->arguments() );
    }

    public function testDraftLimitCountsLayoutDrafts(): void
    {
        $tool = $this->creator();
        $context = $this->context( false, array( 'AssistantSettings' => array( 'MaxDraftsPerConversation' => 1 ) ) );
        $tool->execute( array( 'plan' => self::plan() ), $context );
        $tool->calls = array();
        $e = $this->refusal( function () use ( $tool, $context ) { $tool->execute( array( 'plan' => self::plan() ), $context ); } );
        $this->assertStringContainsString( 'limit', $e->getMessage() );
        $this->assertSame( array(), $tool->calls );
    }

    public function testNoToolCallsAPublishService(): void
    {
        $called = array();
        foreach ( array( new expAiLayoutTestGetOptions( 'get_layout_options' ), $this->creator(), new expAiLayoutTestUpdate( 'update_layout_draft' ) ) as $tool )
        {
            $tool->answers += array( 'types' => self::ok( array() ), 'blockDefinitions' => self::ok( array() ), 'updateDraft' => self::ok( array( 'id' => 41, 'changed' => 1 ) ) );
            $input = $tool instanceof expAiToolGetLayoutOptions ? array()
                   : ( $tool instanceof expAiToolCreateLayoutDraft ? array( 'plan' => self::plan(), 'node_id' => 99 )
                                                                   : array( 'layout_id' => 41, 'patch' => array( 'blocks' => array( '3' => array( 'position' => 0 ) ) ) ) );
            $tool->execute( $input, $this->context() );
            $called = array_merge( $called, array_column( $tool->calls, 0 ) );
        }
        sort( $called );
        $this->assertSame( array( 'attachToNode', 'blockDefinitions', 'createDraftFromPlan', 'types', 'updateDraft' ), $called );
        foreach ( array( 'expAiToolGetLayoutOptions', 'expAiToolCreateLayoutDraft', 'expAiToolUpdateLayoutDraft', 'expAiLayoutTool' ) as $class )
        {
            $source = (string) file_get_contents( ( new ReflectionClass( $class ) )->getFileName() );
            $this->assertDoesNotMatchRegularExpression( '/->publish\s*\(|createDraftOf|\'publish\'/i', $source, $class . ' names no publish service' );
        }
    }

    public function testUpdateOfAForeignDraftIsRefused(): void
    {
        $tool = new expAiLayoutTestUpdate( 'update_layout_draft' );
        $tool->answers = array( 'updateDraft' => self::ok( array( 'id' => 77, 'changed' => 1 ) ) );
        $context = $this->context( false, array(), array( 41 ) );
        $e = $this->refusal( function () use ( $tool, $context ) { $tool->execute( array( 'layout_id' => 77, 'patch' => array( 'blocks' => array( '3' => array( 'position' => 0 ) ) ) ), $context ); } );
        $this->assertSame( 403, $e->getCode() );
        $this->assertSame( 'Only layout drafts created in this conversation are changed; the layout %id was not. Tell the editor what to change in the layout editor instead.', $e->getMessage() );
        $this->assertSame( array( '%id' => 77 ), $e->arguments() );
        $this->assertSame( array(), $tool->calls, 'no service was called' );

        // a draft this step created is its own
        $creator = $this->creator();
        $creator->answers['createDraftFromPlan']['data']['id'] = 77;
        $creator->execute( array( 'plan' => self::plan() ), $context );
        $this->assertSame( 1, $tool->execute( array( 'layout_id' => 77, 'patch' => array( 'blocks' => array( '3' => array( 'position' => 0 ) ) ) ), $context )['changed'] );
    }

    public function testTheDraftsOfEarlierTurnsAreReadFromTheMessages(): void
    {
        $use = static function ( $id, $name ) { return array( 'type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => array() ); };
        $result = static function ( $id, $data, $error = false ) { return array( 'type' => 'tool_result', 'tool_use_id' => $id, 'content' => json_encode( $data ), 'is_error' => $error ); };
        $messages = array(
            array( 'role' => 'user', 'content' => 'Make a landing page' ),
            array( 'role' => 'assistant', 'content_json' => json_encode( array( $use( 'a', 'create_layout_draft' ), $use( 'b', 'create_layout_draft' ), $use( 'c', 'get_node' ) ) ) ),
            array( 'role' => 'user', 'content' => array( $result( 'a', array( 'layout_id' => 41 ) ), $result( 'b', array( 'layout_id' => 42 ), true ),
                                                         $result( 'c', array( 'layout_id' => 43 ) ), $result( 'x', array( 'layout_id' => 44 ) ) ) ),
            // a result in an assistant message is not a tool result
            array( 'role' => 'assistant', 'content_json' => json_encode( array( $result( 'a', array( 'layout_id' => 45 ) ) ) ) ),
        );
        $this->assertSame( array( 41 ), expAiLayoutTool::createdLayoutIDs( $messages ), 'only successful create_layout_draft results' );

        // a reused id: a result answers only the call of the assistant message directly before it
        $reused = array(
            array( 'role' => 'assistant', 'content_json' => json_encode( array( $use( 'r', 'create_layout_draft' ) ) ) ),
            array( 'role' => 'user', 'content' => array( $result( 'r', array( 'layout_id' => 50 ) ) ) ),
            array( 'role' => 'assistant', 'content_json' => json_encode( array( $use( 'r', 'get_node' ) ) ) ),
            array( 'role' => 'user', 'content' => array( $result( 'r', array( 'layout_id' => 51 ) ) ) ),
            array( 'role' => 'user', 'content' => array( $result( 'r', array( 'layout_id' => 52 ) ) ) ),
        );
        $this->assertSame( array( 50 ), expAiLayoutTool::createdLayoutIDs( $reused ) );
        $late = array(
            array( 'role' => 'assistant', 'content_json' => json_encode( array( $use( 'q', 'create_layout_draft' ) ) ) ),
            array( 'role' => 'user', 'content' => 'Something else' ),
            array( 'role' => 'user', 'content' => array( $result( 'q', array( 'layout_id' => 60 ) ) ) ),
        );
        $this->assertSame( array(), expAiLayoutTool::createdLayoutIDs( $late ), 'not directly after the call' );
    }

    public function testServiceErrorsOfServerFailuresAreCut(): void
    {
        $long = str_repeat( 'x', 1000 );
        $tool = $this->creator();
        $tool->answers['createDraftFromPlan'] = self::error( 500, $long );
        $e = $this->refusal( function () use ( $tool ) { $tool->execute( array( 'plan' => self::plan() ), $this->context() ); } );
        $this->assertSame( 200, mb_strlen( $e->arguments()['%error'] ), 'data(): 200 characters for a 500' );
        $this->assertStringStartsWith( str_repeat( 'x', 150 ), $e->arguments()['%error'] );

        $tool = $this->creator();
        $tool->answers['attachToNode'] = self::error( 503, $long );
        $attached = $tool->execute( array( 'plan' => self::plan(), 'node_id' => 99 ), $this->context() )['attached'];
        $this->assertSame( 200, mb_strlen( $attached['attach_error'] ), 'errorOf(): 200 characters for a 503' );

        $tool = $this->creator();
        $tool->answers['attachToNode'] = self::error( 403, $long );
        $this->assertGreaterThan( 400, mb_strlen( $tool->execute( array( 'plan' => self::plan(), 'node_id' => 99 ), $this->context() )['attached']['attach_error'] ),
                                  'a refusal keeps its explanation' );
    }
}
