<?php
/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * The hand-over in Vector's browser view: the thread call carries the thread's hand-over events, the page has a place
 * for them, the script shows one card per run, reads the summary when the editor opens it and posts the two decisions;
 * discarding asks a second click instead of a browser dialog. No database.
 *
 * @package expai
 */

require_once __DIR__ . '/expaicoretestcase.php';

class expAiHandOverViewTest extends expAiCoreTestCase
{
    private static function read( $path )
    {
        return (string) file_get_contents( dirname( __DIR__, 4 ) . '/' . $path );
    }

    public function testTheThreadCallCarriesTheHandOvers(): void
    {
        $server = self::read( 'classes/vector/expaivectorserverfunctions.php' );
        $this->assertStringContainsString( "'handovers' => class_exists( 'expAiHandOver' ) ? expAiHandOver::events( (int) \$thread->attribute( 'id' ) ) : array()", $server );
        $this->assertStringContainsString( 'public static function events( $threadID, $limit = 5 )', self::read( 'classes/chain/expaihandover.php' ) );
    }

    public function testThePageAndTheScript(): void
    {
        $tpl = self::read( 'design/admin/templates/expai/vector.tpl' );
        $this->assertStringContainsString( '<section class="exp-ai-v-handovers"', $tpl );
        foreach ( array( 'ho_open', 'ho_tree', 'ho_layout', 'ho_sources', 'ho_open_points', 'ho_hidden', 'ho_sent_back', 'ho_confirm_discard' ) as $key )
            $this->assertStringContainsString( "'" . $key . "', ", $tpl, $key );
        $js = self::read( 'design/admin/javascript/expai_vector.js' );
        $this->assertStringContainsString( "renderHandovers( data.handovers || [] );", $js );
        $this->assertStringContainsString( "api( 'handover', { thread: app.current.uuid, run: run } )", $js );
        $this->assertStringContainsString( "what === 'release' ? 'page_release' : 'page_discard'", $js );
        $this->assertStringContainsString( "data-ho-armed", $js, 'discard needs a second click' );
        $this->assertDoesNotMatchRegularExpression( '/window\.confirm|\bconfirm\(|\balert\(/', $js );
        $this->assertStringContainsString( 'esc( h.text )', $js, 'event text escaped' );
    }
}
