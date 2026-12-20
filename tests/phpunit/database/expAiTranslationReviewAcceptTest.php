<?php
/**
 * Accepting a translation draft against a throwaway database: published as the reviewer through content/publish,
 * held by an approval workflow, with an edited block, by a reviewer who did not create the draft, and refused for a
 * reviewer limited to another language; a held acceptance the approver refuses, parallel acceptances, a stale claim
 * taken over, and the undo of a failed publish. Also the review data of a real draft (expAiTranslationReviewView::forRow()).
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expAiDatabaseTestCase.php';

use PHPUnit\Framework\Attributes\Group;

#[Group( 'database' )]
class expAiTranslationReviewAcceptTest extends expAiDatabaseTestCase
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
    private function translatedArticle( $title, $translated = true )
    {
        $admin = eZUser::fetchByName( 'admin' );
        $object = eZContentFunctions::createAndPublishObject( array( 'parent_node_id' => 2, 'class_identifier' => 'article',
            'creator_id' => (int) $admin->attribute( 'contentobject_id' ), 'language' => 'eng-US',
            'attributes' => array( 'title' => $title, 'intro' => self::xml( '<paragraph>A small bakery.</paragraph>' ),
                                   'body' => self::xml( '<paragraph>Every morning we bake <emphasize>bread</emphasize>.</paragraph><paragraph>We close at noon.</paragraph>' ) ) ), false );
        $this->assertInstanceOf( 'eZContentObject', $object );
        if ( !$translated )
            return $object;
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
    private function machineDraft( $title, $translated = true )
    {
        $object = $this->translatedArticle( $title, $translated );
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
        $job = new expQueueJob( array( 'uuid' => 'accept-' . bin2hex( random_bytes( 6 ) ) ) );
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

    public function testWithoutWorkflow(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery plain' );
        $admin = eZUser::fetchByName( 'admin' );
        $result = expAiTranslationReviewAccept::accept( $row, $admin );

        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] );
        $this->assertSame( 'published', $result['status'] );
        $this->assertSame( 'accept_done', $result['outcome'] );
        $new = (int) $result['result_version'];
        $this->assertGreaterThan( $draft, $new );
        $this->assertSame( eZContentObjectVersion::STATUS_PUBLISHED, (int) $this->version( $object, $new )->attribute( 'status' ) );
        $this->assertNull( $this->version( $object, $draft ), 'the machine draft is removed' );

        $fresh = $this->freshRow( $row );
        $this->assertSame( 'accepted', $fresh->attribute( 'state' ) );
        $this->assertSame( $new, (int) $fresh->attribute( 'result_version' ) );
        $this->assertSame( (int) $admin->attribute( 'contentobject_id' ), (int) $fresh->attribute( 'reviewer_id' ) );
        $values = expAiDiff::values( eZContentObject::fetch( (int) $object->attribute( 'id' ) ), $new, self::TARGET );
        $this->assertSame( 'DE: XA bakery plain', $values['title']['value'] );
        $this->assertSame( $new, (int) expAiTranslationSync::state( (int) $object->attribute( 'id' ), self::TARGET )['draft_version'] );
        $this->assertFalse( $result['source_changed']['changed'] );
        $log = expAiDraftLog::fetchByVersion( (int) $object->attribute( 'id' ), $new );
        $this->assertSame( 'published', $log->attribute( 'status' ), 'the published version keeps the label' );
        $this->assertSame( 'translation', $log->attribute( 'source' ) );
    }

    /** The review of a language as the Translations section reads it (reviewsOf()). */
    private function reviewsOf( eZContentObject $object )
    {
        $method = new ReflectionMethod( 'expAiTranslationSyncServerFunctions', 'reviewsOf' );
        return $method->invoke( null, $object, array( self::TARGET => array( 'draft_version' => 0 ) ) );
    }

    public function testTheSectionStillFindsTheReviewAfterAnAcceptance(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery section' );
        $this->assertSame( 'review', $this->reviewsOf( $object )[self::TARGET]['state'] );
        $result = expAiTranslationReviewAccept::accept( $row, eZUser::fetchByName( 'admin' ) );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] );
        $review = $this->reviewsOf( eZContentObject::fetch( (int) $object->attribute( 'id' ) ) );
        $this->assertArrayHasKey( self::TARGET, $review );
        $this->assertSame( 'accepted', $review[self::TARGET]['state'] );
        $this->assertSame( (int) $result['result_version'], $review[self::TARGET]['result_version'] );
    }

    public function testAcceptInALanguageTheObjectDoesNotHaveYetIsRefusedAndChangesNothing(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery new language', false );
        $objectID = (int) $object->attribute( 'id' );
        $this->assertNotContains( self::TARGET, $object->availableLanguages() );
        $before = $this->versionCount( $object );
        $result = expAiTranslationReviewAccept::accept( $row, eZUser::fetchByName( 'admin' ) );
        $this->assertFalse( $result['ok'] );
        $this->assertSame( 'new_language', $result['reason'] );
        $this->assertSame( $before, $this->versionCount( $object ) );
        $this->assertNotNull( $this->version( $object, $draft ), 'the machine draft stays' );
        $this->assertSame( 'review', $this->freshRow( $row )->attribute( 'state' ) );
        $this->assertNotContains( self::TARGET, eZContentObject::fetch( $objectID )->availableLanguages() );
        $this->assertNotSame( '', expAiTranslationSyncServerFunctions::refusalText( 'new_language' ) );
    }

    public function testWithAnApprovalWorkflow(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery approval' );
        $admin = eZUser::fetchByName( 'admin' );
        $workflow = $this->approvalWorkflow( (int) $admin->attribute( 'contentobject_id' ) );
        try
        {
            $reviewer = $this->translator( self::TARGET );
            $result = expAiTranslationReviewAccept::accept( $row, $reviewer );
            $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] );
            $this->assertSame( 'pending', $result['status'] );
            $this->assertSame( 'accept_held', $result['outcome'] );
            $new = (int) $result['result_version'];
            $this->assertSame( eZContentObjectVersion::STATUS_PENDING, (int) $this->version( $object, $new )->attribute( 'status' ) );
            $this->assertNull( $this->version( $object, $draft ) );
            $held = $this->freshRow( $row );
            $this->assertSame( 'review', $held->attribute( 'state' ) );
            $this->assertSame( 'waiting', $held->parts()['note'] );
            $this->assertTrue( $held->parts()['held'] );
            $this->assertSame( $new, (int) $held->attribute( 'result_version' ) );
            $this->assertSame( 'pending', expAiDraftLog::fetchByVersion( (int) $object->attribute( 'id' ), $new )->attribute( 'status' ) );

            // the approver approves, the workflow cronjob publishes, the publish listener settles the row
            $this->logIn( $admin );
            $items = eZPersistentObject::fetchObjectList( eZCollaborationItem::definition(), null, array( 'type_identifier' => 'ezapprove' ), array( 'id' => 'desc' ) );
            $this->assertNotEmpty( $items, 'the approve event made a collaboration item' );
            $item = $items[0];
            $item->setAttribute( 'data_int3', eZApproveCollaborationHandler::STATUS_ACCEPTED );
            $item->setAttribute( 'status', eZCollaborationItem::STATUS_INACTIVE );
            $item->setAttribute( 'modified', time() );
            $item->setIsActive( false );
            $item->sync();
            $this->runDeferredWorkflows();
            $this->assertSame( eZContentObjectVersion::STATUS_PUBLISHED, (int) $this->version( $object, $new )->attribute( 'status' ) );
            $this->assertSame( 'accepted', $this->freshRow( $row )->attribute( 'state' ) );
        }
        finally
        {
            eZTrigger::removeTriggerForWorkflow( (int) $workflow->attribute( 'id' ) );
        }
    }

    public function testHeldAcceptSettlesWhenTheApproverRefusesTheCopy(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery refused' );
        $admin = eZUser::fetchByName( 'admin' );
        $workflow = $this->approvalWorkflow( (int) $admin->attribute( 'contentobject_id' ) );
        try
        {
            $reviewer = $this->translator( self::TARGET );
            $result = expAiTranslationReviewAccept::accept( $row, $reviewer );
            $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] );
            $this->assertSame( 'accept_held', $result['outcome'] );
            $new = (int) $result['result_version'];
            $objectID = (int) $object->attribute( 'id' );
            $this->assertSame( 'review', expAiTranslationReview::fetchByVersion( $objectID, $draft, self::TARGET )->attribute( 'state' ), 'still waiting' );

            // the approver denies, the workflow cronjob cancels the publish: the copy is a draft again
            $this->logIn( $admin );
            $items = eZPersistentObject::fetchObjectList( eZCollaborationItem::definition(), null, array( 'type_identifier' => 'ezapprove' ), array( 'id' => 'desc' ) );
            $this->assertNotEmpty( $items );
            $item = $items[0];
            $item->setAttribute( 'data_int3', eZApproveCollaborationHandler::STATUS_DENIED );
            $item->setAttribute( 'status', eZCollaborationItem::STATUS_INACTIVE );
            $item->setAttribute( 'modified', time() );
            $item->setIsActive( false );
            $item->sync();
            $this->runDeferredWorkflows();
            $this->assertSame( eZContentObjectVersion::STATUS_DRAFT, (int) $this->version( $object, $new )->attribute( 'status' ) );

            $settled = expAiTranslationReview::fetchByVersion( $objectID, $draft, self::TARGET );
            $this->assertSame( 'rejected', $settled->attribute( 'state' ) );
            $this->assertSame( 'not published', $settled->attribute( 'reason' ) );
            $this->assertSame( 'rejected', $this->freshRow( $row )->attribute( 'state' ), 'stored' );
            $this->assertSame( 'rejected', $this->reviewsOf( eZContentObject::fetch( $objectID ) )[self::TARGET]['state'], 'the section shows the refused copy' );
        }
        finally
        {
            eZTrigger::removeTriggerForWorkflow( (int) $workflow->attribute( 'id' ) );
        }
    }

    public function testHeldAcceptSettlesWhenTheCopyIsRemoved(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery copy gone' );
        $admin = eZUser::fetchByName( 'admin' );
        $workflow = $this->approvalWorkflow( (int) $admin->attribute( 'contentobject_id' ) );
        try
        {
            $result = expAiTranslationReviewAccept::accept( $row, $this->translator( self::TARGET ) );
            $this->assertSame( 'accept_held', $result['outcome'], 'refused: ' . $result['reason'] );
            $objectID = (int) $object->attribute( 'id' );
            $copy = $this->version( $object, (int) $result['result_version'] );
            $copy->setAttribute( 'status', eZContentObjectVersion::STATUS_DRAFT );
            $copy->store();
            $copy->removeThis();

            $settled = expAiTranslationReview::fetchByVersion( $objectID, $draft, self::TARGET );
            $this->assertSame( 'rejected', $settled->attribute( 'state' ) );
            $this->assertSame( 'removed', $settled->attribute( 'reason' ) );
        }
        finally
        {
            eZTrigger::removeTriggerForWorkflow( (int) $workflow->attribute( 'id' ) );
        }
    }

    public function testAParallelAcceptIsRefused(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery parallel' );
        $admin = eZUser::fetchByName( 'admin' );
        $id = (int) $row->attribute( 'id' );
        // another run holds the row
        $token = expAiTranslationReview::claim( $id );
        $this->assertGreaterThan( 0, $token );
        $this->assertSame( 0, expAiTranslationReview::claim( $id ), 'a second claim is refused' );
        $before = $this->versionCount( $object );
        $result = expAiTranslationReviewAccept::accept( $row, $admin );
        $this->assertFalse( $result['ok'] );
        $this->assertSame( 'state', $result['reason'] );
        $this->assertSame( $before, $this->versionCount( $object ), 'no version was made' );
        $this->assertSame( -$token, (int) $this->freshRow( $row )->attribute( 'result_version' ), 'the other run keeps its claim' );

        expAiTranslationReview::release( $id, $token );
        $this->assertSame( 0, (int) $this->freshRow( $row )->attribute( 'result_version' ) );
        $result = expAiTranslationReviewAccept::accept( $row, $admin );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] );
        $this->assertSame( 'accepted', $this->freshRow( $row )->attribute( 'state' ) );
        $this->assertSame( 0, expAiTranslationReview::claim( $id ), 'a decided row cannot be claimed' );
    }

    public function testAHeldRowCannotBeAcceptedAgain(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery twice' );
        $admin = eZUser::fetchByName( 'admin' );
        $workflow = $this->approvalWorkflow( (int) $admin->attribute( 'contentobject_id' ) );
        try
        {
            $first = expAiTranslationReviewAccept::accept( $row, $this->translator( self::TARGET ) );
            $this->assertSame( 'accept_held', $first['outcome'], 'refused: ' . $first['reason'] );
            $second = expAiTranslationReviewAccept::accept( $row, $admin );
            $this->assertFalse( $second['ok'] );
            $this->assertSame( 'state', $second['reason'] );
            $this->assertSame( (int) $first['result_version'], (int) $this->freshRow( $row )->attribute( 'result_version' ), 'the held version is kept' );
        }
        finally
        {
            eZTrigger::removeTriggerForWorkflow( (int) $workflow->attribute( 'id' ) );
        }
    }

    public function testEditedBlock(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery edit' );
        $reviewer = $this->translator( self::TARGET );
        $result = expAiTranslationReviewAccept::accept( $row, $reviewer, array( 'body' => array( 1 => 'Wir schliessen mittags.' ) ) );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] . ' ' . $result['message'] );
        $this->assertSame( 'published', $result['status'] );
        $values = expAiDiff::values( eZContentObject::fetch( (int) $object->attribute( 'id' ) ), (int) $result['result_version'], self::TARGET );
        $body = $values['body']['value'];
        $this->assertStringContainsString( 'Wir schliessen mittags.', $body, 'the edited block' );
        $this->assertStringNotContainsString( 'We close at noon', $body );
        $this->assertStringContainsString( 'DE: Every morning we bake <emphasize>bread</emphasize>.', $body, 'the proposed block, markup kept' );
        $this->assertSame( 'DE: XA bakery edit', $values['title']['value'] );
    }

    /**
     * A reviewed draft is no longer the assistant's text alone: the fields the reviewer took as proposed are marked
     * "checked", the field with an edited block "human" (not "ai", which would claim the reviewer's sentence for the model).
     */
    public function testAcceptMarksReviewedFieldsCheckedAndEditedOnesHuman(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery marks' );
        $reviewer = $this->translator( self::TARGET );
        $result = expAiTranslationReviewAccept::accept( $row, $reviewer, array( 'body' => array( 1 => 'Wir schliessen mittags.' ) ) );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] . ' ' . $result['message'] );
        $new = (int) $result['result_version'];
        $fresh = eZContentObject::fetch( (int) $object->attribute( 'id' ) );
        $ids = array();
        foreach ( $fresh->fetchDataMap( $new, self::TARGET ) as $identifier => $attribute )
            $ids[$identifier] = (int) $attribute->attribute( 'contentclassattribute_id' );
        $states = expAiFieldProvenance::states( $fresh, $new, self::TARGET );
        $this->assertSame( 'human', $states[$ids['body']], 'the field with the edited block' );
        $this->assertSame( 'checked', $states[$ids['title']], 'a field taken as proposed after review' );
    }

    /** A field the draft leaves as published is not "reviewed": an earlier mark of it (ai here) stays. */
    public function testAcceptKeepsTheMarkOfAFieldTheDraftDidNotChange(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery keep' );
        $objectID = (int) $object->attribute( 'id' );
        $current = (int) $object->attribute( 'current_version' );
        $intro = $object->fetchDataMap( $current, self::TARGET )['intro'];
        $introID = (int) $intro->attribute( 'contentclassattribute_id' );
        // the published intro of the translation was written by the assistant earlier, and the draft leaves it as it is
        expAiFieldProvenance::recordWritten( $objectID, $current, self::TARGET, $introID, expAiFieldProvenance::fingerprint( $intro ) );
        $draftIntro = $object->fetchDataMap( $draft, self::TARGET )['intro'];
        $draftIntro->setAttribute( 'data_text', $intro->attribute( 'data_text' ) );
        $draftIntro->store();
        $result = expAiTranslationReviewAccept::accept( $row, eZUser::fetchByName( 'admin' ) );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] );
        $fresh = eZContentObject::fetch( $objectID );
        $new = (int) $result['result_version'];
        $this->assertSame( expAiDiff::values( $fresh, $current, self::TARGET )['intro']['value'], expAiDiff::values( $fresh, $new, self::TARGET )['intro']['value'] );
        $states = expAiFieldProvenance::states( $fresh, $new, self::TARGET );
        $this->assertSame( 'ai', $states[$introID], 'not made "checked" by a review that did not touch it' );
        $titleID = (int) $fresh->fetchDataMap( $new, self::TARGET )['title']->attribute( 'contentclassattribute_id' );
        $this->assertSame( 'checked', $states[$titleID], 'the field the draft changed' );
    }

    /** The version list (Scenario: Version list): the draft shows "For review", the version it was accepted into "Accepted". */
    public function testTheVersionListStates(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery list' );
        $objectID = (int) $object->attribute( 'id' );
        $this->assertSame( array( $draft => 'review' ), expAiTranslationReview::forVersionList( $objectID, array( 1, 2, $draft ) ) );
        $result = expAiTranslationReviewAccept::accept( $row, eZUser::fetchByName( 'admin' ) );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] );
        expAiTranslationReview::forgetTable();
        $new = (int) $result['result_version'];
        $this->assertSame( array( $new => 'accepted' ), expAiTranslationReview::forVersionList( $objectID, array( 1, 2, $new ) ) );
    }

    public function testEditThatBreaksThePlaceholdersIsRefused(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery markup' );
        $reviewer = $this->translator( self::TARGET );
        $before = $this->versionCount( $object );
        $result = expAiTranslationReviewAccept::accept( $row, $reviewer, array( 'body' => array( 0 => 'Kaputt <7>x</7>' ) ) );
        $this->assertFalse( $result['ok'] );
        $this->assertSame( 'markup', $result['reason'] );
        $this->assertSame( $before, $this->versionCount( $object ), 'no version was made' );
        $this->assertNotNull( $this->version( $object, $draft ) );
        $this->assertSame( 'review', $this->freshRow( $row )->attribute( 'state' ) );
        $this->assertSame( 0, (int) $this->freshRow( $row )->attribute( 'result_version' ), 'the claim is released' );
    }

    public function testReviewerIsNotTheCreator(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery other' );
        $admin = eZUser::fetchByName( 'admin' );
        $this->assertSame( (int) $admin->attribute( 'contentobject_id' ), (int) $this->version( $object, $draft )->attribute( 'creator_id' ) );
        $reviewer = $this->translator( self::TARGET );
        $result = expAiTranslationReviewAccept::accept( $row, $reviewer );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] );
        $this->assertSame( 'published', $result['status'] );
        $published = $this->version( $object, (int) $result['result_version'] );
        $this->assertSame( (int) $reviewer->attribute( 'contentobject_id' ), (int) $published->attribute( 'creator_id' ) );
        $fresh = $this->freshRow( $row );
        $this->assertSame( 'accepted', $fresh->attribute( 'state' ) );
        $this->assertSame( (int) $reviewer->attribute( 'contentobject_id' ), (int) $fresh->attribute( 'reviewer_id' ) );
        $this->assertSame( (int) $admin->attribute( 'contentobject_id' ), (int) eZUser::currentUserID(), 'the current user is restored' );
    }

    public function testWrongLanguageIsRefused(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery wrong' );
        $reviewer = $this->translator( 'eng-US' );
        $before = $this->versionCount( $object );
        $result = expAiTranslationReviewAccept::accept( $row, $reviewer );
        $this->assertFalse( $result['ok'] );
        $this->assertSame( 'edit', $result['reason'] );
        $this->assertSame( $before, $this->versionCount( $object ) );
        $this->assertNotNull( $this->version( $object, $draft ) );
        $fresh = $this->freshRow( $row );
        $this->assertSame( 'review', $fresh->attribute( 'state' ) );
        $this->assertSame( 0, (int) $fresh->attribute( 'reviewer_id' ) );
    }

    public function testWithoutTheReviewPolicyNothingChanges(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery policy' );
        $reviewer = $this->translator( self::TARGET, false );
        $before = $this->versionCount( $object );
        foreach ( array( 'accept' => expAiTranslationReviewAccept::accept( $row, $reviewer ),
                         'acceptParts' => expAiTranslationReviewAccept::acceptParts( $row, $reviewer, array( 'title' => true ) ) ) as $action => $result )
        {
            $this->assertFalse( $result['ok'], $action );
            $this->assertSame( 'policy', $result['reason'], $action );
        }
        $this->assertSame( $before, $this->versionCount( $object ), 'no version was made' );
        $this->assertNotNull( $this->version( $object, $draft ) );
        $fresh = $this->freshRow( $row );
        $this->assertSame( 'review', $fresh->attribute( 'state' ) );
        $this->assertSame( 0, (int) $fresh->attribute( 'reviewer_id' ) );
        $this->assertSame( 0, (int) $fresh->attribute( 'result_version' ), 'the claim is released' );
    }

    public function testDecidedOrHeldRowsAreRefused(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery state' );
        $admin = eZUser::fetchByName( 'admin' );
        $version = $this->version( $object, $draft );
        $version->setAttribute( 'status', eZContentObjectVersion::STATUS_PENDING );
        $version->store();
        $result = expAiTranslationReviewAccept::accept( $row, $admin );
        $this->assertFalse( $result['ok'] );
        $this->assertSame( 'in_workflow', $result['reason'] );

        $row->decide( 'reject', array( 'reason' => 'test' ) );
        $result = expAiTranslationReviewAccept::accept( $row, $admin );
        $this->assertFalse( $result['ok'] );
        $this->assertSame( 'state', $result['reason'] );
    }

    public function testReviewDataOfARealDraft(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery view' );
        $data = expAiTranslationReviewView::forRow( $row );
        $this->assertFalse( $data['source_changed']['changed'] );
        $body = $data['attributes']['body'];
        $this->assertFalse( $body['fallback'] );
        $this->assertSame( 2, $body['changed'] );
        $this->assertSame( 'We close at noon.', $body['pairs'][1]['source'] );
        $this->assertSame( 'DE: We close at noon.', $body['pairs'][1]['draft'] );
        $this->assertSame( 'XA bakery view', $data['attributes']['title']['pairs'][0]['source'] );
        $this->assertTrue( $data['attributes']['title']['pairs'][0]['changed'] );
    }

    public function testAStaleClaimIsTakenOver(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery stale claim' );
        $id = (int) $row->attribute( 'id' );
        // a run that died holds the row
        $dead = expAiTranslationReview::claim( $id );
        $this->assertGreaterThan( 0, $dead );
        eZDB::instance()->query( 'UPDATE expai_translation_review SET modified = ' . ( time() - expAiTranslationReview::CLAIM_TTL - 1 ) . " WHERE id = $id" );

        $result = expAiTranslationReviewAccept::accept( $row, eZUser::fetchByName( 'admin' ) );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] . ' ' . $result['message'] );
        $this->assertSame( 'accepted', $this->freshRow( $row )->attribute( 'state' ) );
        $this->assertFalse( expAiTranslationReview::bindClaim( $id, $dead, 99, 14 ), 'the dead run cannot store its version any more' );
        $this->assertSame( (int) $result['result_version'], (int) $this->freshRow( $row )->attribute( 'result_version' ) );
    }

    public function testARunWhoseClaimWasTakenOverDoesNotOverwriteIt(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery claim lost' );
        $id = (int) $row->attribute( 'id' );
        $slow = expAiTranslationReview::claim( $id );
        eZDB::instance()->query( 'UPDATE expai_translation_review SET modified = ' . ( time() - expAiTranslationReview::CLAIM_TTL - 1 ) . " WHERE id = $id" );
        $other = expAiTranslationReview::claim( $id );
        $this->assertGreaterThan( 0, $other, 'the stale claim is taken over' );
        $this->assertNotSame( $slow, $other );

        $this->assertFalse( expAiTranslationReview::bindClaim( $id, $slow, $draft + 1, 14 ) );
        $this->assertSame( -$other, (int) $this->freshRow( $row )->attribute( 'result_version' ), 'the other run keeps its claim' );
        $this->assertTrue( expAiTranslationReview::bindClaim( $id, $other, $draft + 1, 14 ) );
        $this->assertSame( $draft + 1, (int) $this->freshRow( $row )->attribute( 'result_version' ) );
        $this->assertSame( 14, (int) $this->freshRow( $row )->attribute( 'reviewer_id' ) );
    }

    public function testUndoRemovesADraftCopyAndResetsTheRow(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery undo draft' );
        list( $copyNo, $row ) = $this->boundCopy( $object, $draft, $row );

        ( new expAiTranslationReviewAcceptProbe() )->undoFor( $row, (int) $object->attribute( 'id' ), $copyNo );

        $this->assertNull( $this->version( $object, $copyNo ), 'the copy is removed' );
        $fresh = $this->freshRow( $row );
        $this->assertSame( 'review', $fresh->attribute( 'state' ) );
        $this->assertSame( 0, (int) $fresh->attribute( 'result_version' ) );
        $this->assertSame( 0, (int) $fresh->attribute( 'reviewer_id' ) );
        $this->assertNotNull( $this->version( $object, $draft ), 'the machine draft stays' );
    }

    public function testUndoKeepsTheLinkToACopyAWorkflowHolds(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery undo pending' );
        list( $copyNo, $row ) = $this->boundCopy( $object, $draft, $row );
        $copy = $this->version( $object, $copyNo );
        $copy->setAttribute( 'status', eZContentObjectVersion::STATUS_PENDING );
        $copy->store();

        ( new expAiTranslationReviewAcceptProbe() )->undoFor( $row, (int) $object->attribute( 'id' ), $copyNo );

        $fresh = $this->freshRow( $row );
        $this->assertSame( $copyNo, (int) $fresh->attribute( 'result_version' ), 'the row stays bound to the waiting copy' );
        $this->assertTrue( $fresh->parts()['held'] );
        $this->assertNotNull( $this->version( $object, $copyNo ) );
    }

    public function testUndoReadsTheStatusAgainWhenTheRemovalFails(): void
    {
        list( $object, $draft, $row ) = $this->machineDraft( 'XA bakery undo fails' );
        list( $copyNo, $row ) = $this->boundCopy( $object, $draft, $row );
        $objectID = (int) $object->attribute( 'id' );

        // the removal fails, and meanwhile the copy went to a workflow: the row keeps the link
        $probe = new expAiTranslationReviewAcceptProbe();
        $probe->failRemoval = function () use ( $objectID, $copyNo )
        {
            $copy = eZContentObjectVersion::fetchVersion( $copyNo, $objectID );
            $copy->setAttribute( 'status', eZContentObjectVersion::STATUS_PENDING );
            $copy->store();
            throw new RuntimeException( 'removal failed' );
        };
        $probe->undoFor( $row, $objectID, $copyNo );
        $this->assertSame( $copyNo, (int) $this->freshRow( $row )->attribute( 'result_version' ) );
        $this->assertTrue( $this->freshRow( $row )->parts()['held'] );

        // the removal fails and the copy is still a draft: the row goes back to review
        list( $object2, $draft2, $row2 ) = $this->machineDraft( 'XA bakery undo fails draft' );
        list( $copy2, $row2 ) = $this->boundCopy( $object2, $draft2, $row2 );
        $probe = new expAiTranslationReviewAcceptProbe();
        $probe->failRemoval = function () { throw new RuntimeException( 'removal failed' ); };
        $probe->undoFor( $row2, (int) $object2->attribute( 'id' ), $copy2 );
        $this->assertSame( 0, (int) $this->freshRow( $row2 )->attribute( 'result_version' ) );
    }

    /** A copy of the machine draft as admin, bound to the row as an acceptance binds it. @return array( copy number, row ) */
    private function boundCopy( eZContentObject $object, $draft, expAiTranslationReview $row )
    {
        $copy = $object->createNewVersion( $draft, false );
        $copyNo = (int) $copy->attribute( 'version' );
        $token = expAiTranslationReview::claim( (int) $row->attribute( 'id' ) );
        $this->assertTrue( expAiTranslationReview::bindClaim( (int) $row->attribute( 'id' ), $token, $copyNo, 14 ) );
        return array( $copyNo, $this->freshRow( $row ) );
    }

    /**
     * What the workflow cronjob does for the processes deferred to it, with the listeners a cronjob part gets from
     * site.ini [RunnableSettings] Listeners[] (the publish listener that settles the review row is one of them; the
     * test run starts with no listeners at all).
     */
    private function runDeferredWorkflows()
    {
        $attached = array();
        foreach ( \Exponential\Runnable\Runnable::settingsListeners() as $listener )
            $attached[] = array( $listener[0], ezpEvent::getInstance()->attach( $listener[0], $listener[1] ) );
        try
        {
            $this->runDeferredWorkflowProcesses();
        }
        finally
        {
            foreach ( $attached as $listener )
                ezpEvent::getInstance()->detach( $listener[0], $listener[1] );
        }
    }

    private function runDeferredWorkflowProcesses()
    {
        foreach ( eZWorkflowProcess::fetchForStatus( eZWorkflow::STATUS_DEFERRED_TO_CRON ) as $process )
        {
            $workflow = eZWorkflow::fetch( $process->attribute( 'workflow_id' ) );
            $event = $process->attribute( 'event_id' ) != 0 ? eZWorkflowEvent::fetch( $process->attribute( 'event_id' ) ) : null;
            $log = null;
            $process->run( $workflow, $event, $log );
            if ( $process->attribute( 'status' ) != eZWorkflow::STATUS_DONE )
            {
                $process->store();
                continue;
            }
            $body = eZOperationMemento::fetchChild( $process->attribute( 'memento_key' ) );
            $this->assertNotNull( $body, 'the publish operation left its memento' );
            $data = $body->data();
            $data['main_memento'] = $body->attribute( 'main_memento' );
            $data['skip_trigger'] = true;
            $data['memento_key'] = $process->attribute( 'memento_key' );
            $body->remove();
            eZOperationHandler::execute( $data['module_name'], $data['operation_name'], isset( $data['parameters'] ) ? $data['parameters'] : array(), $data );
            $process->removeThis();
        }
    }
}

/** Exposes undo() and lets a test make the removal of the copy fail. */
class expAiTranslationReviewAcceptProbe extends expAiTranslationReviewAccept
{
    /** @var callable|null */
    public $failRemoval;

    public function undoFor( expAiTranslationReview $row, $objectID, $newNo )
    {
        $this->undo( $row, $objectID, $newNo );
    }

    protected function removeCopy( $objectID, $newNo )
    {
        if ( $this->failRemoval )
            ( $this->failRemoval )();
        parent::removeCopy( $objectID, $newNo );
    }
}
