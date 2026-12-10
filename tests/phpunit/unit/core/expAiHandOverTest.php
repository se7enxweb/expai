<?php
/**
 * The hand-over of a landing page: the summary built from collected facts (tree with links, layout preview per
 * language, sources, open points, cost, the two decisions) and the thread event kind. No database, no model.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

use PHPUnit\Framework\TestCase;

class expAiHandOverTest extends TestCase
{
    protected function facts( array $override = array() ): array
    {
        return $override + array(
            'run_id' => 7, 'page_node_id' => 100, 'hidden' => true,
            'objects' => array(
                array( 'object_id' => 10, 'node_id' => 100, 'path' => '', 'name' => 'Visit the castle', 'class' => 'landing_page' ),
                array( 'object_id' => 11, 'node_id' => 101, 'path' => '1', 'name' => 'Questions', 'class' => 'faq' ),
                array( 'object_id' => 12, 'node_id' => 102, 'path' => '1-1', 'name' => 'Opening hours', 'class' => 'faq_entry' ),
                array( 'object_id' => 13, 'node_id' => 103, 'path' => '1-2', 'name' => 'Tickets', 'class' => 'faq_entry' ),
                array( 'object_id' => 14, 'node_id' => 104, 'path' => '2', 'name' => 'Teaser', 'class' => 'teaser' ),
            ),
            'layout' => array( 'layout_id' => 55, 'status' => 1, 'preview' => 'explayouts/layout_preview/55/1', 'languages' => array( 'ger-DE', 'eng-GB', 'fre-FR' ) ),
            'sources' => array( array( 'url' => 'https://example.org/a', 'title' => 'A', 'used_for' => 'hours' ) ),
            'open_points' => array( 'Choose an image', '  ', 'Confirm the prices' ),
            'flags' => array( 'Check the title' ), 'cost' => '$0.42', 'thread_cost' => '$0.60',
        );
    }

    public function testTheTreeListsEveryObjectWithEditAndPreviewLinks(): void
    {
        $summary = expAiHandOver::build( $this->facts() );
        $this->assertCount( 5, $summary['tree'] );
        $this->assertSame( array( 'page', 'container', 'entry', 'entry', 'entry' ), array_column( $summary['tree'], 'role' ) );
        $this->assertSame( array( 0, 1, 2, 2, 1 ), array_column( $summary['tree'], 'depth' ) );
        $this->assertSame( 'content/edit/12', $summary['tree'][2]['edit'] );
        $this->assertSame( 'content/view/full/102', $summary['tree'][2]['preview'] );
        foreach ( $summary['tree'] as $row )
        {
            $this->assertStringStartsWith( 'content/edit/', $row['edit'] );
            $this->assertStringStartsWith( 'content/view/full/', $row['preview'] );
        }
    }

    public function testTheLayoutHasOnePreviewPerLanguage(): void
    {
        $previews = expAiHandOver::build( $this->facts() )['layout']['previews'];
        $this->assertSame( array( 'ger-DE', 'eng-GB', 'fre-FR' ), array_column( $previews, 'language' ) );
        $this->assertSame( 'explayouts/layout_preview/55/1', $previews[0]['url'] );
        $this->assertSame( 'explayouts/layout_preview/55/1/(language)/eng-GB', $previews[1]['url'] );
        $this->assertSame( 'explayouts/layout_preview/55/1/(language)/fre-FR', $previews[2]['url'] );
    }

    public function testSourcesOpenPointsAndCostAreCarried(): void
    {
        $summary = expAiHandOver::build( $this->facts() );
        $this->assertSame( 'https://example.org/a', $summary['sources'][0]['url'] );
        $this->assertSame( array( 'Choose an image', 'Confirm the prices' ), $summary['open_points'] );
        $this->assertSame( array( 'Check the title' ), $summary['flags'] );
        $this->assertSame( '$0.42', $summary['cost'] );
        $this->assertSame( '$0.60', $summary['thread_cost'] );
    }

    public function testAHiddenPageOffersReleaseAndDiscard(): void
    {
        $summary = expAiHandOver::build( $this->facts() );
        $this->assertSame( array( 'release', 'discard' ), array_column( $summary['actions'], 'action' ) );
        $this->assertSame( array( 'Release page', 'Discard page' ), array_column( $summary['actions'], 'label' ) );
    }

    public function testAPageThatIsNotHiddenAnyMoreOffersNothing(): void
    {
        $summary = expAiHandOver::build( $this->facts( array( 'hidden' => false ) ) );
        $this->assertSame( array(), $summary['actions'] );
    }

    public function testTheReasonOfARejectedReleaseIsKept(): void
    {
        $summary = expAiHandOver::build( $this->facts( array( 'rejection' => 'The prices are missing.' ) ) );
        $this->assertSame( 'The prices are missing.', $summary['rejection'] );
        $this->assertSame( '', expAiHandOver::build( $this->facts() )['rejection'] );
    }

    public function testWithoutALayoutThereIsNoPreview(): void
    {
        $summary = expAiHandOver::build( $this->facts( array( 'layout' => array() ) ) );
        $this->assertSame( array(), $summary['layout']['previews'] );
        $this->assertSame( 0, $summary['layout']['layout_id'] );
    }

    public function testTheThreadEventKindIsKnown(): void
    {
        $this->assertContains( expAiHandOver::EVENT, expAiThreadEvent::$kinds );
    }

    public function testWithoutExpworkflowThereIsNoRejectionReason(): void
    {
        if ( class_exists( 'expWorkflowDbInstanceRepository', false ) )
            $this->markTestSkipped( 'expworkflow is loaded' );
        $this->assertSame( '', expAiHandOver::rejection( 1, 0 ) );
    }
}
