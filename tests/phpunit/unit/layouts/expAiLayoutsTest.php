<?php
/**
 * The prompt panel of the layout editor (doc/layouts.md): expAiLayoutsGenerator (the request, reading the answer,
 * the repair, the refusal), expAiLayoutsRateLimit, expAiLayoutsProposals, expAiLayoutsPanel (when the editor page
 * gets the panel) and expAiLayoutsServerFunctions (generate and apply).
 *
 * The model is a stand-in (a sender that answers what the test says; nothing is sent anywhere), and so is the layout
 * spec service: it checks specs with the real validator and diff of explayouts_core (the DB-less classes and the
 * catalog fixture of its tests: EXPAI_TEST_EXPLAYOUTS_CORE, else extension/explayouts_core of the installation) and
 * writes nothing. Without explayouts_core's spec classes those tests are skipped.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/../core/expaicoretestcase.php';
foreach ( array( 'expailayoutsrefusedexception', 'expailayoutsgenerator', 'expailayoutsratelimit', 'expailayoutsproposals', 'expailayoutspanel',
                 'expailayoutsserverfunctions' ) as $expAiLayoutsFile )
{
    // the classes of this checkout (an installation's autoload may know an older expai without them)
    $expAiLayoutsClass = array( 'expailayoutsrefusedexception' => 'expAiLayoutsRefusedException', 'expailayoutsgenerator' => 'expAiLayoutsGenerator',
                                'expailayoutsratelimit' => 'expAiLayoutsRateLimit', 'expailayoutsproposals' => 'expAiLayoutsProposals',
                                'expailayoutspanel' => 'expAiLayoutsPanel', 'expailayoutsserverfunctions' => 'expAiLayoutsServerFunctions' )[$expAiLayoutsFile];
    if ( !class_exists( $expAiLayoutsClass ) )
        require_once dirname( __DIR__, 4 ) . '/classes/layouts/' . $expAiLayoutsFile . '.php';
}

/** The layout spec service as the panel uses it, on the catalog fixture of explayouts_core; writes nothing. */
class expAiLayoutsTestService
{
    public $applied = array();
    public $refuse = null;
    public $spec;

    public function __construct()
    {
        $this->spec = SpecCatalogFixture::spec( array(
            'header' => array( 'link' => array( 'layout' => 'header_footer', 'zone' => 'header' ) ),
            'main' => array( 'blocks' => array( array( 'type' => 'title', 'name' => 'Intro', 'view_type' => 'default', 'parameters' => array( 'title' => 'Spring' ) ) ) ),
        ) );
    }

    protected function layout()
    {
        return array( 'identifier' => 'spring', 'name' => 'Spring', 'type' => 'layout_2', 'group' => 'site', 'shared' => false );
    }

    public function getLayout( $ref )
    {
        if ( (string) $ref !== '12' && (string) $ref !== 'spring' )
            return array( 'ok' => false, 'error' => array( 'code' => 'not_found', 'message' => 'no layout' ) );
        return array( 'ok' => true, 'layout' => $this->layout(), 'spec' => $this->spec, 'fingerprint' => 'fp-1', 'revision' => 3, 'rules' => array() );
    }

    public function layoutTypes()
    {
        $types = array();
        foreach ( SpecCatalogFixture::catalog()['layout_types'] as $type )
            $types[] = $type + array( 'spec_allowed' => in_array( $type['group'], array( 'site', 'mail' ), true ) );
        return array( 'ok' => true, 'layout_types' => $types );
    }

    public function blockDefinitions( $only = null, $group = null )
    {
        $blocks = array();
        foreach ( SpecCatalogFixture::catalog()['blocks'] as $block )
            if ( $group === null || in_array( $group, $block['groups'], true ) )
            {
                $parameters = array();
                foreach ( $block['parameters'] as $name => $parameter )
                    $parameters[$name] = $parameter['schema'];
                $blocks[] = array( 'parameters' => $parameters ) + $block;
            }
        return array( 'ok' => true, 'blocks' => $blocks );
    }

