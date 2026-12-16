<?php
/**
 * A page plan whose estimate (layout text plus the translations) exceeds a limit says so and cannot be approved:
 * approve() refuses, the plan stays proposed and nothing is written, on a throwaway database.
 *
 * Run (installation root, its phpunit.xml): EXP_TEST_DB_USER=... EXP_TEST_DB_PASSWORD=... php vendor/bin/phpunit --no-coverage --group database --testsuite expai-database
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */
use PHPUnit\Framework\Attributes\Group;

#[Group( 'database' )]
class expAiLayoutPlanLimitsDbTest extends ezpDatabaseTestCase
{
    const ADMIN_ID = 14;
    const ALIAS = 'xtd.m';

    private ?eZUser $previousUser = null;
    private array $iniBackup = array();

    protected function setUp(): void
    {
        parent::setUp();
        $db = eZDB::instance();
        if ( expAiSchema::missingTables( $db ) )
        {
            list( , $errors ) = expAiSchema::ensure( $db );
            $this->assertSame( array(), $errors, 'the expai tables could not be created' );
        }
        eZContentLanguage::fetchByLocale( 'eng-GB', true );
        eZContentLanguage::fetchByLocale( 'ger-DE', true );
        eZContentLanguage::expireCache();
        $this->previousUser = eZUser::currentUser();
        eZUser::setCurrentlyLoggedInUser( eZUser::fetch( self::ADMIN_ID ), self::ADMIN_ID );
        $this->set( 'AISettings', 'Enabled', 'true' );
        $this->set( 'ProviderSettings', 'Providers', array( 'xtd' ) );
        $this->set( 'ProviderSettings', 'DefaultModel', self::ALIAS );
        $this->set( 'ProviderSettings', 'ProvidersWithoutPolicy', array( 'xtd' ) );
        foreach ( array( 'Type' => 'custom', 'Class' => 'expAiContentStubProvider', 'Label' => 'Stub (tests)', 'Region' => 'eu', 'Retention' => 'zdr', 'ApiKey' => 'stub-key' ) as $key => $value )
            $this->set( 'Provider_xtd', $key, $value );
        foreach ( array( 'Provider' => 'xtd', 'Id' => 'stub-model', 'Label' => 'Stub model', 'ToolUse' => 'native',
                         'Capabilities' => array( 'json_schema' ), 'InputPerMTok' => '1000', 'OutputPerMTok' => '5000' ) as $key => $value )
            $this->set( 'Model_' . self::ALIAS, $key, $value );
        $this->set( 'Pricing', 'Enabled', 'true' );
        $this->set( 'Budgets', 'SiteMonthly', '' );
        $this->set( 'Limits', 'MaxCostPerSitePerMonth', '' );
        $this->set( 'Limits', 'MaxCostPerUserPerDay', '' );
    }

    protected function tearDown(): void
    {
        $ini = eZINI::instance( 'expai.ini' );
        foreach ( array_reverse( $this->iniBackup ) as $entry )
        {
            list( $group, $name, $had, $old ) = $entry;
            if ( $had )
                $ini->setVariable( $group, $name, $old );
            else
                $ini->removeSetting( $group, $name );
        }
        $this->iniBackup = array();
        if ( $this->previousUser instanceof eZUser )
            eZUser::setCurrentlyLoggedInUser( $this->previousUser, (int) $this->previousUser->attribute( 'contentobject_id' ) );
        parent::tearDown();
    }

    private function set( string $group, string $name, $value ): void
    {
        $ini = eZINI::instance( 'expai.ini' );
        $had = $ini->hasVariable( $group, $name );
        $this->iniBackup[] = array( $group, $name, $had, $had ? $ini->variable( $group, $name ) : null );
        $ini->setVariable( $group, $name, $value );
    }

    private function counts(): array
    {
        $out = array();
        foreach ( array( 'ezcontentobject', 'ezcontentobject_version', 'explayouts_layout', 'expai_change' ) as $table )
        {
            $row = eZDB::instance()->arrayQuery( "SELECT COUNT(*) AS n FROM $table" );
            $out[$table] = (int) $row[0]['n'];
        }
        return $out;
    }

    private function proposed(): array
    {
        $thread = expAiThread::create( array( 'user_id' => self::ADMIN_ID, 'title' => 'Page plan limits', 'model_alias' => self::ALIAS,
                                              'scope' => array( 'subtrees' => array( 2 ) ) ) );
        $page = array( 'plan' => 1, 'name' => 'A landing page', 'layout_type' => '1_column', 'main_language' => 'eng-GB', 'zones' => array( 'main' => array(
            array( 'definition' => 'hero', 'parameters' => array( 'title' => 'Welcome', 'level' => '1' ) ) ) ) );
        $plan = expAiPlanner::propose( $thread, array( 'languages' => array( 'eng-GB', 'ger-DE' ), 'items' => array(
            array( 'action' => 'create', 'parent_node_id' => 2, 'class' => 'folder', 'languages' => array( 'eng-GB' ), 'summary' => 'The page object' ),
            array( 'action' => 'layout', 'parent' => 'item:1', 'page' => $page, 'languages' => array( 'eng-GB', 'ger-DE' ), 'summary' => 'The layout of the page' ),
        ) ), '', new expAiConfig() );
        return array( $thread, $plan );
    }

    public function testAPagePlanAboveALimitIsNotApprovedAndNothingIsWritten(): void
    {
        list( $thread, $plan ) = $this->proposed();
        $this->assertGreaterThan( 0, (int) $plan->estimate()['expected_micros'], 'the plan has a priced estimate' );
        $this->set( 'Limits', 'MaxCostPerUserPerDay', '0.0000001' );
        $before = $this->counts();

        try
        {
            expAiPlanner::approve( $thread, expAiPlan::fetchByID( (int) $plan->attribute( 'id' ) ), null, array(), new expAiConfig() );
            $this->fail( 'the plan must not be approved' );
        }
        catch ( expAiException $e )
        {
            $this->assertStringStartsWith( 'This plan needs about ', $e->getMessage() );
        }
        $this->assertSame( 'proposed', expAiPlan::fetchByID( (int) $plan->attribute( 'id' ) )->attribute( 'state' ) );
        $this->assertSame( $before, $this->counts() );
        $limits = ( new expAiPlanEstimate( new expAiConfig() ) )->limits( (int) $plan->estimate()['expected_micros'], self::ADMIN_ID );
        $this->assertFalse( $limits['ok'], 'the plan says it does not fit' );
    }
}
