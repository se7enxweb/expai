<?php
/**
 * Proposing a plan with a page writes nothing but the plan: the row counts of the content objects, their versions,
 * the tree, the layouts, the draft log and the staged changes are the same before and after propose() and after the
 * propose_plan tool ran, on a throwaway database.
 *
 * Run (installation root, its phpunit.xml): EXP_TEST_DB_USER=... EXP_TEST_DB_PASSWORD=... php vendor/bin/phpunit --no-coverage --group database --testsuite expai-database
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */
use PHPUnit\Framework\Attributes\Group;

#[Group( 'database' )]
class expAiLayoutPlanWritesNothingDbTest extends ezpDatabaseTestCase
{
    const ADMIN_ID = 14;

    /** @var string[] the tables that must not change while a plan is proposed */
    private const WATCHED = array( 'ezcontentobject', 'ezcontentobject_version', 'ezcontentobject_tree', 'ezcontentobject_attribute',
                                   'explayouts_layout', 'expai_draft_log', 'expai_change' );

    private ?eZUser $previousUser = null;

    protected function setUp(): void
    {
        parent::setUp();
        $db = eZDB::instance();
        if ( expAiSchema::missingTables( $db ) )
        {
            list( , $errors ) = expAiSchema::ensure( $db );
            $this->assertSame( array(), $errors, 'the expai tables could not be created' );
        }
        $this->assertTrue( expAiThread::available(), 'the thread tables exist' );
        $this->previousUser = eZUser::currentUser();
        eZUser::setCurrentlyLoggedInUser( eZUser::fetch( self::ADMIN_ID ), self::ADMIN_ID );
    }

    protected function tearDown(): void
    {
        if ( $this->previousUser instanceof eZUser )
            eZUser::setCurrentlyLoggedInUser( $this->previousUser, (int) $this->previousUser->attribute( 'contentobject_id' ) );
        parent::tearDown();
    }

    /** @return array table => row count, for the watched tables that exist in this database */
    private function counts(): array
    {
        $db = eZDB::instance();
        $out = array();
        foreach ( self::WATCHED as $table )
        {
            $rows = $db->arrayQuery( "SHOW TABLES LIKE '" . $db->escapeString( $table ) . "'" );
            if ( !$rows )
                continue;
            $row = $db->arrayQuery( "SELECT COUNT(*) AS n FROM $table" );
            $out[$table] = (int) $row[0]['n'];
        }
        return $out;
    }

    private function thread(): expAiThread
    {
        return expAiThread::create( array( 'user_id' => self::ADMIN_ID, 'title' => 'Plan without writes' ) );
    }

    private function input(): array
    {
        $page = array( 'plan' => 1, 'name' => 'A landing page', 'layout_type' => '1_column', 'main_language' => 'eng-GB', 'zones' => array( 'main' => array(
            array( 'definition' => 'hero', 'parameters' => array( 'title' => 'Welcome', 'level' => '1' ) ) ) ) );
        return array( 'languages' => array( 'eng-GB' ), 'items' => array(
            array( 'action' => 'create', 'parent_node_id' => 2, 'class' => 'folder', 'languages' => array( 'eng-GB' ), 'summary' => 'The page object' ),
            array( 'action' => 'layout', 'parent' => 'item:1', 'page' => $page, 'languages' => array( 'eng-GB' ), 'summary' => 'The layout of the page' ),
        ) );
    }

    public function testProposeStoresThePlanAndNothingElse(): void
    {
        $thread = $this->thread();
        $before = $this->counts();
        $this->assertArrayHasKey( 'ezcontentobject', $before );
        $plan = expAiPlanner::propose( $thread, $this->input(), '', new expAiConfig( eZINI::fetchFromFile( 'extension/expai/settings/expai.ini.append.php' ) ) );
        $this->assertSame( 'proposed', $plan->attribute( 'state' ) );
        $this->assertCount( 2, $plan->items() );
        $this->assertSame( 'layout', $plan->items()[1]['action'] );
        $this->assertSame( $before, $this->counts() );
    }

    public function testProposePlanToolResultWritesNothing(): void
    {
        $thread = $this->thread();
        $config = new expAiConfig( eZINI::fetchFromFile( 'extension/expai/settings/expai.ini.append.php' ) );
        $context = new expAiToolContext( $config, 0, $thread->conversation() );
        $before = $this->counts();
        $result = ( new expAiToolProposePlan( 'propose_plan' ) )->execute( $this->input(), $context );
        $this->assertSame( 2, $result['items'] );
        $this->assertStringContainsString( 'nothing is staged or written yet', $result['status'] );
        $this->assertSame( $before, $this->counts() );
    }
}