    public function applySpec( $ref, $spec, array $options = array() )
    {
        if ( $this->refuse )
            return array( 'ok' => false, 'error' => array( 'code' => $this->refuse, 'message' => 'refused' ) );
        if ( isset( $options['base_fingerprint'] ) && $options['base_fingerprint'] !== 'fp-1' )
            return array( 'ok' => false, 'error' => array( 'code' => 'conflict', 'message' => 'changed' ) );
        $result = expLayoutsCoreSpecValidator::validate( $spec, SpecCatalogFixture::catalog(), SpecCatalogFixture::context( array( 'layout' => $this->layout() ) ) );
        if ( !$result['ok'] )
            return array( 'ok' => false, 'error' => array( 'code' => 'invalid_spec', 'message' => 'errors' ) ) + $result;
        if ( !empty( $options['dry_run'] ) )
            return array( 'ok' => true, 'dry_run' => true, 'layout' => 'spring', 'spec' => $result['spec'], 'warnings' => $result['warnings'],
                          'counts' => $result['counts'], 'fingerprint' => 'fp-1',
                          'diff' => expLayoutsCoreSpecDiff::diff( $this->spec, $result['spec'] ) );
        $this->applied[] = array( 'ref' => $ref, 'spec' => $result['spec'], 'options' => $options );
        return array( 'ok' => true, 'layout' => 'spring', 'draft_id' => 13, 'revision' => 4, 'history_id' => 77, 'fingerprint' => 'fp-2' );
    }
}

class expAiLayoutsTest extends expAiCoreTestCase
{
    /** @var array the requests the stand-in model got */
    protected $requests = array();

    /** @var array the answers it gives, in order (text, or array( text, stop_reason )) */
    protected $answers = array();

    /**
     * The first user fetched in a process starts parts of the kernel that change the error handler; done here, before
     * the tests, so PHPUnit does not count it against the first test of this file when the file runs alone.
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if ( expAiTestInstallation::unavailableReason() === null )
            eZUser::fetchByName( 'admin' );
    }

    protected function setUp(): void
    {
        parent::setUp();
        expAiLayoutsRateLimit::$counter = null;
        expAiLayoutsProposals::$memory = null;
        expAiLayoutsServerFunctions::$service = null;
        expAiLayoutsServerFunctions::$sender = null;
        expAiLayoutsPanel::$user = null;
        $this->cleanup( static function ()
        {
            expAiLayoutsRateLimit::$counter = null;
            expAiLayoutsProposals::$memory = null;
            expAiLayoutsServerFunctions::$service = null;
            expAiLayoutsServerFunctions::$sender = null;
            expAiLayoutsPanel::$user = null;
        } );
    }

    /** Loads the DB-less spec classes of explayouts_core and its catalog fixture, or skips */
    protected function requireSpecClasses(): void
    {
        $dirs = array_filter( array( getenv( 'EXPAI_TEST_EXPLAYOUTS_CORE' ) ?: '', EXPAI_TEST_ROOT . '/extension/explayouts_core' ) );
        foreach ( $dirs as $dir )
        {
            $files = array( 'classes/explayoutscorespecformat.php', 'classes/explayoutscorespecschema.php', 'classes/explayoutscorespecsanitizer.php',
                            'classes/explayoutscorespecvalidator.php', 'classes/explayoutscorespecdiff.php', 'tests/lib/speccatalogfixture.php' );
            $missing = array_filter( $files, function ( $file ) use ( $dir ) { return !is_file( $dir . '/' . $file ); } );
            if ( $missing )
                continue;
            foreach ( $files as $file )
                require_once $dir . '/' . $file;
            return;
        }
        $this->markTestSkipped( 'needs the layout spec classes of explayouts_core (with expLayoutsCoreSpecDiff) and its catalog fixture; set EXPAI_TEST_EXPLAYOUTS_CORE' );
    }

    /** @return callable the stand-in model */
    protected function sender()
    {
        return function ( array $request )
        {
            $this->requests[] = $request;
            $next = array_shift( $this->answers );
            if ( $next === null )
                $this->fail( 'the model was asked more often than the test expected' );
            list( $text, $stop ) = is_array( $next ) ? $next : array( $next, 'end_turn' );
            return array( array( 'content' => array( array( 'type' => 'text', 'text' => $text ) ), 'stop_reason' => $stop, 'model' => 'stub-model' ), null );
        };
    }

    protected function generator( ?expAiLayoutsTestService $service = null, array $settings = array() )
    {
        return new expAiLayoutsGenerator( $this->config( $settings ), $service ?: new expAiLayoutsTestService(), $this->sender() );
    }

