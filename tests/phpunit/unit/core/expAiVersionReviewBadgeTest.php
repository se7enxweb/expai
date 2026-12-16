<?php
/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * The review badge of the version list (content.ini [HistorySettings] VersionRowTemplates[]): which state a version of the
 * page shows, from the review rows of the object, and the template, fetch and settings that put it into the row. No
 * database.
 *
 * @package expai
 */

require_once __DIR__ . '/expaicoretestcase.php';

class expAiVersionReviewBadgeTest extends expAiCoreTestCase
{
    private static function root()
    {
        return dirname( __DIR__, 4 );
    }

    /** @return array a review row as the query returns it */
    private static function row( $id, $version, $state, $result = 0, $created = 100 )
    {
        return array( 'id' => $id, 'version' => $version, 'state' => $state, 'result_version' => $result, 'created' => $created );
    }

    /**
     * A removed draft's number is given again to a later version: the row of the rejected draft must not label the new
     * version that now carries the number (it was created after the row).
     */
    public function testARowDoesNotLabelALaterVersionWithTheSameNumber(): void
    {
        $rows = array( self::row( 1, 8, 'rejected', 0, 100 ), self::row( 2, 9, 'review', 0, 100 ), self::row( 3, 7, 'accepted', 10, 100 ) );
        $created = array( 8 => 500, 9 => 90, 10 => 120 );
        $this->assertSame( array( 9 => 'review', 10 => 'accepted' ), expAiTranslationReview::versionStates( $rows, array( 8, 9, 10 ), $created ) );
    }

    public function testTheDraftShowsForReviewAndTheAcceptedVersionAccepted(): void
    {
        $rows = array( self::row( 1, 7, 'accepted', 9 ), self::row( 2, 10, 'review' ), self::row( 3, 11, 'rejected' ) );
        $this->assertSame( array( 9 => 'accepted', 10 => 'review', 11 => 'rejected' ), expAiTranslationReview::versionStates( $rows, array( 9, 10, 11, 12 ) ) );
    }

    public function testOnlyVersionsOfThePageAndTheNewestRowOfAVersion(): void
    {
        $rows = array( self::row( 1, 7, 'rejected' ), self::row( 2, 7, 'review' ), self::row( 3, 8, 'accepted', 20 ) );
        $this->assertSame( array( 7 => 'review' ), expAiTranslationReview::versionStates( $rows, array( 7 ) ), 'the accepted copy 20 is not on the page' );
        $this->assertSame( array(), expAiTranslationReview::versionStates( $rows, array() ) );
        $this->assertSame( array(), expAiTranslationReview::versionStates( array(), array( 7 ) ) );
    }

    public function testTheHookTheFetchAndTheTemplate(): void
    {
        $ini = (string) file_get_contents( self::root() . '/settings/content.ini.append.php' );
        $this->assertMatchesRegularExpression( '/^\[HistorySettings\]$(?:\n(?!\[).*)*\n^VersionRowTemplates\[\]=content\/history\/expai_review_badge\.tpl$/m', $ini );
        $functions = (string) file_get_contents( self::root() . '/modules/expai/function_definition.php' );
        $this->assertStringContainsString( "\$FunctionList['version_reviews']", $functions );
        $tpl = (string) file_get_contents( self::root() . '/design/admin/templates/content/history/expai_review_badge.tpl' );
        $this->assertStringContainsString( "fetch( 'expai', 'version_reviews', hash( 'object_id', \$object.id, 'versions', \$versions ) )", $tpl );
        foreach ( array( 'For review', 'For review - in workflow', 'Accepted', 'Rejected' ) as $label )
            $this->assertStringContainsString( "'" . $label . "'|i18n( 'extension/expai/translation' )|wash", $tpl );
        $this->assertSame( 0, preg_match( '/style="|onclick=/', $tpl ) );
        $this->assertStringContainsString( '<li class="a4-badge', $tpl );
    }
}
