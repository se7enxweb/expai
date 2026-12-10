<?php
/**
 * The ezjscore functions review, accept and reject of expAiTranslationSyncServerFunctions and the review part of
 * status: a request that is not a POST with the form token is refused before anything is read, the review data of a
 * row carries what the Translations section shows, and the decisions of the request are read defensively. No
 * database: the rows are made in memory.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expaicoretestcase.php';

use PHPUnit\Framework\Attributes\DataProvider;

class expAiTranslationServerFunctionsTest extends expAiCoreTestCase
{
    /** @return array<string, array{string}> */
    public static function decisionFunctions(): array
    {
        return array( 'review' => array( 'review' ), 'accept' => array( 'accept' ), 'reject' => array( 'reject' ) );
    }

    #[DataProvider( 'decisionFunctions' )]
    public function testAGetRequestIsRefused( string $function ): void
    {
        $this->post( array( 'node' => 2, 'language' => 'ger-DE', 'version' => 2 ), 'GET' );
        $this->assertStringContainsString( 'POST', $this->expectFailure( function () use ( $function ) { expAiTranslationSyncServerFunctions::$function( array() ); } )->getMessage() );
    }

    #[DataProvider( 'decisionFunctions' )]
    public function testAPostWithoutTheFormTokenIsRefused( string $function ): void
    {
        if ( !class_exists( 'ezxFormToken' ) )
            $this->markTestSkipped( 'ezformtoken is not active' );
        $this->post( array( 'node' => 2, 'language' => 'ger-DE', 'version' => 2 ) );
        ezxFormToken::setIsEnabled( true );
        $this->assertStringContainsString( 'form token', $this->expectFailure( function () use ( $function ) { expAiTranslationSyncServerFunctions::$function( array() ); } )->getMessage() );
        $_POST['ezxform_token'] = 'wrong';
        $this->assertStringContainsString( 'form token', $this->expectFailure( function () use ( $function ) { expAiTranslationSyncServerFunctions::$function( array() ); } )->getMessage() );
    }

    public function testTheReviewDataOfARow(): void
    {
        $row = new expAiTranslationReview( array( 'id' => 5, 'contentobject_id' => 7, 'version' => 3, 'language_code' => 'fre-FR', 'state' => expAiTranslationReview::STATE_REJECTED,
                                                  'reviewer_id' => 14, 'reason' => '<b>not good</b>', 'result_version' => 0, 'source_version' => 2 ) );
        $data = expAiTranslationSyncServerFunctions::reviewData( $row, array( 'reviewer' => 'Ada', 'in_workflow' => false, 'can_review' => true ) );
        $this->assertSame( array( 'state', 'version', 'result_version', 'source_version', 'reviewer', 'reason', 'held', 'in_workflow', 'can_review' ), array_keys( $data ) );
        $this->assertSame( 'rejected', $data['state'] );
        $this->assertSame( 3, $data['version'] );
        $this->assertSame( 'Ada', $data['reviewer'] );
        $this->assertSame( '<b>not good</b>', $data['reason'], 'the data is raw: the output escapes it' );
        $this->assertFalse( $data['held'] );
        $this->assertTrue( $data['can_review'] );
    }

    public function testAClaimIsNotAVersionNumber(): void
    {
        $row = new expAiTranslationReview( array( 'id' => 5, 'version' => 3, 'state' => expAiTranslationReview::STATE_REVIEW, 'result_version' => -123456 ) );
        $data = expAiTranslationSyncServerFunctions::reviewData( $row );
        $this->assertSame( 0, $data['result_version'] );
        $this->assertFalse( $data['can_review'], 'nothing is offered unless the caller says so' );
    }

    public function testAHeldAcceptanceIsMarked(): void
    {
        $row = new expAiTranslationReview( array( 'id' => 5, 'version' => 3, 'state' => expAiTranslationReview::STATE_REVIEW, 'result_version' => 9,
                                                  'parts_json' => json_encode( array( 'held' => true ) ) ) );
        $data = expAiTranslationSyncServerFunctions::reviewData( $row );
        $this->assertTrue( $data['held'] );
        $this->assertSame( 9, $data['result_version'] );
    }

    public function testTheReasonIsCutAtTheColumn(): void
    {
        $row = new expAiTranslationReview( array( 'id' => 5, 'version' => 3, 'reason' => str_repeat( 'a', 400 ) ) );
        $this->assertSame( 255, strlen( expAiTranslationSyncServerFunctions::reviewData( $row )['reason'] ) );
    }

    public function testTheEditsOfTheRequestAreReadDefensively(): void
    {
        $edits = expAiTranslationSyncServerFunctions::readEdits( json_encode( array(
            'body' => array( '1' => 'text', '2' => array( 'x' ), 'x' => 'no index' ), 'title' => 'not a list', 5 => array( 0 => 'numeric key' ) ) ) );
        $this->assertSame( array( 'body' => array( 1 => 'text' ) ), $edits );
        $this->assertSame( array(), expAiTranslationSyncServerFunctions::readEdits( 'not json' ) );
        $this->assertSame( array(), expAiTranslationSyncServerFunctions::readEdits( '' ) );
    }

    public function testThePartsOfTheRequestAreReadDefensively(): void
    {
        $parts = expAiTranslationSyncServerFunctions::readParts( json_encode( array(
            'title' => true, 'summary' => false, 'body' => array( 0, '2', 'x', 2 ), 'odd' => 'yes', 'empty' => array() ) ) );
        $this->assertSame( array( 'title' => true, 'summary' => false, 'body' => array( 0, 2 ), 'empty' => false ), $parts );
        $this->assertSame( array(), expAiTranslationSyncServerFunctions::readParts( '[1,2' ) );
    }

    public function testEveryRefusalHasAText(): void
    {
        foreach ( array( 'no_table', 'not_found', 'state', 'in_workflow', 'not_draft', 'language', 'new_language', 'read', 'edit', 'publish', 'policy', 'edit_unknown', 'markup', 'structure',
                         'write', 'required', 'publish_failed', 'stopped', 'part_unknown', 'whole_fields', 'nothing', 'cell', 'loses' ) as $reason )
            $this->assertNotSame( '', expAiTranslationSyncServerFunctions::refusalText( $reason ), $reason );
        $this->assertNotSame( '', expAiTranslationSyncServerFunctions::refusalText( 'something new' ), 'an unknown reason still says something' );
    }
}