    protected static function answer( array $zones, $note = 'Done.', array $extra = array() )
    {
        $spec = array( 'format' => 'exponential-layouts-spec', 'version' => 1, 'zones' => $zones ) + $extra;
        return json_encode( array( 'spec' => json_encode( $spec ), 'note' => $note ) );
    }

    protected static function landing()
    {
        return array( 'main' => array( 'blocks' => array(
            array( 'type' => 'title', 'name' => 'Hero', 'parameters' => array( 'title' => 'Grow with us', 'level' => 1 ) ),
            array( 'type' => 'two_columns', 'view_type' => 'two_columns_50_50', 'placeholders' => array(
                'left' => array( array( 'type' => 'rich_text', 'parameters' => array( 'content' => '<h2>Fast</h2><p>Pages in minutes.</p>' ) ) ),
                'right' => array( array( 'type' => 'rich_text', 'parameters' => array( 'content' => '<h2>Safe</h2><p>Drafts first.</p>' ) ) ),
            ) ),
            array( 'type' => 'title', 'name' => 'Contact', 'parameters' => array( 'title' => 'Write to us', 'use_link' => true, 'link' => 'mailto:info@example.com', 'link:link_type' => 'email' ) ),
        ) ) );
    }

    public function testAValidProposalIsCheckedAsADryRunWithItsDiff(): void
    {
        $this->requireSpecClasses();
        // the model also tries to rename and retype the layout: the layout part is never taken from it
        $this->answers = array( self::answer( self::landing(), 'A hero, two features and a contact line.',
                                              array( 'layout' => array( 'identifier' => 'other', 'type' => 'layout_1', 'shared' => true ) ) ) );
        $generator = $this->generator();
        $result = $generator->generate( 12, 'A landing page with a hero, features and a contact line' );

        $this->assertSame( 1, $result['attempts'] );
        $this->assertSame( 'spring', $result['layout']['identifier'] );
        $this->assertSame( 'layout_2', $result['spec']['layout']['type'], 'the layout keeps its type' );
        $this->assertSame( 'spring', $result['spec']['layout']['identifier'] );
        $this->assertFalse( $result['spec']['layout']['shared'] );
        $this->assertSame( 'fp-1', $result['fingerprint'] );
        $this->assertSame( 'A hero, two features and a contact line.', $result['note'] );
        $this->assertTrue( $result['changed'] );
        $this->assertGreaterThanOrEqual( 2, $result['diff']['summary']['added'] + $result['diff']['summary']['changed'], 'the new blocks are in the diff' );
        $this->assertNotEmpty( $result['lines'] );
        $this->assertArrayNotHasKey( 'header', $result['diff']['zones'], 'a zone the spec does not list is left as it is' );

        // the request: structured output, the catalog, the layout as it is and the description as data
        $request = $this->requests[0];
        $this->assertSame( expAiLayoutsGenerator::outputSchema(), $request['output_schema'] );
        $this->assertStringContainsString( 'exponential-layouts-spec', $request['system'] );
        $text = $request['messages'][0]['content'];
        $this->assertStringContainsString( 'Zones of this layout type: header, main, footer', $text );
        $this->assertStringContainsString( '"two_columns"', $text );
        $this->assertStringNotContainsString( 'mail_footer', $text, 'only the block types of the layout\'s group' );
        $this->assertStringContainsString( "<<<\nA landing page with a hero, features and a contact line\n>>>", $text );
        $this->assertStringContainsString( '"Spring"', $text, 'the current layout is sent' );
    }

    public function testAProposalWithErrorsIsRepairedOnceWithTheErrors(): void
    {
        $this->requireSpecClasses();
        $this->answers = array(
            self::answer( array( 'main' => array( 'blocks' => array( array( 'type' => 'carousel' ), array( 'type' => 'title', 'parameters' => array( 'title' => '<b>x</b>' ) ) ) ) ) ),
            self::answer( self::landing() ),
        );
        $result = $this->generator()->generate( 'spring', 'A landing page' );
        $this->assertSame( 2, $result['attempts'] );
        $this->assertCount( 2, $this->requests );
        $repair = $this->requests[1]['messages'];
        $this->assertCount( 3, $repair, 'the first request, the model\'s answer, the errors' );
        $this->assertSame( 'assistant', $repair[1]['role'] );
        $this->assertStringContainsString( '[unknown_block_type]', $repair[2]['content'] );
        $this->assertStringContainsString( '[markup_not_allowed]', $repair[2]['content'] );
        $this->assertStringContainsString( '/zones/main/blocks/0', $repair[2]['content'] );
    }

