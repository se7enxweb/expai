<?php
/**
 * The page plan of propose_plan: item action layout, the object tree with parent references, plan-level languages,
 * sources and open points, the location, and the estimate of layout text and translations. No database and no model:
 * the checks that need the installation (nodes, classes, the layout validator) are replaced by a planner subclass.
 * Nothing is stored by any of these calls.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/../providers/expaiprovidertesthelpers.php';

/** The planner with the installation replaced: three site languages, nodes 5 and 7 readable, a few classes. */
class expAiLayoutPlanTestPlanner extends expAiPlanner
{
    /** @var string[] */
    public static $site = array( 'ger-DE', 'eng-GB', 'fre-FR' );

    /** @var array problems the layout validator reports */
    public static $problems = array();

    /** @var array the page plans the validator was asked about */
    public static $asked = array();

    protected static function siteLanguages()
    {
        return self::$site;
    }

    protected static function checkCreateAt( expAiThread $thread, array &$item, $parentID, array $scope )
    {
        if ( !in_array( (int) $parentID, array( 5, 7 ), true ) )
            return 'The location does not exist or you may not read it.';
        $item['target']['parent_node_id'] = (int) $parentID;
        $item['target_name'] = 'Node ' . (int) $parentID;
        return '';
    }

    protected static function checkNode( expAiThread $thread, array &$item )
    {
        if ( !in_array( (int) $item['target']['parent_node_id'], array( 5, 7 ), true ) )
            return 'The location does not exist or you may not read it.';
        $item['target_name'] = 'Node ' . (int) $item['target']['parent_node_id'];
        return '';
    }

    protected static function checkExisting( expAiThread $thread, array &$item )
    {
        $item['target_name'] = 'Object ' . (int) $item['target']['object_id'];
        return '';
    }

    protected static function targetName( array $item )
    {
        return $item['target_name'] !== '' ? (string) $item['target_name'] : '#' . (int) $item['target']['parent_node_id'];
    }

    protected static function classExists( $identifier )
    {
        return in_array( $identifier, array( 'landing_page', 'faq', 'faq_entry', 'article' ), true );
    }

    protected static function pageProblems( array $page )
    {
        self::$asked[] = $page;
        return self::$problems;
    }

    /** @return array array( items, meta ) */
    public static function assembleFor( expAiThread $thread, array $input, expAiConfig $config )
    {
        return static::assemble( $thread, $input, $config );
    }
}

