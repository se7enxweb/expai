<?php
/**
 * expAiTranslationReview against a throwaway database: opening a review, reading it back by version, the rule for a
 * reused version number, settling a row whose draft vanished, final decisions, and settling on publish.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expAiDatabaseTestCase.php';

use PHPUnit\Framework\Attributes\Group;

#[Group( 'database' )]
class expAiTranslationReviewStoreTest extends expAiDatabaseTestCase
{
    const OBJECT_ID = 9001;

    protected function setUp(): void
    {
        parent::setUp();
        // the database is made once per class: every test starts without the rows of the one before
        foreach ( array( expAiTranslationReview::definition(), eZContentObjectVersion::definition() ) as $definition )
            eZPersistentObject::removeObject( $definition, array( 'contentobject_id' => self::OBJECT_ID ) );
        expAiTranslationReview::forgetTable();
    }

    /** A version row of the object, made `$age` seconds ago. */
    private function version( $number, $age = 100 )
    {
        $created = time() - $age;
        $version = new eZContentObjectVersion( array( 'contentobject_id' => self::OBJECT_ID, 'version' => $number, 'created' => $created,
                                                      'modified' => $created, 'creator_id' => 14, 'status' => 0, 'initial_language_id' => 2,
                                                      'language_mask' => 3 ) );
        $version->store();
        return $created;
    }

    private function open( $version, $extra = array() )
    {
        return expAiTranslationReview::open( $extra + array( 'contentobject_id' => self::OBJECT_ID, 'version' => $version, 'language_code' => 'ger-DE',
                                                              'source_version' => 1, 'draft_log_id' => 5,
                                                              'sync_before' => array( 'state' => 'queued', 'draft_version' => 0 ) ) );
    }

    public function testOpenAndFetchByVersion(): void
    {
        $this->version( 2 );
        $row = $this->open( 2 );
        $this->assertSame( 'review', $row->attribute( 'state' ) );
        $found = expAiTranslationReview::fetchByVersion( self::OBJECT_ID, 2 );
        $this->assertSame( (int) $row->attribute( 'id' ), (int) $found->attribute( 'id' ) );
        $this->assertSame( 1, (int) $found->attribute( 'source_version' ) );
        $this->assertSame( 5, (int) $found->attribute( 'draft_log_id' ) );
        $this->assertSame( array( 'sync_before' => array( 'state' => 'queued', 'draft_version' => 0 ) ), $found->parts() );
        $this->assertNotNull( expAiTranslationReview::fetchByVersion( self::OBJECT_ID, 2, 'ger-DE' ) );
        $this->assertNull( expAiTranslationReview::fetchByVersion( self::OBJECT_ID, 2, 'fre-FR' ) );
        $this->assertNull( expAiTranslationReview::fetchByVersion( self::OBJECT_ID, 3 ) );

        // a rerun of the same job opens nothing new
        $again = $this->open( 2 );
        $this->assertSame( (int) $row->attribute( 'id' ), (int) $again->attribute( 'id' ) );
        $this->assertSame( 1, (int) eZPersistentObject::count( expAiTranslationReview::definition(), array( 'contentobject_id' => self::OBJECT_ID ) ) );
    }

    public function testAReusedVersionNumberIsIgnored(): void
    {
        $this->version( 2, 0 );
        // the row belongs to a version of this number that was removed a minute ago
        $old = new expAiTranslationReview( array( 'contentobject_id' => self::OBJECT_ID, 'version' => 2, 'language_code' => 'ger-DE',
                                                  'state' => 'review', 'created' => time() - 60, 'modified' => time() - 60 ) );
        $old->store();
        $this->assertNull( expAiTranslationReview::fetchByVersion( self::OBJECT_ID, 2 ) );
        $this->assertSame( array(), expAiTranslationReview::fetchForVersions( self::OBJECT_ID, array( 2 ) ) );

        $new = $this->open( 2 );
        $this->assertNotSame( (int) $old->attribute( 'id' ), (int) $new->attribute( 'id' ), 'the row of the removed version is replaced' );
        $this->assertSame( (int) $new->attribute( 'id' ), (int) expAiTranslationReview::fetchByVersion( self::OBJECT_ID, 2 )->attribute( 'id' ) );
        $this->assertSame( 1, (int) eZPersistentObject::count( expAiTranslationReview::definition(), array( 'contentobject_id' => self::OBJECT_ID ) ) );
    }

    public function testAVanishedDraftIsSettledOnTheNextRead(): void
    {
        $this->version( 2 );
        $row = $this->open( 2 );
        eZPersistentObject::removeObject( eZContentObjectVersion::definition(), array( 'contentobject_id' => self::OBJECT_ID, 'version' => 2 ) );
        $found = expAiTranslationReview::fetchByVersion( self::OBJECT_ID, 2 );
        $this->assertSame( 'rejected', $found->attribute( 'state' ) );
        $this->assertSame( 'removed', $found->attribute( 'reason' ) );
        $stored = eZPersistentObject::fetchObject( expAiTranslationReview::definition(), null, array( 'id' => (int) $row->attribute( 'id' ) ) );
        $this->assertSame( 'rejected', $stored->attribute( 'state' ), 'stored, not only shown' );
    }

    public function testFetchForVersionsReadsSeveralVersionsAtOnce(): void
    {
        foreach ( array( 2, 3, 4 ) as $number )
        {
            $this->version( $number );
            $this->open( $number );
        }
        $rows = expAiTranslationReview::fetchForVersions( self::OBJECT_ID, array( 2, 3, 4, 5 ) );
        $this->assertSame( array( self::OBJECT_ID . ':2', self::OBJECT_ID . ':3', self::OBJECT_ID . ':4' ), array_keys( $rows ) );
        $this->assertSame( array_keys( $rows ), array_keys( expAiTranslationReview::fetchForObject( self::OBJECT_ID, array( 2, 3, 4 ) ) ) );
        $this->assertSame( array(), expAiTranslationReview::fetchForVersions( self::OBJECT_ID, array() ) );
    }

    public function testDecideRefusesAFinalState(): void
    {
        $this->version( 2 );
        $row = $this->open( 2 );
        $row->decide( 'reject', array( 'reason' => 'too literal', 'reviewer_id' => 14 ) );
        $this->assertSame( 'rejected', $row->attribute( 'state' ) );
        $this->assertSame( 14, (int) $row->attribute( 'reviewer_id' ) );
        try
        {
            $row->decide( 'accept_done' );
            $this->fail( 'a rejected review was accepted' );
        }
        catch ( expAiException $e )
        {
            $this->assertSame( 'rejected', eZPersistentObject::fetchObject( expAiTranslationReview::definition(), null, array( 'id' => (int) $row->attribute( 'id' ) ) )->attribute( 'state' ) );
        }
    }

    public function testDecideKeepsAHeldReviewAndMergesParts(): void
    {
        $this->version( 2 );
        $row = $this->open( 2 );
        $row->decide( 'accept_held', array( 'result_version' => 5, 'parts_json' => array( 'held' => true ) ) );
        $this->assertSame( 'review', $row->attribute( 'state' ) );
        $this->assertSame( 5, (int) $row->attribute( 'result_version' ) );
        $this->assertSame( array( 'sync_before' => array( 'state' => 'queued', 'draft_version' => 0 ), 'held' => true ), $row->parts() );
    }

    public function testSettleOnPublishFindsResultVersion(): void
    {
        $this->version( 2 );
        $this->version( 3 );
        $own = $this->open( 2 );
        $made = $this->open( 3 );
        $made->decide( 'accept_held', array( 'result_version' => 7 ) );

        $this->assertSame( 0, expAiTranslationReview::settleOnPublish( self::OBJECT_ID, 6 ), 'another publish settles nothing' );
        $this->assertSame( 0, expAiTranslationReview::settleOnPublish( self::OBJECT_ID + 1, 2 ), 'another object' );
        $this->assertSame( 1, expAiTranslationReview::settleOnPublish( self::OBJECT_ID, 2 ), 'the version itself' );
        $this->assertSame( 1, expAiTranslationReview::settleOnPublish( self::OBJECT_ID, 7 ), 'the version an acceptance made' );
        $this->assertSame( 0, expAiTranslationReview::settleOnPublish( self::OBJECT_ID, 7 ), 'a decision is final' );
        foreach ( array( $own, $made ) as $row )
            $this->assertSame( 'accepted', eZPersistentObject::fetchObject( expAiTranslationReview::definition(), null, array( 'id' => (int) $row->attribute( 'id' ) ) )->attribute( 'state' ) );
    }

    public function testSettleOnPublishIgnoresARowOfARemovedVersion(): void
    {
        $this->version( 2, 0 );
        $this->version( 3, 200 );
        $this->version( 7, 0 );
        // a row of a version 2 that was removed a minute ago, and a row accepted into a version 7 that was removed since
        $stale = new expAiTranslationReview( array( 'contentobject_id' => self::OBJECT_ID, 'version' => 2, 'language_code' => 'ger-DE',
                                                    'state' => 'review', 'created' => time() - 60, 'modified' => time() - 60 ) );
        $stale->store();
        $staleResult = new expAiTranslationReview( array( 'contentobject_id' => self::OBJECT_ID, 'version' => 3, 'language_code' => 'ger-DE',
                                                          'state' => 'review', 'result_version' => 7, 'created' => time() - 120, 'modified' => time() - 60 ) );
        $staleResult->store();

        $this->assertSame( 0, expAiTranslationReview::settleOnPublish( self::OBJECT_ID, 2 ), 'the new version 2 is not the one the row was for' );
        $this->assertSame( 0, expAiTranslationReview::settleOnPublish( self::OBJECT_ID, 7 ), 'the new version 7 is not the one the row accepted into' );
        foreach ( array( $stale, $staleResult ) as $row )
        {
            $stored = eZPersistentObject::fetchObject( expAiTranslationReview::definition(), null, array( 'id' => (int) $row->attribute( 'id' ) ) );
            $this->assertSame( 'rejected', $stored->attribute( 'state' ) );
            $this->assertSame( 'removed', $stored->attribute( 'reason' ) );
        }
    }

    public function testWithoutTheTableNothingFails(): void
    {
        eZDB::instance()->query( 'DROP TABLE expai_translation_review' );
        expAiTranslationReview::forgetTable();
        $this->assertNull( expAiTranslationReview::fetchByVersion( self::OBJECT_ID, 2 ) );
        $this->assertNull( $this->open( 2 ) );
        $this->assertSame( array(), expAiTranslationReview::fetchForVersions( self::OBJECT_ID, array( 2 ) ) );
        $this->assertSame( 0, expAiTranslationReview::settleOnPublish( self::OBJECT_ID, 2 ) );
        expAiTranslationReview::forgetTable();
    }
}