    public function testAnAnswerThatIsNoJsonIsRepairedAndAnUnsafeOneIsRefused(): void
    {
        $this->requireSpecClasses();
        $this->answers = array( 'Sure, here is a nice page!', self::answer( self::landing() ) );
        $this->assertSame( 2, $this->generator()->generate( 12, 'x' )['attempts'] );

        // unsafe values never pass: raw HTML, javascript: links; after the repair the proposal is refused with the errors
        $unsafe = self::answer( array( 'main' => array( 'blocks' => array(
            array( 'type' => 'html', 'parameters' => array( 'content' => '<script>alert(1)</script>' ) ),
            array( 'type' => 'title', 'parameters' => array( 'title' => 'Go', 'use_link' => true, 'link' => 'javascript:alert(1)', 'link:link_type' => 'url' ) ),
        ) ) ) );
        $this->answers = array( $unsafe, $unsafe );
        $this->requests = array();
        try
        {
            $this->generator()->generate( 12, 'x' );
            $this->fail( 'an unsafe proposal must be refused' );
        }
        catch ( expAiLayoutsRefusedException $e )
        {
            $codes = array_column( $e->errors, 'code' );
            $this->assertContains( 'raw_html_not_allowed', $codes );
            $this->assertContains( 'unsafe_url', $codes );
            $this->assertStringContainsString( 'did not pass the checks', $e->getMessage() );
        }
        $this->assertCount( 2, $this->requests, 'RepairAttempts=1: two requests at most' );

        // no repair at all with RepairAttempts=0
        $this->answers = array( 'no json' );
        $this->requests = array();
        $this->expectException( expAiLayoutsRefusedException::class );
        try
        {
            $this->generator( null, array( 'LayoutSettings' => array( 'RepairAttempts' => '0' ) ) )->generate( 12, 'x' );
        }
        finally
        {
            $this->assertCount( 1, $this->requests );
        }
    }

    public function testCutOffRefusedAndBadRequestsAreNotRead(): void
    {
        $this->requireSpecClasses();
        $this->answers = array( array( '{"spec": "{\"format', 'max_tokens' ) );
        $this->assertStringContainsString( 'cut off', $this->expectFailure( function () { $this->generator()->generate( 12, 'x' ); } )->getMessage() );
        $this->answers = array( array( '', 'refusal' ) );
        $this->assertStringContainsString( 'declined', $this->expectFailure( function () { $this->generator()->generate( 12, 'x' ); } )->getMessage() );

        $this->assertStringContainsString( 'describe', $this->expectFailure( function () { $this->generator()->generate( 12, "  \n " ); } )->getMessage() );
        $long = str_repeat( 'a', 2001 );
        $this->assertStringContainsString( 'too long', $this->expectFailure( function () use ( $long ) { $this->generator()->generate( 12, $long ); } )->getMessage() );
        $this->assertStringContainsString( 'not found', $this->expectFailure( function () { $this->generator()->generate( 999, 'x' ); } )->getMessage() );
        $service = new expAiLayoutsTestService();
        $service->refuse = 'access_denied';
        $this->answers = array( self::answer( self::landing() ) );
        $this->assertStringContainsString( 'may not change', $this->expectFailure( function () use ( $service ) { $this->generator( $service )->generate( 12, 'x' ); } )->getMessage() );
        $this->assertSame( array(), $this->answers, 'the model was asked before the service refused the write check' );
    }

