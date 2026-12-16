<?php
/**
 * The review row of a translation draft against a throwaway database: the sync's draft opens it, a rerun and a draft
 * of a person do not, a missing table never fails the draft, and a publish settles the row.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expAiDatabaseTestCase.php';

use PHPUnit\Framework\Attributes\Group;

#[Group( 'database' )]
class expAiTranslationReviewSyncTest extends expAiDatabaseTestCase
{
    const TARGET = 'ger-DE';

    /** @var eZUser|null */
    private $previousUser;

    protected function setUp(): void
    {
        parent::setUp();
        eZContentLanguage::addLanguage( self::TARGET );
        $this->previousUser = eZUser::currentUser();
        $admin = eZUser::fetchByName( 'admin' );
        eZUser::setCurrentlyLoggedInUser( $admin, (int) $admin->attribute( 'contentobject_id' ), eZUser::NO_SESSION_REGENERATE );
        expAiTranslationReview::forgetTable();
    }

    protected function tearDown(): void
    {
        if ( $this->previousUser instanceof eZUser )
            eZUser::setCurrentlyLoggedInUser( $this->previousUser, (int) $this->previousUser->attribute( 'contentobject_id' ), eZUser::NO_SESSION_REGENERATE );
        expAiTranslationReview::forgetTable();
        parent::tearDown();
    }

    private static function xml( $inner )
    {
        return '<?xml version="1.0" encoding="utf-8"?>' . "\n" . '<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" '
             . 'xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/">' . $inner . '</section>' . "\n";
    }

    /** An article in eng-US below the root, with a published ger-DE translation. */
    private function translatedArticle( $title )
    {
        $admin = eZUser::fetchByName( 'admin' );
        $object = eZContentFunctions::createAndPublishObject( array( 'parent_node_id' => 2, 'class_identifier' => 'article',
            'creator_id' => (int) $admin->attribute( 'contentobject_id' ), 'language' => 'eng-US',
            'attributes' => array( 'title' => $title, 'intro' => self::xml( '<paragraph>A small bakery.</paragraph>' ),
                                   'body' => self::xml( '<paragraph>Every morning we bake bread.</paragraph>' ) ) ), false );
        $this->assertInstanceOf( 'eZContentObject', $object );
        $this->publish( $object, self::TARGET, array( 'title' => 'Baeckerei' ) );
        return eZContentObject::fetch( (int) $object->attribute( 'id' ) );
    }

    /** Publishes a new version in a language; returns its number. */
    private function publish( eZContentObject $object, $language, array $values )
    {
        $copyFrom = in_array( $language, array_keys( $object->allLanguages() ), true ) ? false : (string) $object->attribute( 'initial_language_code' );
        $version = $object->createNewVersionIn( $language, $copyFrom, false, true, eZContentObjectVersion::STATUS_DRAFT );
        $version->setAttribute( 'creator_id', eZUser::currentUserID() );
        $version->store();
        foreach ( $object->fetchDataMap( (int) $version->attribute( 'version' ), $language ) as $identifier => $attribute )
            if ( isset( $values[$identifier] ) )
            {
                $attribute->fromString( $values[$identifier] );
                $attribute->store();
            }
        eZOperationHandler::execute( 'content', 'publish', array( 'object_id' => (int) $object->attribute( 'id' ), 'version' => (int) $version->attribute( 'version' ) ) );
        eZContentObject::clearCache( array( (int) $object->attribute( 'id' ) ) );
        return (int) $version->attribute( 'version' );
    }

    private function sync()
    {
        $ini = eZINI::fetchFromFile( 'extension/expai/settings/expai.ini.append.php' );
        $ini->setVariable( 'TranslationSync', 'Enabled', 'enabled' );
        $ini->setVariable( 'TranslationSync', 'Datatypes', array( 'ezstring' ) );
        return new expAiTranslationSync( new expAiConfig( $ini ) );
    }

    /** What the queue hands the applier: the job, an answer and the parameters of a full translation. */
    private function request( expAiTranslationSync $sync, eZContentObject $object, $uuid )
    {
        $plan = $sync->plan( $object, self::TARGET, array( 'mode' => 'full', 'base_version' => 0 ) );
        $this->assertNotEmpty( $plan['units'] );
        $apply = new ReflectionMethod( 'expAiTranslationSync', 'applyParams' );
        $params = $apply->invoke( null, $object, $plan );
        $units = array();
        foreach ( $plan['units'] as $unit )
            $units[] = array( 'id' => $unit['id'], 'text' => 'Baeckerei Mueller' );
        $job = new expQueueJob( array( 'uuid' => $uuid ) );
        return array( $job, array( 'value' => array( 'units' => $units ), 'model' => 'stub-model' ), $params );
    }

    private function rows( eZContentObject $object )
    {
        return eZPersistentObject::fetchObjectList( expAiTranslationReview::definition(), null, array( 'contentobject_id' => (int) $object->attribute( 'id' ) ) );
    }

    public function testDraftWrittenBySyncGetsAReviewRow(): void
    {
        $object = $this->translatedArticle( 'XT bakery' );
        $sync = $this->sync();
        expAiTranslationSync::saveState( (int) $object->attribute( 'id' ), self::TARGET, array( 'state' => 'queued', 'draft_version' => 0, 'error' => 'earlier' ) );
        list( $job, $answer, $params ) = $this->request( $sync, $object, 'review-sync-1' );
        $result = $sync->applyAnswer( $job, $answer, $params );

        $rows = $this->rows( $object );
        $this->assertCount( 1, $rows );
        $row = $rows[0];
        $this->assertSame( 'review', $row->attribute( 'state' ) );
        $this->assertSame( (int) $result['draft_version'], (int) $row->attribute( 'version' ) );
        $this->assertSame( self::TARGET, $row->attribute( 'language_code' ) );
        $this->assertSame( (int) $params['to_version'], (int) $row->attribute( 'source_version' ) );
        $log = expAiDraftLog::fetchByVersion( (int) $object->attribute( 'id' ), (int) $result['draft_version'] );
        $this->assertSame( (int) $log->attribute( 'id' ), (int) $row->attribute( 'draft_log_id' ) );
        $before = $row->parts()['sync_before'];
        $this->assertSame( array( 'state', 'draft_version', 'draft_source_version', 'error', 'written' ), array_keys( $before ) );
        $this->assertSame( 'queued', $before['state'] );
        $this->assertSame( 'earlier', $before['error'] );
        $this->assertSame( 'draft', expAiTranslationSync::state( (int) $object->attribute( 'id' ), self::TARGET )['state'] );
    }

    public function testRerunOfTheSameJobWritesNoSecondRow(): void
    {
        $object = $this->translatedArticle( 'XT bakery rerun' );
        $sync = $this->sync();
        list( $job, $answer, $params ) = $this->request( $sync, $object, 'review-sync-2' );
        $sync->applyAnswer( $job, $answer, $params );
        $again = $sync->applyAnswer( $job, $answer, $params );
        $this->assertTrue( $again['again'] );
        $this->assertCount( 1, $this->rows( $object ) );
    }

    public function testDraftOfAPersonHasNoRow(): void
    {
        $object = $this->translatedArticle( 'XT bakery person' );
        $written = expAiDiff::writeDraft( $object, self::TARGET, array( 'title' => 'Von Hand' ), array( 'title' => 'ezstring' ), array( 'source' => 'edit' ) );
        $this->assertContains( 'title', $written['written'] );
        $this->assertCount( 0, $this->rows( $object ) );
    }

    public function testTheSyncStillWritesItsDraftWithoutTheTable(): void
    {
        $object = $this->translatedArticle( 'XT bakery notable' );
        $sync = $this->sync();
        list( $job, $answer, $params ) = $this->request( $sync, $object, 'review-sync-3' );
        eZDB::instance()->query( 'DROP TABLE expai_translation_review' );
        expAiTranslationReview::forgetTable();
        $result = $sync->applyAnswer( $job, $answer, $params );
        $this->assertContains( 'title', $result['written'] );
        $this->assertSame( 'draft', expAiTranslationSync::state( (int) $object->attribute( 'id' ), self::TARGET )['state'] );
    }

    public function testListenerSettlesAcceptedForTheVersionItself(): void
    {
        $object = $this->translatedArticle( 'XT bakery own' );
        $sync = $this->sync();
        list( $job, $answer, $params ) = $this->request( $sync, $object, 'review-sync-4' );
        $result = $sync->applyAnswer( $job, $answer, $params );
        $this->assertSame( 1, expAiTranslationReviewListener::onPublish( (int) $object->attribute( 'id' ), (int) $result['draft_version'] ) );
        $row = $this->rows( $object )[0];
        $this->assertSame( 'accepted', $row->attribute( 'state' ) );
        $this->assertSame( (int) $result['draft_version'], (int) $row->attribute( 'result_version' ) );
    }

    public function testListenerSettlesAcceptedForResultVersion(): void
    {
        $object = $this->translatedArticle( 'XT bakery result' );
        $sync = $this->sync();
        list( $job, $answer, $params ) = $this->request( $sync, $object, 'review-sync-5' );
        $result = $sync->applyAnswer( $job, $answer, $params );
        $row = $this->rows( $object )[0];
        // an acceptance made version N from the draft; N is published
        $row->setAttribute( 'result_version', 99 );
        $row->store();
        $this->assertSame( 1, expAiTranslationReviewListener::onPublish( (int) $object->attribute( 'id' ), 99 ) );
        $this->assertSame( 'accepted', $this->rows( $object )[0]->attribute( 'state' ) );
        $this->assertGreaterThan( 0, (int) $result['draft_version'] );
    }

    public function testListenerIgnoresOtherPublishes(): void
    {
        $object = $this->translatedArticle( 'XT bakery other' );
        $sync = $this->sync();
        list( $job, $answer, $params ) = $this->request( $sync, $object, 'review-sync-6' );
        $result = $sync->applyAnswer( $job, $answer, $params );
        $id = (int) $object->attribute( 'id' );
        $this->assertSame( 0, expAiTranslationReviewListener::onPublish( $id, (int) $result['draft_version'] + 50 ) );
        $this->assertSame( 0, expAiTranslationReviewListener::onPublish( $id + 1000, (int) $result['draft_version'] ) );
        $this->assertSame( 'review', $this->rows( $object )[0]->attribute( 'state' ) );
    }
}