class expAiLayoutPlanTest extends expAiProviderTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        expAiLayoutPlanTestPlanner::$site = array( 'ger-DE', 'eng-GB', 'fre-FR' );
        expAiLayoutPlanTestPlanner::$problems = array();
        expAiLayoutPlanTestPlanner::$asked = array();
    }

    private function thread( array $scope = array() )
    {
        return new expAiThread( array( 'scope_json' => json_encode( $scope ) ) );
    }

    /** @return array the page plan of a landing page about a hill, with a hero and an FAQ block that lists entries */
    private static function page( array $refs = array(), $main = 'ger-DE' )
    {
        return array( 'plan' => 1, 'name' => 'Koenigstuhl', 'layout_type' => '1_column', 'main_language' => $main, 'zones' => array( 'main' => array(
            array( 'definition' => 'hero', 'parameters' => array( 'title' => 'Der Koenigstuhl', 'image_url' => 'https://example.org/a.jpg', 'image_node' => 77 ) ),
            array( 'definition' => 'faq', 'collection' => array( 'type' => 'manual', 'items' => array_map( function ( $n ) { return array( 'object' => 'item:' . $n ); }, $refs ) ) ),
        ) ) );
    }

    private function assemble( array $input, array $scope = array() )
    {
        return expAiLayoutPlanTestPlanner::assembleFor( $this->thread( $scope ), $input, $this->config() );
    }

    public function testNewLandingPageInThreeLanguagesIsPlannedAndNothingIsWritten(): void
    {
        $input = array(
            'languages' => array( 'ger-DE', 'eng-GB', 'fre-FR' ),
            'items' => array(
                array( 'action' => 'create', 'parent_node_id' => 5, 'class' => 'landing_page', 'summary' => 'The page object' ),
                array( 'action' => 'layout', 'parent' => 'item:1', 'page' => self::page(), 'summary' => 'The layout of the page' ),
            ),
            'sources' => array( array( 'url' => 'https://example.org/koenigstuhl', 'title' => "A\nhill", 'used_for' => 'Height and history' ), array( 'url' => 'javascript:alert(1)' ), array( 'title' => 'no url' ) ),
            'open_points' => array( 'Which photo?', '', 'Which photo?' ),
        );
        list( $items, $meta ) = $this->assemble( $input );
        $this->assertCount( 2, $items );
        $this->assertSame( '', $items[0]['refused'] );
        $this->assertSame( '', $items[1]['refused'] );
        $this->assertSame( array( 'ger-DE', 'eng-GB', 'fre-FR' ), $items[1]['languages'], 'items without languages get those of the plan' );
        $this->assertSame( 0, $items[1]['parent_item'] );
        $this->assertSame( array( 0 ), $items[1]['depends_on'], 'the layout waits for its page object' );
        $this->assertSame( 5, $items[1]['target']['parent_node_id'], 'the location of the page object is the location of the page' );
        $this->assertSame( 'page of item 1', $items[1]['target_name'] );
        $this->assertSame( 'Koenigstuhl', $items[1]['page']['name'] );
        $this->assertSame( array( 'ger-DE', 'eng-GB', 'fre-FR' ), $meta['languages'] );
        $this->assertSame( array(), $meta['dropped_languages'] );
        $this->assertSame( array( array( 'url' => 'https://example.org/koenigstuhl', 'title' => 'A hill', 'used_for' => 'Height and history' ) ), $meta['sources'], 'only web addresses are sources' );
        $this->assertSame( array( 'Which photo?' ), $meta['open_points'] );
        $this->assertTrue( $meta['acceptable'] );
        $this->assertSame( array(), array_filter( $items, function ( $i ) { return $i['selected'] !== true; } ) );
    }

    public function testPlanWithAnFaqRefersToTheEntriesOfItsContainer(): void
    {
        $items = array( array( 'action' => 'create', 'parent_node_id' => 5, 'class' => 'landing_page', 'languages' => array( 'ger-DE' ), 'summary' => 'Page' ),
                        array( 'action' => 'create', 'parent' => 'item:1', 'class' => 'faq', 'languages' => array( 'ger-DE' ), 'summary' => 'FAQ container' ) );
        for ( $n = 0; $n < 5; $n++ )
            $items[] = array( 'action' => 'create', 'parent' => 'item:2', 'class' => 'faq_entry', 'languages' => array( 'ger-DE' ), 'summary' => 'Question ' . ( $n + 1 ) );
        $items[] = array( 'action' => 'layout', 'parent' => 'item:1', 'page' => self::page( array( 3, 4, 5, 6, 7 ) ), 'languages' => array( 'ger-DE' ), 'summary' => 'Layout' );
        list( $out, $meta ) = $this->assemble( array( 'items' => $items ) );
        $this->assertCount( 8, $out );
        foreach ( $out as $item )
            $this->assertSame( '', $item['refused'], $item['summary'] );
        $this->assertSame( 0, $out[1]['parent_item'] );
        $this->assertSame( 1, $out[2]['parent_item'] );
        $this->assertSame( array( 1 ), $out[2]['depends_on'] );
        $this->assertSame( 5, $out[4]['target']['parent_node_id'], 'entries carry the location of the tree for the reader of the plan' );
        $this->assertSame( array( 3, 4, 5, 6, 7 ), $out[7]['page_refs'] );
        $this->assertSame( array( 0, 2, 3, 4, 5, 6 ), $out[7]['depends_on'], 'the layout waits for its page and the entries it lists' );
        $asked = expAiLayoutPlanTestPlanner::$asked[0];
        $this->assertSame( array(), $asked['zones']['main'][1]['collection']['items'], 'the layout domain is not asked about objects that do not exist yet' );
        $this->assertTrue( $meta['acceptable'] );
    }

    public function testReferencesAndParentsThatDoNotHoldRefuseTheItem(): void
    {
        $items = array(
            array( 'action' => 'create', 'parent_node_id' => 5, 'class' => 'landing_page', 'languages' => array( 'ger-DE' ), 'summary' => 'Page' ),
            array( 'action' => 'create', 'parent' => 'item:4', 'class' => 'faq', 'languages' => array( 'ger-DE' ), 'summary' => 'Parent is later' ),
            array( 'action' => 'create', 'parent' => 'item:2', 'class' => 'faq_entry', 'languages' => array( 'ger-DE' ), 'summary' => 'Parent cannot run' ),
            array( 'action' => 'update', 'object_id' => 3, 'languages' => array( 'ger-DE' ), 'summary' => 'Not a create item' ),
            array( 'action' => 'create', 'parent' => 'item:4', 'class' => 'faq_entry', 'languages' => array( 'ger-DE' ), 'summary' => 'Parent is an update' ),
            array( 'action' => 'create', 'parent' => 'item:1', 'class' => 'noclass', 'languages' => array( 'ger-DE' ), 'summary' => 'Unknown class' ),
            array( 'action' => 'layout', 'page' => self::page(), 'languages' => array( 'ger-DE' ), 'summary' => 'No parent' ),
            array( 'action' => 'layout', 'parent' => 'item:1', 'languages' => array( 'ger-DE' ), 'summary' => 'No page' ),
            array( 'action' => 'layout', 'parent' => 'item:1', 'page' => self::page( array( 4, 9, 8 ) ), 'languages' => array( 'ger-DE' ), 'summary' => 'Refs that do not hold' ),
            array( 'action' => 'layout', 'parent' => 5, 'page' => self::page(), 'languages' => array( 'ger-DE' ), 'summary' => 'Attached to a node' ),
            array( 'action' => 'layout', 'parent' => 99999, 'page' => self::page(), 'languages' => array( 'ger-DE' ), 'summary' => 'Unknown node' ),
        );
        list( $out ) = $this->assemble( array( 'items' => $items ) );
        $this->assertSame( 'The parent item 4 must be an earlier item that creates an object.', $out[1]['refused'] );
        $this->assertSame( 'The parent item 2 cannot run.', $out[2]['refused'] );
        $this->assertSame( 'The parent item 4 must be an earlier item that creates an object.', $out[4]['refused'] );
        $this->assertSame( 'There is no content class "noclass".', $out[5]['refused'] );
        $this->assertSame( 'The layout needs a parent: the item that creates its page object (item:<n>) or the node of the page.', $out[6]['refused'] );
        $this->assertSame( 'The page plan is missing.', $out[7]['refused'] );
        $this->assertStringContainsString( 'item:4, which is not an earlier item that creates an object', $out[8]['refused'] );
        $this->assertStringContainsString( 'item:9', $out[8]['refused'], 'every reference that does not hold is named' );
        $this->assertStringContainsString( 'item:8', $out[8]['refused'] );
        $this->assertSame( '', $out[9]['refused'], 'a layout of a page that exists' );
        $this->assertSame( 5, $out[9]['target']['parent_node_id'] );
        $this->assertSame( 'Node 5', $out[9]['target_name'] );
        $this->assertSame( 'The location does not exist or you may not read it.', $out[10]['refused'] );
    }

    public function testProblemsOfThePageArePartOfTheReasonAndNothingIsHidden(): void
    {
        expAiLayoutPlanTestPlanner::$problems = array( array( 'path' => 'zones.main.0.definition', 'message' => 'Unknown block "no_such_block".' ),
                                                       array( 'path' => 'main_language', 'message' => 'The site does not have this language.' ) );
        list( $out ) = $this->assemble( array( 'items' => array(
            array( 'action' => 'create', 'parent_node_id' => 5, 'class' => 'landing_page', 'languages' => array( 'ger-DE' ), 'summary' => 'Page' ),
            array( 'action' => 'layout', 'parent' => 'item:1', 'page' => self::page(), 'languages' => array( 'ger-DE' ), 'summary' => 'Layout' ) ) ) );
        $this->assertStringStartsWith( 'The page plan is not valid: zones.main.0.definition: Unknown block "no_such_block". | main_language: The site does not have this language.', $out[1]['refused'] );
        $this->assertSame( '', $out[0]['refused'], 'the page object itself can still be planned' );
    }

    public function testLocationUnclearAsksAndCannotBeAccepted(): void
    {
        $input = array( 'items' => array(
            array( 'action' => 'create', 'class' => 'landing_page', 'languages' => array( 'ger-DE' ), 'summary' => 'Page' ),
            array( 'action' => 'layout', 'parent' => 'item:1', 'page' => self::page(), 'languages' => array( 'ger-DE' ), 'summary' => 'Layout' ),
        ), 'open_points' => array( 'Which photo?' ) );
        list( $items, $meta ) = $this->assemble( $input );
        $this->assertSame( 'The location is not set.', $items[0]['refused'] );
        $this->assertSame( 'The parent item 1 cannot run.', $items[1]['refused'] );
        $this->assertFalse( $meta['acceptable'] );
        $this->assertSame( array( 0 ), expAiLayoutPlan::itemsWithoutLocation( $items ) );
        $this->assertSame( array( 'Which photo?', 'Where does the page go? Name the node it is created under; the plan cannot be accepted until the location is set.' ), $meta['open_points'] );

        // the thread works on a subtree: that is the location, and the plan can be accepted
        list( $items, $meta ) = $this->assemble( $input, array( 'subtrees' => array( 7 ) ) );
        $this->assertSame( '', $items[0]['refused'] );
        $this->assertSame( 7, $items[0]['target']['parent_node_id'] );
        $this->assertTrue( $meta['acceptable'] );
        $this->assertSame( array( 'Which photo?' ), $meta['open_points'] );
        list( $items ) = $this->assemble( $input, array( 'nodes' => array( 5 ), 'subtrees' => array( 7 ) ) );
        $this->assertSame( 5, $items[0]['target']['parent_node_id'], 'a node of the scope before a subtree' );

        // an explicit location wins over the scope
        $input['items'][0]['parent_node_id'] = 5;
        list( $items ) = $this->assemble( $input, array( 'subtrees' => array( 7 ) ) );
        $this->assertSame( 5, $items[0]['target']['parent_node_id'] );
    }

    public function testApproveRefusesAPageWithoutLocationAndWritesNothing(): void
    {
        $input = array( 'items' => array(
            array( 'action' => 'create', 'class' => 'landing_page', 'languages' => array( 'ger-DE' ), 'summary' => 'Page' ),
            array( 'action' => 'layout', 'parent' => 'item:1', 'page' => self::page(), 'languages' => array( 'ger-DE' ), 'summary' => 'Layout' ),
        ) );
        list( $items ) = $this->assemble( $input );
        $thread = new expAiThread( array( 'id' => 3, 'scope_json' => json_encode( array() ) ) );
        $plan = new expAiPlan( array( 'thread_id' => 3, 'state' => 'proposed' ) );
        $plan->setItems( $items );
        $stored = $plan->attribute( 'items_json' );
        // the model of the user is read from the database otherwise
        $config = new class( self::shippedIni() ) extends expAiConfig
        {
            public function effectiveModel()
            {
                return 'test-model';
            }
        };
        try
        {
            expAiLayoutPlanTestPlanner::approve( $thread, $plan, null, array(), $config );
            $this->fail( 'a page without a location must not be approved' );
        }
        catch ( expAiException $e )
        {
            $this->assertStringContainsString( 'location of the page', $e->getMessage() );
        }
        $this->assertSame( 'proposed', $plan->attribute( 'state' ), 'the plan stays proposed' );
        $this->assertSame( $stored, $plan->attribute( 'items_json' ), 'the items are not rewritten' );
        $this->assertSame( 0, (int) $plan->attribute( 'approved' ) );
        $this->assertSame( 0, (int) $thread->attribute( 'plan_id' ), 'the thread is not bound to the plan' );
        $this->assertNotSame( 'write', $thread->attribute( 'run_mode' ) );
    }

    public function testLayoutRefersToARefusedItemIsRefused(): void
    {
        $this->assertSame( array( 'item:1' ), expAiLayoutPlan::refProblems( array( 1 ), 1, array( array( 'action' => 'create', 'refused' => 'no' ) ) ) );
        $this->assertSame( array(), expAiLayoutPlan::refProblems( array( 1 ), 1, array( array( 'action' => 'create', 'refused' => '' ) ) ) );
    }

    public function testPlanWithoutAPageKeepsItsOldBehaviour(): void
    {
        list( $items, $meta ) = $this->assemble( array( 'items' => array(
            array( 'action' => 'create', 'class' => 'article', 'languages' => array( 'ger-DE' ), 'summary' => 'No location' ),
            array( 'action' => 'create', 'parent_node_id' => 5, 'class' => 'article', 'languages' => array( 'ita-IT' ), 'summary' => 'Italian' ) ) ) );
        $this->assertSame( 'The location does not exist or you may not read it.', $items[0]['refused'] );
        $this->assertSame( 'The language ita-IT is not used on this site.', $items[1]['refused'], 'without a page an unknown language still refuses the item' );
        $this->assertTrue( $meta['acceptable'] );
        $this->assertSame( array(), $meta['languages'] );
        $this->assertSame( array(), $meta['open_points'] );
    }

    public function testLanguageTheSiteDoesNotHaveIsLeftOutAndReported(): void
    {
        $input = array( 'languages' => array( 'ger-DE', 'ita-IT', 'eng-GB' ), 'items' => array(
            array( 'action' => 'create', 'parent_node_id' => 5, 'class' => 'landing_page', 'summary' => 'Page' ),
            array( 'action' => 'layout', 'parent' => 'item:1', 'page' => self::page(), 'languages' => array( 'ger-DE', 'ita-IT' ), 'summary' => 'Layout' ) ) );
        list( $items, $meta ) = $this->assemble( $input );
        $this->assertSame( array( 'ger-DE', 'eng-GB' ), $meta['languages'] );
        $this->assertSame( array( 'ita-IT' ), $meta['dropped_languages'] );
        $this->assertSame( array( 'The site has no content language ita-IT; it is left out and no language is created.' ), $meta['open_points'] );
        $this->assertSame( array( 'ger-DE', 'eng-GB' ), $items[0]['languages'] );
        $this->assertSame( array( 'ger-DE' ), $items[1]['languages'] );
        $this->assertSame( '', $items[1]['refused'], 'the plan is not refused for the language it leaves out' );
        $this->assertSame( array( 'ger-DE', 'eng-GB', 'fre-FR' ), expAiLayoutPlanTestPlanner::$site, 'no language is created' );

        // languages named only by the items; malformed codes are ignored
        $applied = expAiLayoutPlan::applyLanguages( array( array( 'action' => 'create', 'languages' => array( 'fre-FR', 'xx', 5 ) ), 'junk' ), null, array( 'ger-DE', 'fre-FR' ) );
        $this->assertSame( array( 'fre-FR' ), $applied['languages'] );
        $this->assertSame( array(), $applied['dropped'] );
    }

    public function testParentAndSourceReading(): void
    {
        $this->assertSame( array( 'item' => 2 ), expAiLayoutPlan::parseParent( 'item:3' ) );
        $this->assertSame( array( 'node' => 12 ), expAiLayoutPlan::parseParent( 12 ) );
        $this->assertSame( array( 'node' => 12 ), expAiLayoutPlan::parseParent( '12' ) );
        foreach ( array( 'item:0', 'item:x', '', 0, -3, null, array(), '12abc' ) as $bad )
            $this->assertNull( expAiLayoutPlan::parseParent( $bad ), var_export( $bad, true ) );
        $many = array();
        for ( $n = 0; $n < 40; $n++ )
            $many[] = array( 'url' => 'https://example.org/' . $n );
        $this->assertCount( expAiLayoutPlan::MAX_SOURCES, expAiLayoutPlan::sources( $many ) );
        $this->assertSame( array(), expAiLayoutPlan::sources( 'not a list' ) );
    }

    public function testStoredItemsKeepTheirTreeAndTheViewerWithoutAccessSeesNoPage(): void
    {
        $item = expAiPlanner::newItem( array( 'action' => 'layout', 'parent' => 'item:2', 'page' => self::page(), 'languages' => array( 'ger-DE' ), 'summary' => 'L' ), 2 );
        $this->assertSame( 'layout', $item['action'] );
        $this->assertSame( 1, $item['parent_item'] );
        $this->assertSame( 'Koenigstuhl', $item['page']['name'] );
        $plan = new expAiPlan( array( 'thread_id' => 1 ) );
        $plan->setItems( array( $item ) );
        $this->assertSame( 1, $plan->items()[0]['parent_item'] );
        $shown = expAiVector::visiblePlanItems( $plan->items(), false, function () { return false; }, function () { return false; } );
        $this->assertSame( array(), $shown[0]['page'] );
        $this->assertSame( '', $shown[0]['summary'] );
        $this->assertSame( 'update', expAiPlanner::newItem( array( 'action' => 'remove' ), 0 )['action'] );
        $this->assertNull( expAiPlanner::newItem( array( 'action' => 'update' ), 0 )['page'] );
        $this->assertStringContainsString( 'below the object of item 2', expAiPlanner::itemMessage(
            expAiPlanner::newItem( array( 'action' => 'create', 'parent' => 'item:2', 'class' => 'faq', 'languages' => array( 'ger-DE' ) ), 3 ), 4, 5 ) );
        $this->assertStringContainsString( 'create_layout_draft', expAiPlanner::itemMessage( $item, 3, 3 ) );
    }

    public function testEstimateCountsLayoutTextAndTheTranslationsOfEachExtraLanguage(): void
    {
        $estimate = new expAiPlanEstimate( $this->config() );
        $page = array( 'zones' => array( 'main' => array( array( 'definition' => 'x_unknown', 'parameters' => array(
            'title' => str_repeat( 'a', 700 ), 'items' => array( str_repeat( 'b', 700 ), array( str_repeat( 'c', 700 ) ) ), 'image_url' => 'https://example.org/' . str_repeat( 'u', 900 ), 'image_node' => 77, 'limit' => '5' ) ) ) ) );
        $this->assertSame( 2100, expAiLayoutPlan::textChars( $page ), 'text counts, addresses and numbers do not' );
        $this->assertSame( 700, expAiLayoutPlan::textChars( $page, function ( $definition ) { return array( 'title' ); } ), 'only the translatable parameters when they are known' );
        $this->assertSame( 0, expAiLayoutPlan::textChars( array() ) );

        $one = array( 'action' => 'layout', 'page' => $page, 'languages' => array( 'ger-DE' ) );
        $three = array( 'action' => 'layout', 'page' => $page, 'languages' => array( 'ger-DE', 'eng-GB', 'fre-FR' ) );
        $first = $estimate->itemTokens( $one, 3, 1000, 0 );
        $second = $estimate->itemTokens( $three, 3, 1000, 0 );
        $this->assertGreaterThan( 600, $first['out'], 'the text of the page is written' );
        $text = (int) ceil( 2100 / 3.5 );
        $this->assertSame( 2 * (int) ceil( 1.1 * $text ), $second['out'] - $first['out'], 'a translation writes the text again, per extra language' );
        $this->assertSame( 2 * ( $text + 300 ), $second['in'] - $first['in'], 'a translation reads the text, per extra language' );
        $this->assertSame( 0, $estimate->contextTokens( $one ), 'a layout reads no object' );

    }

    public function testEstimateOfAPlanHoldsTheTranslationsOfALayoutOnce(): void
    {
        $this->requireDatabase();
        $estimate = new expAiPlanEstimate( $this->config() );
        $page = array( 'zones' => array( 'main' => array( array( 'definition' => 'x_unknown', 'parameters' => array( 'title' => str_repeat( 'a', 700 ) ) ) ) ) );
        $one = array( 'action' => 'layout', 'page' => $page, 'languages' => array( 'ger-DE' ) );
        $three = array( 'action' => 'layout', 'page' => $page, 'languages' => array( 'ger-DE', 'eng-GB', 'fre-FR' ) );
        $second = $estimate->itemTokens( $three, 3, $estimate->frameTokens(), 0 );
        $whole = $estimate->estimate( array( $three ), 'xtb.stub' );
        $single = $estimate->estimate( array( $one ), 'xtb.stub' );
        $this->assertSame( 3, $whole['items'][0]['languages'] );
        $this->assertGreaterThan( $single['tokens'], $whole['tokens'] );
        $this->assertSame( $second['in'] + $second['out'], $whole['tokens'], 'languages are not counted twice: the item already holds its translations' );
    }
}