    public function testReadingAnswers(): void
    {
        $spec = array( 'format' => 'exponential-layouts-spec', 'version' => 1, 'zones' => array( 'main' => array( 'blocks' => array() ) ) );
        $this->assertSame( $spec, expAiLayoutsGenerator::parse( json_encode( array( 'spec' => json_encode( $spec ), 'note' => '' ) ) )['spec'] );
        $this->assertSame( $spec, expAiLayoutsGenerator::parse( json_encode( array( 'spec' => $spec, 'note' => 'n' ) ) )['spec'], 'an object instead of the text' );
        $this->assertSame( $spec, expAiLayoutsGenerator::parse( "```json\n" . json_encode( $spec ) . "\n```" )['spec'], 'a bare spec' );
        $this->assertSame( 'invalid_json', expAiLayoutsGenerator::parse( '{"note": "no spec"}' )['error']['code'] );
        $this->assertSame( 'invalid_json', expAiLayoutsGenerator::parse( '{"spec": "not json", "note": ""}' )['error']['code'] );
        $this->assertSame( array( 'format' => 'exponential-layouts-spec', 'version' => 1, 'zones' => array() ),
                           expAiLayoutsGenerator::frame( array( 'format' => 'x', 'version' => 9, 'layout' => array( 'identifier' => 'y' ) ) ) );
    }

    public function testThePromptAndTheOutcomeAreLoggedWithoutSecrets(): void
    {
        $record = json_decode( expAiLayoutsGenerator::outcomeRecord( 'A landing page', array( 'identifier' => 'spring' ), 'invalid',
            array( array( 'code' => 'unsafe_url', 'path' => '/zones', 'message' => 'm' ) ), null ), true );
        $this->assertSame( array( 'layouts' => array( 'layout' => 'spring', 'prompt' => 'A landing page', 'outcome' => 'invalid',
                                                      'errors' => array( 'unsafe_url' ), 'spec' => null ) ), $record );
        $generator = $this->generator();
        $this->assertStringNotContainsString( 'ApiKey', $generator->systemPrompt() );
    }

