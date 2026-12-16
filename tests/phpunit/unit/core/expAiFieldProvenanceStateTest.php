<?php
/**
 * The mark of a field is evaluated from the stored row and fingerprints (expAiFieldProvenance::decide()), and the
 * plain text hash of a suggestion ignores markup, entities and whitespace (plainHash()). No database.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expaicoretestcase.php';

class expAiFieldProvenanceStateTest extends expAiCoreTestCase
{
    private function row( $state, $valueHash = '', $proposedHash = '' ): array
    {
        return array( 'state' => $state, 'value_hash' => $valueHash, 'proposed_hash' => $proposedHash );
    }

    public function testNoRowIsEmptyWithoutContentAndHumanWithContent(): void
    {
        $this->assertSame( array( 'state' => 'empty', 'action' => 'none' ), expAiFieldProvenance::decide( null, 'f', 'p', false ) );
        $this->assertSame( array( 'state' => 'human', 'action' => 'none' ), expAiFieldProvenance::decide( null, 'f', 'p', true ) );
    }

    public function testAiAndCheckedKeepTheirStateWhileTheFingerprintMatches(): void
    {
        $this->assertSame( array( 'state' => 'ai', 'action' => 'none' ), expAiFieldProvenance::decide( $this->row( 'ai', 'f' ), 'f', 'p', true ) );
        $this->assertSame( array( 'state' => 'checked', 'action' => 'none' ), expAiFieldProvenance::decide( $this->row( 'checked', 'f' ), 'f', 'p', true ) );
    }

    public function testAiAndCheckedBecomeHumanWhenTheFingerprintDiffers(): void
    {
        $this->assertSame( array( 'state' => 'human', 'action' => 'none' ), expAiFieldProvenance::decide( $this->row( 'ai', 'f' ), 'g', 'p', true ) );
        $this->assertSame( array( 'state' => 'human', 'action' => 'none' ), expAiFieldProvenance::decide( $this->row( 'checked', 'f' ), 'g', 'p', true ) );
    }

    public function testProposedWithEqualPlainTextBecomesAiAndIsRewritten(): void
    {
        $this->assertSame( array( 'state' => 'ai', 'action' => 'rewrite' ), expAiFieldProvenance::decide( $this->row( 'proposed', '', 'p' ), 'f', 'p', true ) );
    }

    public function testProposedWithOtherPlainTextIsDeletedAndEvaluatedLikeNoRow(): void
    {
        $this->assertSame( array( 'state' => 'human', 'action' => 'delete' ), expAiFieldProvenance::decide( $this->row( 'proposed', '', 'p' ), 'f', 'q', true ) );
        $this->assertSame( array( 'state' => 'empty', 'action' => 'delete' ), expAiFieldProvenance::decide( $this->row( 'proposed', '', 'p' ), 'f', 'q', false ) );
    }

    public function testProposedWithoutContentIsNeverAi(): void
    {
        // an empty field has the plain hash of the empty string; a proposal of an empty text is no AI text
        $empty = expAiFieldProvenance::plainHash( '' );
        $this->assertSame( array( 'state' => 'empty', 'action' => 'delete' ), expAiFieldProvenance::decide( $this->row( 'proposed', '', $empty ), 'f', $empty, false ) );
    }

    public function testUnknownStateIsTreatedLikeNoRow(): void
    {
        $this->assertSame( array( 'state' => 'human', 'action' => 'none' ), expAiFieldProvenance::decide( $this->row( 'bogus', 'f' ), 'f', 'p', true ) );
    }

    public function testPlainHashIgnoresTagsEntitiesAndWhitespace(): void
    {
        $plain = sha1( 'Hello world & more' );
        $this->assertSame( $plain, expAiFieldProvenance::plainHash( 'Hello world & more' ) );
        $this->assertSame( $plain, expAiFieldProvenance::plainHash( "<p>Hello <strong>world</strong></p>\n<p>&amp; more</p>" ) );
        $this->assertSame( $plain, expAiFieldProvenance::plainHash( "  Hello \n\t world   &amp;\xC2\xA0more  " ) );
        $this->assertSame( $plain, expAiFieldProvenance::plainHash( '<section><paragraph>Hello&nbsp;world &amp; more</paragraph></section>' ) );
        $this->assertNotSame( $plain, expAiFieldProvenance::plainHash( 'Hello world and more' ) );
        $this->assertSame( sha1( '' ), expAiFieldProvenance::plainHash( " <br/> \n" ) );
    }

    /** Only a published or archived version (or one that is gone) passes its mark on to a newer version. */
    public function testOnlyVersionsOfTheLineCarryTheirMarkOver(): void
    {
        $this->assertTrue( expAiFieldProvenance::inLine( eZContentObjectVersion::STATUS_PUBLISHED ) );
        $this->assertTrue( expAiFieldProvenance::inLine( eZContentObjectVersion::STATUS_ARCHIVED ) );
        $this->assertTrue( expAiFieldProvenance::inLine( null ), 'a removed version keeps its rows as before' );
        $this->assertFalse( expAiFieldProvenance::inLine( eZContentObjectVersion::STATUS_DRAFT ), 'an open draft of another branch' );
        $this->assertFalse( expAiFieldProvenance::inLine( eZContentObjectVersion::STATUS_INTERNAL_DRAFT ) );
        $this->assertFalse( expAiFieldProvenance::inLine( eZContentObjectVersion::STATUS_PENDING ) );
        $this->assertFalse( expAiFieldProvenance::inLine( eZContentObjectVersion::STATUS_REJECTED ) );
    }
}
