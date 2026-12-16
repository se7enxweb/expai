<?php
/**
 * Rejecting a translation draft that waits for review against a throwaway database: the draft is removed as the
 * reviewer, the sync state is back to "waiting" with the reason, the row is closed as rejected and nothing is queued;
 * refused for a version a workflow holds, a decided or claimed row and a reviewer without the rights.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expAiDatabaseTestCase.php';

use PHPUnit\Framework\Attributes\Group;

#[Group( 'database' )]
class expAiTranslationReviewRejectTest extends expAiDatabaseTestCase
{
    const TARGET = 'ger-DE';

    /** @var eZUser|null */
    private $previousUser;

    protected function setUp(): void
    {
        parent::setUp();
        eZContentLanguage::addLanguage( self::TARGET );
        $this->previousUser = eZUser::currentUser();
        $this->logIn( eZUser::fetchByName( 'admin' ) );
        expAiTranslationReview::forgetTable();
    }

    protected function tearDown(): void
    {
        if ( $this->previousUser instanceof eZUser )
            $this->logIn( $this->previousUser );
        expAiTranslationReview::forgetTable();
        parent::tearDown();
    }

    private function logIn( eZUser $user )
    {
        eZUser::setCurrentlyLoggedInUser( $user, (int) $user->attribute( 'contentobject_id' ), eZUser::NO_SESSION_REGENERATE );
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
                                   'body' => self::xml( '<paragraph>Every morning we bake <emphasize>bread</emphasize>.</paragraph><paragraph>We close at noon.</paragraph>' ) ) ), false );
        $this->assertInstanceOf( 'eZContentObject', $object );
        $version = $object->createNewVersionIn( self::TARGET, 'eng-US', false, true, eZContentObjectVersion::STATUS_DRAFT );
        $version->setAttribute( 'creator_id', eZUser::currentUserID() );
        $version->store();
        foreach ( $object->fetchDataMap( (int) $version->attribute( 'version' ), self::TARGET ) as $identifier => $attribute )
            if ( $identifier === 'title' )
            {
                $attribute->fromString( 'Baeckerei' );
                $attribute->store();
            }
        eZOperationHandler::execute( 'content', 'publish', array( 'object_id' => (int) $object->attribute( 'id' ), 'version' => (int) $version->attribute( 'version' ) ) );
        eZContentObject::clearCache( array( (int) $object->attribute( 'id' ) ) );
        return eZContentObject::fetch( (int) $object->attribute( 'id' ) );
    }

    /**
     * The sync writes a full translation as the current user (admin): every block becomes "DE: " and its coded text,
     * so the placeholders of the source are kept.
     * @return array( eZContentObject, int draft version, expAiTranslationReview )
     */
    private function machineDraft( $title )
    {
        $object = $this->translatedArticle( $title );
        $ini = eZINI::fetchFromFile( 'extension/expai/settings/expai.ini.append.php' );
        $ini->setVariable( 'TranslationSync', 'Enabled', 'enabled' );
        $ini->setVariable( 'TranslationSync', 'Datatypes', array( 'ezstring', 'ezxmltext' ) );
        $sync = new expAiTranslationSync( new expAiConfig( $ini ) );
        $plan = $sync->plan( $object, self::TARGET, array( 'mode' => 'full', 'base_version' => 0 ) );
        $this->assertNotEmpty( $plan['units'] );
        $apply = new ReflectionMethod( 'expAiTranslationSync', 'applyParams' );
        $params = $apply->invoke( null, $object, $plan );
        $units = array();
        foreach ( $plan['units'] as $unit )
            $units[] = array( 'id' => $unit['id'], 'text' => 'DE: ' . $unit['new'] );
        expAiTranslationSync::saveState( (int) $object->attribute( 'id' ), self::TARGET, array( 'state' => 'waiting', 'decision' => 'patch' ) );
        $job = new expQueueJob( array( 'uuid' => 'reject-' . bin2hex( random_bytes( 6 ) ) ) );
        $result = $sync->applyAnswer( $job, array( 'value' => array( 'units' => $units ), 'model' => 'stub-model' ), $params );
        $row = expAiTranslationReview::fetchByVersion( (int) $object->attribute( 'id' ), (int) $result['draft_version'], self::TARGET );
        $this->assertInstanceOf( 'expAiTranslationReview', $row );
        $this->assertSame( 'review', $row->attribute( 'state' ) );
        return array( eZContentObject::fetch( (int) $object->attribute( 'id' ) ), (int) $result['draft_version'], $row );
    }

    /**
     * A user (not in any group) with content/read and content/edit plus content/publish limited to one language, and
     * expai/translation_review unless $review is false.
     */
    private function translator( $locale, $review = true )
    {
        $userObject = eZContentClass::fetchByIdentifier( 'user' )->instantiate( 14 );
        $userID = (int) $userObject->attribute( 'id' );
        $login = 'translator-' . bin2hex( random_bytes( 4 ) );
        $user = eZUser::fetch( $userID ) ?: eZUser::create( $userID );
        $user->setAttribute( 'login', $login );
        $user->setAttribute( 'email', $login . '@example.invalid' );
        $user->setAttribute( 'password_hash', eZUser::createHash( $login, bin2hex( random_bytes( 12 ) ), eZUser::site(), eZUser::hashType() ) );
        $user->setAttribute( 'password_hash_type', eZUser::hashType() );
        $user->store();
        $setting = eZUserSetting::fetch( $userID ) ?: eZUserSetting::create( $userID, 1 );
        $setting->setAttribute( 'is_enabled', 1 );
        $setting->store();

        $role = eZRole::create( 'Translation reviewer ' . $login );
        $role->store();
        $role->appendPolicy( 'content', 'read' );
        $role->appendPolicy( 'content', 'edit', array( 'Language' => array( $locale ) ) );
        $role->appendPolicy( 'content', 'publish', array( 'Language' => array( $locale ) ) );
        if ( $review )
            $role->appendPolicy( 'expai', 'translation_review' );
        $role->assignToUser( $userID );
        eZRole::expireCache();
        eZUser::purgeUserCacheByUserId( $userID );
        return eZUser::fetch( $userID );
    }

    private function freshRow( expAiTranslationReview $row )
    {
        return eZPersistentObject::fetchObject( expAiTranslationReview::definition(), null, array( 'id' => (int) $row->attribute( 'id' ) ) );
    }

    private function version( eZContentObject $object, $number )
    {
        return eZContentObjectVersion::fetchVersion( (int) $number, (int) $object->attribute( 'id' ) ) ?: null;
    }

    private function versionCount( eZContentObject $object )
    {
        return count( eZPersistentObject::fetchObjectList( eZContentObjectVersion::definition(), array( 'version' ),
            array( 'contentobject_id' => (int) $object->attribute( 'id' ) ), null, null, false ) );
    }

    private function jobCount()
    {
        // the throwaway database may not have the queue table at all: then nothing can have been queued
        $db = eZDB::instance();
        if ( !$db->arrayQuery( "SHOW TABLES LIKE 'expqueue_job'" ) )
            return 0;
        $rows = $db->arrayQuery( 'SELECT COUNT(*) AS n FROM expqueue_job' );
        return (int) $rows[0]['n'];
    }

    public function testTheSectionShowsTheRejectionAndItsReason(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XR bakery section' );
        $id = (int) $object->attribute( 'id' );
        $result = expAiTranslationReviewAccept::reject( $row, eZUser::fetchByName( 'admin' ), 'terminology wrong' );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] );
        $this->assertSame( 'terminology wrong', expAiTranslationSync::state( $id, self::TARGET )['review_rejected'] );
        $method = new ReflectionMethod( 'expAiTranslationSyncServerFunctions', 'reviewsOf' );
        $reviews = $method->invoke( null, eZContentObject::fetch( $id ), array( self::TARGET => array( 'draft_version' => 0 ) ) );
        $this->assertArrayHasKey( self::TARGET, $reviews );
        $this->assertSame( 'rejected', $reviews[self::TARGET]['state'] );
        $this->assertSame( 'terminology wrong', $reviews[self::TARGET]['reason'] );
    }

    public function testRejectWithReason(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XR bakery reason' );
        $id = (int) $object->attribute( 'id' );
        $this->assertSame( $draft, (int) expAiTranslationSync::state( $id, self::TARGET )['draft_version'] );
        $admin = eZUser::fetchByName( 'admin' );
        $versions = $this->versionCount( $object );
        $jobs = $this->jobCount();

        $result = expAiTranslationReviewAccept::reject( $row, $admin, 'terminology wrong' );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] );
        $this->assertSame( 'rejected', $result['state'] );
        $this->assertNull( $this->version( $object, $draft ), 'the draft is gone' );
        $this->assertSame( $versions - 1, $this->versionCount( $object ) );
        $this->assertSame( 'discarded', expAiDraftLog::fetchByVersion( $id, $draft )->attribute( 'status' ) );

        $fresh = $this->freshRow( $row );
        $this->assertSame( 'rejected', $fresh->attribute( 'state' ) );
        $this->assertSame( 'terminology wrong', $fresh->attribute( 'reason' ) );
        $this->assertSame( (int) $admin->attribute( 'contentobject_id' ), (int) $fresh->attribute( 'reviewer_id' ) );
        $this->assertSame( 0, (int) $fresh->attribute( 'result_version' ) );

        $sync = expAiTranslationSync::state( $id, self::TARGET );
        $this->assertSame( 'waiting', $sync['state'] );
        $this->assertSame( 0, (int) $sync['draft_version'] );
        $this->assertSame( '', $sync['error'] );
        $this->assertSame( 'terminology wrong', $sync['review_rejected'] );
        $this->assertSame( 'patch', $sync['decision'], 'the earlier decision is kept, so the section offers it again' );
        $this->assertSame( $jobs, $this->jobCount(), 'nothing is queued' );
        $this->assertSame( $admin->attribute( 'contentobject_id' ), eZUser::currentUserID() );
    }

    public function testReviewerIsNotTheCreator(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XR bakery other' );
        $reviewer = $this->translator( self::TARGET );
        $result = expAiTranslationReviewAccept::reject( $row, $reviewer );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] );
        $this->assertNull( $this->version( $object, $draft ) );
        $fresh = $this->freshRow( $row );
        $this->assertSame( 'rejected', $fresh->attribute( 'state' ) );
        $this->assertSame( (int) $reviewer->attribute( 'contentobject_id' ), (int) $fresh->attribute( 'reviewer_id' ) );
        $this->assertSame( '', $fresh->attribute( 'reason' ) );
        $this->assertSame( 'waiting', expAiTranslationSync::state( (int) $object->attribute( 'id' ), self::TARGET )['state'] );
    }

    public function testAVersionPendingInAWorkflowIsRefused(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XR bakery pending' );
        $version = $this->version( $object, $draft );
        $version->setAttribute( 'status', eZContentObjectVersion::STATUS_PENDING );
        $version->store();
        $result = expAiTranslationReviewAccept::reject( $row, eZUser::fetchByName( 'admin' ), 'no' );
        $this->assertFalse( $result['ok'] );
        $this->assertSame( 'in_workflow', $result['reason'] );
        $this->assertNotNull( $this->version( $object, $draft ) );
        $fresh = $this->freshRow( $row );
        $this->assertSame( 'review', $fresh->attribute( 'state' ) );
        $this->assertSame( 0, (int) $fresh->attribute( 'result_version' ), 'the claim is released' );
        $this->assertSame( 'draft', expAiTranslationSync::state( (int) $object->attribute( 'id' ), self::TARGET )['state'] );
    }

    public function testDecidedRowsAreRefused(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XR bakery decided' );
        $admin = eZUser::fetchByName( 'admin' );
        $first = expAiTranslationReviewAccept::reject( $row, $admin, 'first' );
        $this->assertTrue( $first['ok'] );
        $again = expAiTranslationReviewAccept::reject( $row, $admin, 'second' );
        $this->assertFalse( $again['ok'] );
        $this->assertSame( 'state', $again['reason'] );
        $this->assertSame( 'first', $this->freshRow( $row )->attribute( 'reason' ) );

        list( $object2, $draft2, $row2 ) = $this->machineDraft( 'XR bakery accepted' );
        $this->assertTrue( expAiTranslationReviewAccept::accept( $row2, $admin )['ok'] );
        $result = expAiTranslationReviewAccept::reject( $row2, $admin );
        $this->assertFalse( $result['ok'] );
        $this->assertSame( 'state', $result['reason'] );
        $this->assertSame( 'accepted', $this->freshRow( $row2 )->attribute( 'state' ) );
    }

    public function testAClaimedRowIsRefused(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XR bakery claimed' );
        $token = expAiTranslationReview::claim( (int) $row->attribute( 'id' ) );
        $this->assertGreaterThan( 0, $token );
        $result = expAiTranslationReviewAccept::reject( $row, eZUser::fetchByName( 'admin' ), 'late' );
        $this->assertFalse( $result['ok'] );
        $this->assertSame( 'state', $result['reason'] );
        $this->assertNotNull( $this->version( $object, $draft ) );
        $fresh = $this->freshRow( $row );
        $this->assertSame( 'review', $fresh->attribute( 'state' ) );
        $this->assertSame( -$token, (int) $fresh->attribute( 'result_version' ), 'the accept keeps its claim' );
    }

    public function testWithoutTheRightsNothingChanges(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XR bakery rights' );
        $reviewer = $this->translator( 'eng-US' );
        $result = expAiTranslationReviewAccept::reject( $row, $reviewer, 'x' );
        $this->assertFalse( $result['ok'] );
        $this->assertSame( 'edit', $result['reason'] );
        $this->assertNotNull( $this->version( $object, $draft ) );
        $fresh = $this->freshRow( $row );
        $this->assertSame( 'review', $fresh->attribute( 'state' ) );
        $this->assertSame( 0, (int) $fresh->attribute( 'result_version' ) );
        $this->assertSame( 'draft', expAiTranslationSync::state( (int) $object->attribute( 'id' ), self::TARGET )['state'] );
    }

    public function testWithoutTheReviewPolicyNothingChanges(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XR bakery policy' );
        $reviewer = $this->translator( self::TARGET, false );
        $result = expAiTranslationReviewAccept::reject( $row, $reviewer, 'x' );
        $this->assertFalse( $result['ok'] );
        $this->assertSame( 'policy', $result['reason'] );
        $this->assertNotNull( $this->version( $object, $draft ) );
        $fresh = $this->freshRow( $row );
        $this->assertSame( 'review', $fresh->attribute( 'state' ) );
        $this->assertSame( 0, (int) $fresh->attribute( 'reviewer_id' ) );
        $this->assertSame( 0, (int) $fresh->attribute( 'result_version' ) );
        $this->assertSame( 'draft', expAiTranslationSync::state( (int) $object->attribute( 'id' ), self::TARGET )['state'] );
    }

    public function testANewerDraftKeepsItsSyncState(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XR bakery newer' );
        $id = (int) $object->attribute( 'id' );
        expAiTranslationSync::saveState( $id, self::TARGET, array( 'state' => 'draft', 'draft_version' => $draft + 5 ) );
        $this->assertTrue( expAiTranslationReviewAccept::reject( $row, eZUser::fetchByName( 'admin' ), 'old one' )['ok'] );
        $sync = expAiTranslationSync::state( $id, self::TARGET );
        $this->assertSame( 'draft', $sync['state'] );
        $this->assertSame( $draft + 5, (int) $sync['draft_version'] );
    }
}