    public function testTheCatalogIsShortenedForTheModel(): void
    {
        $blocks = array( array( 'identifier' => 'title', 'name' => 'Title', 'view_types' => array( 'default' ), 'parameters' => array(
            'title' => array( 'x-group' => 'content', 'x-format' => 'plain', 'x-type' => 'string' ),
            'level' => array( 'x-group' => 'design', 'x-type' => 'integer', 'anyOf' => array( array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 6 ) ) ),
            'secret' => array( 'x-hidden' => true ),
            'size' => array( 'x-group' => 'design', 'enum' => array( '', 'wide' ) ),
        ) ) );
        $full = expAiLayoutsGenerator::compactCatalog( $blocks );
        $this->assertEquals( array( 'level' => 'integer 1..6', 'size' => array( 'one of' => array( '', 'wide' ) ), 'title' => 'text' ), $full['title']['parameters'] );
        $this->assertArrayNotHasKey( 'secret', $full['title']['parameters'] );
        $short = expAiLayoutsGenerator::compactCatalog( $blocks, 120 );
        $this->assertSame( array( 'title' => 'text' ), $short['title']['parameters'] );
        $this->assertSame( array( 'level', 'size' ), $short['title']['design_parameters'] );
        $tiny = expAiLayoutsGenerator::compactCatalog( $blocks, 10 );
        $this->assertSame( array( 'title' ), $tiny['title']['parameters'] );
    }

    public function testTheRateLimitPerUser(): void
    {
        $asked = array();
        expAiLayoutsRateLimit::$counter = function ( $user, $action, $since ) use ( &$asked ) { $asked[] = array( $user, $action, $since ); return 3; };
        $config = $this->config( array( 'LayoutSettings' => array( 'RateLimitRequests' => '4', 'RateLimitWindow' => '600' ) ) );
        expAiLayoutsRateLimit::check( $config, 14, 10000 );
        $this->assertSame( array( array( 14, 'layouts:generate', 9400 ) ), $asked );
        $config = $this->config( array( 'LayoutSettings' => array( 'RateLimitRequests' => '3', 'RateLimitWindow' => '600' ) ) );
        $e = $this->expectFailure( function () use ( $config ) { expAiLayoutsRateLimit::check( $config, 14, 10000 ); } );
        $this->assertStringContainsString( 'many layout proposals', $e->getMessage() );
        $this->assertSame( 429, $e->getCode() );
        $config = $this->config( array( 'LayoutSettings' => array( 'RateLimitRequests' => '0' ) ) );
        expAiLayoutsRateLimit::check( $config, 14, 10000 );
        $this->assertCount( 2, $asked, 'a limit of 0 counts nothing' );
    }

    public function testProposalsBelongToTheirUserAndExpire(): void
    {
        expAiLayoutsProposals::$memory = array();
        $id = expAiLayoutsProposals::put( array( 'user_id' => 14, 'layout' => 'spring', 'spec' => array(), 'fingerprint' => 'fp' ), 1000 );
        $this->assertMatchesRegularExpression( '/^[0-9a-f]{24}$/', $id );
        $this->assertSame( 'spring', expAiLayoutsProposals::get( $id, 14, 1001 )['layout'] );
        $this->assertNull( expAiLayoutsProposals::get( $id, 15, 1001 ), 'another user' );
        $this->assertNull( expAiLayoutsProposals::get( $id, 14, 1000 + expAiLayoutsProposals::TTL + 1 ), 'too old' );
        $this->assertNull( expAiLayoutsProposals::get( '../x', 14, 1001 ) );
        for ( $i = 0; $i < expAiLayoutsProposals::MAX + 2; $i++ )
            expAiLayoutsProposals::put( array( 'user_id' => 14, 'layout' => 'l' . $i ), 1000 );
        $this->assertCount( expAiLayoutsProposals::MAX, expAiLayoutsProposals::$memory );
    }

    public function testThePanelIsOnlyThereWhenEverythingItNeedsIs(): void
    {
        if ( !class_exists( 'expLayoutsCoreSpecService' ) )
            eval( 'class expLayoutsCoreSpecService { public function applySpec() {} }' );
        $admin = $this->asUser( 'admin' );
        $this->useSettings( array( 'AISettings' => array( 'Enabled' => 'false' ) ) );
        $this->assertSame( 'switched_off', expAiLayoutsPanel::unavailable() );
        $this->assertNull( expAiLayoutsPanel::editorAddOn(), 'no AI: nothing of expai on the editor page' );
        $this->useSettings( array( 'AISettings' => array( 'Enabled' => 'true', 'ApiKey' => '' ), 'ProviderSettings' => array( 'Providers' => array( 'anthropic' ), 'DefaultModel' => '' ) ) );
        $this->assertSame( 'not_configured', expAiLayoutsPanel::unavailable() );
        $this->assertNull( expAiLayoutsPanel::editorAddOn(), 'no provider: nothing either' );

        $this->useMockProvider( array( 'LayoutSettings' => array( 'Enabled' => 'false' ) ) );
        $this->assertSame( 'disabled', expAiLayoutsPanel::unavailable() );
        $this->useMockProvider();
        if ( class_exists( 'expLayoutsCoreSpecTables' ) && expLayoutsCoreSpecTables::exists() !== true )
            $this->markTestSkipped( 'explayouts_core is installed without its history table' );
        $this->assertSame( '', expAiLayoutsPanel::unavailable() );
        $addOn = expAiLayoutsPanel::editorAddOn();
        $this->assertSame( 'expai-layouts', $addOn['name'] );
        $this->assertSame( array( 'javascript/expai_layouts.js' ), $addOn['javascripts'] );
        $this->assertSame( array( 'stylesheets/expai_layouts.css' ), $addOn['stylesheets'] );
        $this->assertStringEndsWith( '/ezjscore/call', $addOn['data']['call'] );
        $this->assertSame( 2000, $addOn['data']['max_prompt'] );
        $this->assertArrayHasKey( 'apply', $addOn['data']['texts'] );
        if ( class_exists( 'expLayoutsUIEditorAddOns' ) )
            $this->assertSame( array( 'expai-layouts' ), expLayoutsUIEditorAddOns::collect( array( 'expAiLayoutsPanel' ) )['names'] );

        eZUser::setCurrentlyLoggedInUser( eZUser::fetch( eZUser::anonymousId() ), eZUser::anonymousId(), eZUser::NO_SESSION_REGENERATE );
        $this->assertSame( 'policy', expAiLayoutsPanel::unavailable() );
        $this->assertNull( expAiLayoutsPanel::editorAddOn() );
        $this->assertNotNull( $admin );
    }

    public function testGenerateAndApplyThroughTheServerFunctions(): void
    {
        $this->requireSpecClasses();
        $this->keepSession();
        $admin = $this->asUser( 'admin' );
        $this->useMockProvider();
        $service = new expAiLayoutsTestService();
        expAiLayoutsServerFunctions::$service = $service;
        expAiLayoutsServerFunctions::$sender = $this->sender();
        expAiLayoutsRateLimit::$counter = function () { return 0; };
        if ( class_exists( 'ezxFormToken' ) )
            ezxFormToken::setIsEnabled( false );

        $this->post( array( 'layout' => '12', 'prompt' => 'A landing page' ), 'GET' );
        $this->assertStringContainsString( 'POST', $this->expectFailure( function () { expAiLayoutsServerFunctions::generate( array() ); } )->getMessage() );
        $this->post( array( 'layout' => 'x; drop', 'prompt' => 'A landing page' ) );
        $this->assertStringContainsString( 'Open a layout', $this->expectFailure( function () { expAiLayoutsServerFunctions::generate( array() ); } )->getMessage() );

        $this->answers = array( self::answer( self::landing() ) );
        $this->post( array( 'layout' => '12', 'prompt' => 'A landing page' ) );
        $generated = expAiLayoutsServerFunctions::generate( array() );
        $this->assertMatchesRegularExpression( '/^[0-9a-f]{24}$/', $generated['proposal'] );
        $this->assertTrue( $generated['changed'] );
        $this->assertSame( array(), $service->applied, 'generate writes nothing' );

        // a refused proposal answers its errors, not a failure
        $bad = self::answer( array( 'nope' => array( 'blocks' => array() ) ) );
        $this->answers = array( $bad, $bad );
        $refused = expAiLayoutsServerFunctions::generate( array() );
        $this->assertSame( array( 'unknown_zone' ), array_values( array_unique( array_column( $refused['errors'], 'code' ) ) ) );

        // apply writes the proposal of this session, with its fingerprint and an idempotency key; a second click answers the same
        $this->post( array( 'proposal' => $generated['proposal'] ) );
        $applied = expAiLayoutsServerFunctions::apply( array() );
        $this->assertTrue( $applied['applied'] );
        $this->assertSame( 77, $applied['history_id'] );
        $this->assertCount( 1, $service->applied );
        $this->assertSame( 'spring', $service->applied[0]['ref'] );
        $this->assertSame( 'fp-1', $service->applied[0]['options']['base_fingerprint'] );
        $this->assertSame( 'expai:' . $generated['proposal'], $service->applied[0]['options']['idempotency_key'] );
        $this->assertArrayNotHasKey( 'dry_run', $service->applied[0]['options'] );
        $this->assertSame( $applied, expAiLayoutsServerFunctions::apply( array() ) );
        $this->assertCount( 1, $service->applied );

        // a proposal id that is not of this session, and a conflict
        $this->post( array( 'proposal' => str_repeat( 'a', 24 ) ) );
        $this->assertStringContainsString( 'no longer available', $this->expectFailure( function () { expAiLayoutsServerFunctions::apply( array() ); } )->getMessage() );
        $this->answers = array( self::answer( self::landing() ) );
        $this->post( array( 'layout' => '12', 'prompt' => 'Again' ) );
        $second = expAiLayoutsServerFunctions::generate( array() );
        $service->refuse = 'conflict';
        $this->post( array( 'proposal' => $second['proposal'] ) );
        $this->assertTrue( expAiLayoutsServerFunctions::apply( array() )['conflict'] );

        // the rate limit and the policy
        expAiLayoutsRateLimit::$counter = function () { return 1000; };
        $this->post( array( 'layout' => '12', 'prompt' => 'A landing page' ) );
        $this->assertStringContainsString( 'many layout proposals', $this->expectFailure( function () { expAiLayoutsServerFunctions::generate( array() ); } )->getMessage() );
        $this->useMockProvider( array( 'LayoutSettings' => array( 'Enabled' => 'false' ) ) );
        $this->assertStringContainsString( 'switched off', $this->expectFailure( function () { expAiLayoutsServerFunctions::generate( array() ); } )->getMessage() );
        $this->useMockProvider();
        eZUser::setCurrentlyLoggedInUser( eZUser::fetch( eZUser::anonymousId() ), eZUser::anonymousId(), eZUser::NO_SESSION_REGENERATE );
        $this->assertStringContainsString( 'do not have access', $this->expectFailure( function () { expAiLayoutsServerFunctions::apply( array() ); } )->getMessage() );
        $this->assertNotNull( $admin );
    }
}
