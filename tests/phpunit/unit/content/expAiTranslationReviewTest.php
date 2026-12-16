<?php
/**
 * expAiTranslationReview: the states of a machine-made translation draft and the transitions between them, which
 * need no database, and the shape of the definition.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/../core/expaicoretestcase.php';

class expAiTranslationReviewTest extends expAiCoreTestCase
{
    public function testTransitionsOfTheDesign(): void
    {
        $review = expAiTranslationReview::STATE_REVIEW;
        $this->assertSame( expAiTranslationReview::STATE_ACCEPTED, expAiTranslationReview::transition( $review, 'accept_done' ) );
        $this->assertSame( $review, expAiTranslationReview::transition( $review, 'accept_held' ) );
        $this->assertSame( expAiTranslationReview::STATE_ACCEPTED, expAiTranslationReview::transition( $review, 'workflow_published' ) );
        foreach ( array( 'reject', 'removed', 'refused' ) as $event )
            $this->assertSame( expAiTranslationReview::STATE_REJECTED, expAiTranslationReview::transition( $review, $event ), $event );
        $this->assertNull( expAiTranslationReview::transition( $review, 'unknown' ) );

        foreach ( array( expAiTranslationReview::STATE_ACCEPTED, expAiTranslationReview::STATE_REJECTED ) as $final )
        {
            foreach ( array( 'accept_done', 'accept_held', 'workflow_published', 'reject', 'removed', 'refused', 'unknown' ) as $event )
                $this->assertNull( expAiTranslationReview::transition( $final, $event ), "$final / $event: decisions are final" );
        }
        $this->assertNull( expAiTranslationReview::transition( 'nonsense', 'reject' ) );
    }

    public function testReconcileTurnsAVanishedDraftIntoRejectedRemoved(): void
    {
        $row = array( 'state' => 'review', 'result_version' => 0, 'parts_json' => '' );
        $this->assertSame( array( 'state' => 'rejected', 'reason' => 'removed' ),
                           expAiTranslationReview::reconcile( $row, false, '' ) );
    }

    public function testReconcileKeepsAReviewWhoseDraftExists(): void
    {
        $row = array( 'state' => 'review', 'result_version' => 0, 'parts_json' => '' );
        $this->assertSame( array(), expAiTranslationReview::reconcile( $row, true, expAiDraftLog::STATUS_DRAFT ) );

        // accepted into a new version that is not published yet: the draft is gone, the row stays
        $row['result_version'] = 9;
        $this->assertSame( array(), expAiTranslationReview::reconcile( $row, false, '' ) );

        // held by a workflow: still waiting, or published meanwhile
        $row = array( 'state' => 'review', 'result_version' => 0, 'parts_json' => json_encode( array( 'held' => true ) ) );
        $this->assertSame( array(), expAiTranslationReview::reconcile( $row, true, expAiDraftLog::STATUS_PENDING ) );
        $this->assertSame( array(), expAiTranslationReview::reconcile( $row, true, expAiDraftLog::STATUS_PUBLISHED ) );
        // the workflow let it go without publishing
        $this->assertSame( array( 'state' => 'rejected', 'reason' => 'not published' ),
                           expAiTranslationReview::reconcile( $row, true, expAiDraftLog::STATUS_DRAFT ) );
    }

    public function testReconcileJudgesAHeldAcceptanceByItsNewVersion(): void
    {
        // accepted into version 9, which an approval workflow holds; the draft itself is gone
        $row = array( 'state' => 'review', 'result_version' => 9, 'parts_json' => json_encode( array( 'held' => true, 'note' => 'waiting' ) ) );
        $this->assertSame( array(), expAiTranslationReview::reconcile( $row, false, '', null ), 'not looked up' );
        $this->assertSame( array(), expAiTranslationReview::reconcile( $row, false, '', eZContentObjectVersion::STATUS_PENDING ) );
        $this->assertSame( array( 'state' => 'accepted' ), expAiTranslationReview::reconcile( $row, false, '', eZContentObjectVersion::STATUS_PUBLISHED ) );
        $this->assertSame( array( 'state' => 'accepted' ), expAiTranslationReview::reconcile( $row, false, '', eZContentObjectVersion::STATUS_ARCHIVED ) );
        foreach ( array( eZContentObjectVersion::STATUS_DRAFT, eZContentObjectVersion::STATUS_REJECTED ) as $status )
            $this->assertSame( array( 'state' => 'rejected', 'reason' => 'not published' ), expAiTranslationReview::reconcile( $row, false, '', $status ), "status $status" );
        $this->assertSame( array( 'state' => 'rejected', 'reason' => 'removed' ), expAiTranslationReview::reconcile( $row, false, '', -1 ) );

        // not held: an acceptance in progress, the listener settles it
        $row['parts_json'] = '';
        $this->assertSame( array(), expAiTranslationReview::reconcile( $row, false, '', eZContentObjectVersion::STATUS_DRAFT ) );
    }

    public function testReconcileLeavesDecidedRowsAlone(): void
    {
        foreach ( array( 'accepted', 'rejected' ) as $state )
            $this->assertSame( array(), expAiTranslationReview::reconcile(
                array( 'state' => $state, 'result_version' => 0, 'parts_json' => json_encode( array( 'held' => true ) ) ), false, '' ), $state );
    }

    public function testDefinitionKeysAndClassName(): void
    {
        $definition = expAiTranslationReview::definition();
        $this->assertSame( 'expai_translation_review', $definition['name'] );
        $this->assertSame( 'expAiTranslationReview', $definition['class_name'] );
        $this->assertSame( 'id', $definition['increment_key'] );
        $this->assertSame( array( 'id' ), $definition['keys'] );
        $columns = expAiSchema::definition()['expai_translation_review']['fields'];
        $this->assertSame( array_keys( $columns ), array_values( array_intersect( array_keys( $columns ), array_keys( $definition['fields'] ) ) ),
                           'the class knows every column of the table' );
        $this->assertSame( array(), array_diff( array_keys( $definition['fields'] ), array_keys( $columns ) ), 'and no other' );
        $this->assertSame( expAiTranslationReview::STATE_REVIEW, $definition['fields']['state']['default'] );
    }

    public function testListenerIgnoresAMissingTable(): void
    {
        $table = new ReflectionProperty( 'expAiTranslationReview', 'TableExists' );
        $this->cleanup( static function () use ( $table ) { $table->setValue( null, null ); } );
        $table->setValue( null, false );
        $this->assertSame( 0, expAiTranslationReviewListener::onPublish( 1, 2 ) );
    }

    public function testTheListenerIsRegisteredInTheExtensionsSiteIni(): void
    {
        $ini = file_get_contents( __DIR__ . '/../../../../settings/site.ini.append.php' );
        $this->assertStringContainsString( 'Listeners[]=content/publish@expAiTranslationReviewListener::onPublish', $ini );
    }
}
