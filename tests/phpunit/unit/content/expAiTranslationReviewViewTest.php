<?php
/**
 * expAiTranslationReviewView: pairing of source and draft blocks and the review data, with arrays standing in for
 * the output of the segmenters (no database).
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/../core/expaicoretestcase.php';

class expAiTranslationReviewViewTest extends expAiCoreTestCase
{
    /** @return array[] blocks as a segmenter returns them, text "$prefix i", hash from the text */
    protected function blocks( $prefix, $count, array $override = array() )
    {
        $out = array();
        for ( $i = 0; $i < $count; $i++ )
        {
            $text = isset( $override[$i] ) ? $override[$i] : "$prefix $i";
            $out[] = array( 'index' => $i, 'type' => 'paragraph', 'text' => $text, 'hash' => md5( $text ), 'mergeable' => $i !== 9 );
        }
        return $out;
    }

    public function testPatchMarksOnlyTheChangedBlocks(): void
    {
        $source = $this->blocks( 'Quelle', 10 );
        $published = $this->blocks( 'Uebersetzung', 10 );
        $draft = $this->blocks( 'Uebersetzung', 10, array( 3 => 'Neu 3', 9 => 'Neu 9' ) );

        $data = expAiTranslationReviewView::pair( $source, $draft, $published, false );

        $this->assertFalse( $data['fallback'] );
        $this->assertCount( 10, $data['pairs'] );
        $this->assertSame( 2, $data['changed'] );
        $this->assertSame( 8, $data['unchanged'] );
        $changed = array_values( array_filter( $data['pairs'], function ( $p ) { return $p['changed']; } ) );
        $this->assertSame( array( 3, 9 ), array_column( $changed, 'index' ) );
        $this->assertSame( 'Quelle 3', $changed[0]['source'] );
        $this->assertSame( 'Neu 3', $changed[0]['draft'] );
        $this->assertTrue( $changed[0]['mergeable'] );
        $this->assertFalse( $changed[1]['mergeable'] );
    }

    /** The editable text of a pair is the coded text (placeholders kept), not the readable one. */
    public function testPairCarriesTheCodedTextOfTheDraft(): void
    {
        $source = $this->blocks( 'Quelle', 1 );
        $draft = $this->blocks( 'Entwurf', 1 );
        $draft[0]['coded'] = 'Entwurf <1>mit</1> Anker';
        $data = expAiTranslationReviewView::pair( $source, $draft, array(), true );
        $this->assertSame( 'Entwurf <1>mit</1> Anker', $data['pairs'][0]['coded'] );
    }

    public function testFullTranslationMarksEveryBlock(): void
    {
        $source = $this->blocks( 'Quelle', 4 );
        $draft = $this->blocks( 'Entwurf', 4 );

        foreach ( array( true, false ) as $isNew )
        {
            $data = expAiTranslationReviewView::pair( $source, $draft, array(), $isNew );
            $this->assertSame( 4, $data['changed'], 'new=' . var_export( $isNew, true ) );
            $this->assertSame( 0, $data['unchanged'] );
            $this->assertSame( array( true, true, true, true ), array_column( $data['pairs'], 'changed' ) );
        }
        $data = expAiTranslationReviewView::pair( $source, $draft, $this->blocks( 'Entwurf', 4 ), true );
        $this->assertSame( 4, $data['changed'], 'a new translation marks all even when blocks are equal' );
    }

    public function testBrokenStructureIsOnePairForTheAttribute(): void
    {
        $data = expAiTranslationReviewView::pair( $this->blocks( 'Quelle', 3 ), $this->blocks( 'Entwurf', 2 ), $this->blocks( 'Alt', 3 ), false );

        $this->assertTrue( $data['fallback'] );
        $this->assertCount( 1, $data['pairs'] );
        $this->assertSame( "Quelle 0\nQuelle 1\nQuelle 2", $data['pairs'][0]['source'] );
        $this->assertSame( "Entwurf 0\nEntwurf 1", $data['pairs'][0]['draft'] );
        $this->assertTrue( $data['pairs'][0]['changed'] );
        $this->assertFalse( $data['pairs'][0]['mergeable'] );
        $this->assertSame( 1, $data['changed'] );
        $this->assertSame( 0, $data['unchanged'] );
    }

    public function testSourceChangedNote(): void
    {
        $same = expAiTranslationReviewView::sourceChangedNote( 4, 4 );
        $this->assertFalse( $same['changed'] );

        $note = expAiTranslationReviewView::sourceChangedNote( 4, 6 );
        $this->assertTrue( $note['changed'] );
        $this->assertSame( 4, $note['from'] );
        $this->assertSame( 6, $note['to'] );

        $this->assertFalse( expAiTranslationReviewView::sourceChangedNote( 0, 6 )['changed'], 'no source version recorded: nothing to compare' );
    }

    /**
     * The review shows, edits and accepts only fields the sync translates: translatable in the class and of a datatype in
     * [TranslationSync] Datatypes[]. An author or metadata field the class marks translatable is not offered (its storage
     * form, "name|email|0" or raw XML, is no text to review).
     */
    public function testOnlyFieldsTheSyncTranslatesAreReviewable(): void
    {
        $types = array( 'ezstring', 'eztext', 'ezxmltext', 'ezkeyword' );
        $this->assertTrue( expAiTranslationReviewView::reviewable( array( 'datatype' => 'ezxmltext', 'can_translate' => true ), $types ) );
        $this->assertFalse( expAiTranslationReviewView::reviewable( array( 'datatype' => 'ezxmltext', 'can_translate' => false ), $types ) );
        $this->assertFalse( expAiTranslationReviewView::reviewable( array( 'datatype' => 'ezauthor', 'can_translate' => true ), $types ) );
        $this->assertFalse( expAiTranslationReviewView::reviewable( array( 'datatype' => 'xrowmetadata', 'can_translate' => true ), $types ) );
        $this->assertFalse( expAiTranslationReviewView::reviewable( array( 'can_translate' => true ), $types ) );
        $this->assertTrue( expAiTranslationReviewView::reviewable( array( 'datatype' => 'ezkeyword', 'can_translate' => true ), $types ) );
    }

    /** The three places that list the fields of a review go through the same rule. */
    public function testViewEditAndAcceptUseTheSameRule(): void
    {
        $dir = dirname( __DIR__, 4 ) . '/classes/diff/';
        $view = (string) file_get_contents( $dir . 'expaitranslationreviewview.php' );
        $accept = (string) file_get_contents( $dir . 'expaitranslationreviewaccept.php' );
        $this->assertStringContainsString( 'self::reviewable( $d', $view );
        $this->assertSame( 3, substr_count( $accept, 'expAiTranslationReviewView::reviewable(' ), 'the edits, the field-wise parts and the marks of the copy' );
        $this->assertStringNotContainsString( "['can_translate'] )", $accept );
    }
}
