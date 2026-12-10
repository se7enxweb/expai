<?php
/**
 * Field-wise acceptance of a translation draft against a throwaway database: some fields or blocks taken into a new
 * version made from the published translation, the rest kept as published; a new translation by whole fields only;
 * blocks taken by index only where they pair with the published translation, a table cell never written alone into
 * a paragraph, a part that drops protected markup refused; held by a workflow; nothing taken or a failed write refused.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expAiDatabaseTestCase.php';

use PHPUnit\Framework\Attributes\Group;

#[Group( 'database' )]
class expAiTranslationReviewFieldwiseTest extends expAiDatabaseTestCase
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

    private static function table( array $cells )
    {
        $tds = '';
        foreach ( $cells as $cell )
            $tds .= '<td><paragraph>' . $cell . '</paragraph></td>';
        return '<paragraph><table border="0" width="100%"><tr>' . $tds . '</tr></table></paragraph>';
    }

    /**
     * An article in eng-US below the root; with $translation (identifier => text, rich text as storage XML) also a
     * published ger-DE translation whose other fields are copies of eng-US.
     */
    private function article( $title, $body, ?array $translation )
    {
        $admin = eZUser::fetchByName( 'admin' );
        $object = eZContentFunctions::createAndPublishObject( array( 'parent_node_id' => 2, 'class_identifier' => 'article',
            'creator_id' => (int) $admin->attribute( 'contentobject_id' ), 'language' => 'eng-US',
            'attributes' => array( 'title' => $title, 'intro' => self::xml( '<paragraph>A small bakery.</paragraph>' ), 'body' => $body ) ), false );
        $this->assertInstanceOf( 'eZContentObject', $object );
        if ( $translation !== null )
        {
            $version = $object->createNewVersionIn( self::TARGET, 'eng-US', false, true, eZContentObjectVersion::STATUS_DRAFT );
            $version->setAttribute( 'creator_id', eZUser::currentUserID() );
            $version->store();
            foreach ( $object->fetchDataMap( (int) $version->attribute( 'version' ), self::TARGET ) as $identifier => $attribute )
            {
                if ( !isset( $translation[$identifier] ) )
                    continue;
                if ( $attribute->attribute( 'data_type_string' ) === 'ezxmltext' )
                    $attribute->setAttribute( 'data_text', $translation[$identifier] );
                else
                    $attribute->fromString( $translation[$identifier] );
                $attribute->store();
            }
            eZOperationHandler::execute( 'content', 'publish', array( 'object_id' => (int) $object->attribute( 'id' ), 'version' => (int) $version->attribute( 'version' ) ) );
        }
        eZContentObject::clearCache( array( (int) $object->attribute( 'id' ) ) );
        return eZContentObject::fetch( (int) $object->attribute( 'id' ) );
    }

    private static function plainBody()
    {
        return self::xml( '<paragraph>Every morning we bake <emphasize>bread</emphasize>.</paragraph><paragraph>We close at noon.</paragraph>' );
    }

    /**
     * The sync writes a full translation as admin: every block becomes "DE: " and its coded text.
     * @return array( eZContentObject, int draft version, expAiTranslationReview )
     */
    private function machineDraft( eZContentObject $object )
    {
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
        $job = new expQueueJob( array( 'uuid' => 'fieldwise-' . bin2hex( random_bytes( 6 ) ) ) );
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

    private function valuesOf( eZContentObject $object, $version )
    {
        return expAiDiff::values( eZContentObject::fetch( (int) $object->attribute( 'id' ) ), (int) $version, self::TARGET );
    }

    /** The refusal changed nothing: no version, the machine draft and the row as they were, the claim released. */
    private function assertUnchanged( eZContentObject $object, $draft, expAiTranslationReview $row, $versionsBefore )
    {
        $this->assertSame( $versionsBefore, $this->versionCount( $object ), 'no version was made' );
        $this->assertNotNull( $this->version( $object, $draft ), 'the machine draft stays' );
        $fresh = $this->freshRow( $row );
        $this->assertSame( 'review', $fresh->attribute( 'state' ) );
        $this->assertSame( 0, (int) $fresh->attribute( 'result_version' ), 'the claim is released' );
    }

    public function testTwoOfThreeFields(): void
    {
        $object = $this->article( 'XF bakery fields', self::plainBody(), array( 'title' => 'Baeckerei' ) );
        $published = (int) $object->attribute( 'current_version' );
        list( $object, $draft, $row ) = $this->machineDraft( $object );
        $reviewer = $this->translator( self::TARGET );

        $result = expAiTranslationReviewAccept::acceptParts( $row, $reviewer, array( 'title' => true, 'intro' => false, 'body' => true ) );

        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] . ' ' . $result['message'] );
        $this->assertSame( 'published', $result['status'] );
        $this->assertSame( 'accept_done', $result['outcome'] );
        $new = (int) $result['result_version'];
        $this->assertGreaterThan( $draft, $new );
        $this->assertSame( eZContentObjectVersion::STATUS_PUBLISHED, (int) $this->version( $object, $new )->attribute( 'status' ) );
        $this->assertSame( (int) $reviewer->attribute( 'contentobject_id' ), (int) $this->version( $object, $new )->attribute( 'creator_id' ) );
        $this->assertNull( $this->version( $object, $draft ), 'the machine draft is removed' );

        $before = $this->valuesOf( $object, $published );
        $values = $this->valuesOf( $object, $new );
        $this->assertSame( 'DE: XF bakery fields', $values['title']['value'], 'the proposed title' );
        $this->assertStringContainsString( 'DE: We close at noon.', $values['body']['value'], 'the proposed body' );
        $this->assertStringContainsString( 'DE: Every morning we bake <emphasize>bread</emphasize>.', $values['body']['value'] );
        $this->assertSame( $before['intro']['value'], $values['intro']['value'], 'the published summary is kept' );
        $this->assertStringNotContainsString( 'DE:', $values['intro']['value'] );

        $fresh = $this->freshRow( $row );
        $this->assertSame( 'accepted', $fresh->attribute( 'state' ) );
        $this->assertSame( $new, (int) $fresh->attribute( 'result_version' ) );
        $this->assertSame( array( 'title', 'body' ), $fresh->parts()['accepted'] );
        $this->assertContains( 'intro', $fresh->parts()['rejected'], 'every translatable field not taken is recorded as rejected' );
        $this->assertNotContains( 'title', $fresh->parts()['rejected'] );
        $log = expAiDraftLog::fetchByVersion( (int) $object->attribute( 'id' ), $new );
        $this->assertSame( 'published', $log->attribute( 'status' ), 'the published version keeps the label' );
        $this->assertSame( 'translation', $log->attribute( 'source' ) );
        $this->assertSame( $new, (int) expAiTranslationSync::state( (int) $object->attribute( 'id' ), self::TARGET )['draft_version'] );
    }

    public function testOneBlockOfAField(): void
    {
        $object = $this->article( 'XF bakery block', self::plainBody(), array( 'title' => 'Baeckerei' ) );
        list( $object, $draft, $row ) = $this->machineDraft( $object );

        $result = expAiTranslationReviewAccept::acceptParts( $row, $this->translator( self::TARGET ), array( 'body' => array( 1 ) ) );

        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] . ' ' . $result['message'] );
        $values = $this->valuesOf( $object, (int) $result['result_version'] );
        $body = $values['body']['value'];
        $this->assertStringContainsString( 'DE: We close at noon.', $body, 'the accepted block' );
        $this->assertStringContainsString( 'Every morning we bake <emphasize>bread</emphasize>.', $body );
        $this->assertStringNotContainsString( 'DE: Every morning', $body, 'the other block stays as published' );
        $this->assertSame( 'Baeckerei', $values['title']['value'], 'a field not named keeps the published text' );
        $parts = $this->freshRow( $row )->parts();
        $this->assertSame( array( 'body:1' ), $parts['accepted'] );
        $this->assertContains( 'body:0', $parts['rejected'] );
        $this->assertContains( 'title', $parts['rejected'] );
    }

    public function testANewTranslationTakesWholeFieldsOnly(): void
    {
        $object = $this->article( 'XF bakery new', self::plainBody(), null );
        $this->assertNotContains( self::TARGET, array_keys( $object->allLanguages() ), 'no published translation' );
        list( $object, $draft, $row ) = $this->machineDraft( $object );
        $reviewer = $this->translator( self::TARGET );

        $before = $this->versionCount( $object );
        $refused = expAiTranslationReviewAccept::acceptParts( $row, $reviewer, array( 'title' => true, 'body' => array( 0 ) ) );
        $this->assertFalse( $refused['ok'] );
        $this->assertSame( 'whole_fields', $refused['reason'] );
        $this->assertUnchanged( $object, $draft, $row, $before );

        $result = expAiTranslationReviewAccept::acceptParts( $row, $reviewer, array( 'title' => true, 'intro' => false, 'body' => true ) );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] . ' ' . $result['message'] );
        $this->assertSame( 'published', $result['status'] );
        $object = eZContentObject::fetch( (int) $object->attribute( 'id' ) );
        $this->assertContains( self::TARGET, array_keys( $object->allLanguages() ), 'the translation is published' );
        $values = $this->valuesOf( $object, (int) $result['result_version'] );
        $this->assertSame( 'DE: XF bakery new', $values['title']['value'] );
        $this->assertStringContainsString( 'DE: We close at noon.', $values['body']['value'] );
        $this->assertStringContainsString( 'A small bakery.', $values['intro']['value'], 'a rejected field of a new translation is the source text' );
        $this->assertStringNotContainsString( 'DE:', $values['intro']['value'] );
        $this->assertSame( 'accepted', $this->freshRow( $row )->attribute( 'state' ) );
    }

    public function testATableCellPartIsRefusedAlone(): void
    {
        $cells = array( 'Fresh bread from the oven every day', 'Soft rolls with seeds and salt', 'Plum cake on every Sunday' );
        $object = $this->article( 'XF bakery table', self::xml( '<paragraph>Our prices this week.</paragraph>' . self::table( $cells ) ),
                                  array( 'body' => self::xml( '<paragraph>Our prices this week.</paragraph>' . self::table( array_slice( $cells, 0, 2 ) ) ) ) );
        list( $object, $draft, $row ) = $this->machineDraft( $object );
        $reviewer = $this->translator( self::TARGET );

        // draft blocks: 0 the paragraph, 1-3 the cells; the published translation has two cells, so the blocks do not pair
        $before = $this->versionCount( $object );
        foreach ( array( array( 3 ), array( 1 ) ) as $blocks )
        {
            $refused = expAiTranslationReviewAccept::acceptParts( $row, $reviewer, array( 'body' => $blocks ) );
            $this->assertFalse( $refused['ok'] );
            $this->assertSame( 'whole_fields', $refused['reason'], $refused['message'] );
            $this->assertUnchanged( $object, $draft, $row, $before );
        }
    }

    public function testACellIsNotWrittenIntoAParagraph(): void
    {
        $cells = array( 'Fresh bread from the oven every day', 'Soft rolls with seeds and salt' );
        $object = $this->article( 'XF bakery cell kind', self::xml( self::table( $cells ) . '<paragraph>Our prices this week.</paragraph>' ),
                                  array( 'body' => self::xml( '<paragraph>Unsere Preise.</paragraph>' . self::table( array( 'Brot', 'Brötchen' ) ) ) ) );
        list( $object, $draft, $row ) = $this->machineDraft( $object );

        // as many blocks as published, but draft block 0 is a cell and published block 0 a paragraph
        $before = $this->versionCount( $object );
        $refused = expAiTranslationReviewAccept::acceptParts( $row, $this->translator( self::TARGET ), array( 'body' => array( 0 ) ) );
        $this->assertFalse( $refused['ok'] );
        $this->assertSame( 'cell', $refused['reason'], $refused['message'] );
        $this->assertUnchanged( $object, $draft, $row, $before );
    }

    public function testAChangedCellIsTakenAlone(): void
    {
        $cells = array( 'Fresh bread from the oven every day', 'Soft rolls with seeds and salt', 'Plum cake on every Sunday' );
        $object = $this->article( 'XF bakery cell', self::xml( self::table( $cells ) ),
                                  array( 'body' => self::xml( self::table( array( 'Brot', 'Brötchen', 'Kuchen' ) ) ) ) );
        list( $object, $draft, $row ) = $this->machineDraft( $object );

        $result = expAiTranslationReviewAccept::acceptParts( $row, $this->translator( self::TARGET ), array( 'body' => array( 1 ) ) );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] . ' ' . $result['message'] );
        $body = $this->valuesOf( $object, (int) $result['result_version'] )['body']['value'];
        $this->assertSame( 3, substr_count( $body, '<td' ) );
        $this->assertStringContainsString( 'Brot', $body );
        $this->assertStringContainsString( 'DE: Soft rolls with seeds and salt', $body );
        $this->assertStringNotContainsString( 'Brötchen', $body, 'the cell is replaced' );
        $this->assertStringContainsString( 'Kuchen', $body );
    }

    public function testABlockWithLittleInCommonReplacesThePublishedBlock(): void
    {
        // the published translation shares almost no words with the draft: the aligner would delete and insert
        $object = $this->article( 'XF bakery unlike', self::plainBody(), array( 'title' => 'Baeckerei',
            'body' => self::xml( '<paragraph>Jeden Morgen backen wir <emphasize>Brot</emphasize>.</paragraph><paragraph>Mittags schliessen wir.</paragraph>' ) ) );
        list( $object, $draft, $row ) = $this->machineDraft( $object );

        $result = expAiTranslationReviewAccept::acceptParts( $row, $this->translator( self::TARGET ), array( 'body' => array( 1 ) ) );

        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] . ' ' . $result['message'] );
        $body = $this->valuesOf( $object, (int) $result['result_version'] )['body']['value'];
        $this->assertStringContainsString( 'DE: We close at noon.', $body, 'the accepted block' );
        $this->assertStringNotContainsString( 'Mittags schliessen wir.', $body, 'the published block it pairs with is replaced, not kept beside it' );
        $this->assertStringContainsString( 'Jeden Morgen backen wir <emphasize>Brot</emphasize>.', $body, 'the other block stays as published' );
        $this->assertSame( 2, substr_count( $body, '<paragraph' ) );
    }

    public function testABlockCountThatDiffersFromThePublishedTakesWholeFields(): void
    {
        // the published translation has a paragraph the source no longer has
        $object = $this->article( 'XF bakery dropped', self::plainBody(), array( 'title' => 'Baeckerei',
            'body' => self::xml( '<paragraph>Jeden Morgen backen wir Brot.</paragraph><paragraph>Sonntags auch Kuchen.</paragraph><paragraph>Mittags schliessen wir.</paragraph>' ) ) );
        list( $object, $draft, $row ) = $this->machineDraft( $object );
        $reviewer = $this->translator( self::TARGET );

        $before = $this->versionCount( $object );
        $refused = expAiTranslationReviewAccept::acceptParts( $row, $reviewer, array( 'body' => array( 0, 1 ) ) );
        $this->assertFalse( $refused['ok'] );
        $this->assertSame( 'whole_fields', $refused['reason'] );
        $this->assertStringContainsString( 'body', $refused['message'] );
        $this->assertUnchanged( $object, $draft, $row, $before );

        $result = expAiTranslationReviewAccept::acceptParts( $row, $reviewer, array( 'body' => true ) );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] . ' ' . $result['message'] );
        $body = $this->valuesOf( $object, (int) $result['result_version'] )['body']['value'];
        $this->assertStringNotContainsString( 'Sonntags', $body, 'the whole field drops the published block' );
        $this->assertSame( 2, substr_count( $body, '<paragraph' ) );
    }

    public function testAPartThatDropsAnAnchorIsRefused(): void
    {
        $object = $this->article( 'XF bakery anchor', self::plainBody(), array( 'title' => 'Baeckerei',
            'body' => self::xml( '<paragraph>Jeden Morgen backen wir Brot.</paragraph><paragraph><anchor name="noon"/>Mittags schliessen wir.</paragraph>' ) ) );
        list( $object, $draft, $row ) = $this->machineDraft( $object );
        $reviewer = $this->translator( self::TARGET );

        $before = $this->versionCount( $object );
        $refused = expAiTranslationReviewAccept::acceptParts( $row, $reviewer, array( 'body' => array( 1 ) ) );
        $this->assertFalse( $refused['ok'] );
        $this->assertSame( 'loses', $refused['reason'], $refused['message'] );
        $this->assertUnchanged( $object, $draft, $row, $before );

        $result = expAiTranslationReviewAccept::acceptParts( $row, $reviewer, array( 'body' => array( 0 ) ) );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] . ' ' . $result['message'] );
        $this->assertStringContainsString( '<anchor name="noon"/>', $this->valuesOf( $object, (int) $result['result_version'] )['body']['value'] );
    }

    public function testAnEmptyPublishedFieldTakesTheWholeFieldOnly(): void
    {
        $object = $this->article( 'XF bakery empty', self::plainBody(), array( 'title' => 'Baeckerei', 'intro' => self::xml( '' ) ) );
        list( $object, $draft, $row ) = $this->machineDraft( $object );
        $reviewer = $this->translator( self::TARGET );

        $before = $this->versionCount( $object );
        $refused = expAiTranslationReviewAccept::acceptParts( $row, $reviewer, array( 'intro' => array( 0 ) ) );
        $this->assertFalse( $refused['ok'] );
        $this->assertSame( 'whole_fields', $refused['reason'] );
        $this->assertUnchanged( $object, $draft, $row, $before );

        $result = expAiTranslationReviewAccept::acceptParts( $row, $reviewer, array( 'intro' => true ) );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] . ' ' . $result['message'] );
        $this->assertStringContainsString( 'DE: A small bakery.', $this->valuesOf( $object, (int) $result['result_version'] )['intro']['value'] );
    }

    public function testAGoneSourceVersionIsNamed(): void
    {
        $object = $this->article( 'XF bakery source gone', self::plainBody(), array( 'title' => 'Baeckerei' ) );
        list( $object, $draft, $row ) = $this->machineDraft( $object );
        $row->setAttribute( 'source_version', 99 );
        $row->store();

        $before = $this->versionCount( $object );
        $refused = expAiTranslationReviewAccept::acceptParts( $row, $this->translator( self::TARGET ), array( 'body' => array( 1 ) ) );
        $this->assertFalse( $refused['ok'] );
        $this->assertSame( 'whole_fields', $refused['reason'] );
        $this->assertStringContainsString( 'source version 99', $refused['message'] );
        $this->assertUnchanged( $object, $draft, $row, $before );
    }

    public function testAWorkflowHoldsAFieldwiseAcceptance(): void
    {
        $object = $this->article( 'XF bakery held', self::plainBody(), array( 'title' => 'Baeckerei' ) );
        list( $object, $draft, $row ) = $this->machineDraft( $object );
        $workflow = $this->approvalWorkflow( (int) eZUser::fetchByName( 'admin' )->attribute( 'contentobject_id' ) );
        try
        {
            $result = expAiTranslationReviewAccept::acceptParts( $row, $this->translator( self::TARGET ), array( 'title' => true ) );
            $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] . ' ' . $result['message'] );
            $this->assertSame( 'pending', $result['status'] );
            $this->assertSame( 'accept_held', $result['outcome'] );
            $new = (int) $result['result_version'];
            $this->assertSame( eZContentObjectVersion::STATUS_PENDING, (int) $this->version( $object, $new )->attribute( 'status' ) );
            $this->assertNull( $this->version( $object, $draft ), 'the machine draft is removed' );
            $held = $this->freshRow( $row );
            $this->assertSame( 'review', $held->attribute( 'state' ) );
            $this->assertSame( $new, (int) $held->attribute( 'result_version' ) );
            $this->assertTrue( $held->parts()['held'] );
            $this->assertSame( array( 'title' ), $held->parts()['accepted'], 'the parts are recorded while the workflow holds the version' );
        }
        finally
        {
            eZTrigger::removeTriggerForWorkflow( (int) $workflow->attribute( 'id' ) );
        }
    }

    public function testTheWholeFieldTakesATableWithANewCell(): void
    {
        $cells = array( 'Fresh bread from the oven every day', 'Soft rolls with seeds and salt', 'Plum cake on every Sunday' );
        $object = $this->article( 'XF bakery table whole', self::xml( self::table( $cells ) ),
                                  array( 'body' => self::xml( self::table( array_slice( $cells, 0, 2 ) ) ) ) );
        list( $object, $draft, $row ) = $this->machineDraft( $object );

        $result = expAiTranslationReviewAccept::acceptParts( $row, $this->translator( self::TARGET ), array( 'body' => true ) );
        $this->assertTrue( $result['ok'], 'refused: ' . $result['reason'] . ' ' . $result['message'] );
        $body = $this->valuesOf( $object, (int) $result['result_version'] )['body']['value'];
        $this->assertSame( 3, substr_count( $body, '<td' ) );
        $this->assertStringContainsString( 'DE: Plum cake on every Sunday', $body );
    }

    public function testNothingTakenOrUnknownPartsAreRefused(): void
    {
        $object = $this->article( 'XF bakery none', self::plainBody(), array( 'title' => 'Baeckerei' ) );
        list( $object, $draft, $row ) = $this->machineDraft( $object );
        $reviewer = $this->translator( self::TARGET );
        $before = $this->versionCount( $object );

        $none = expAiTranslationReviewAccept::acceptParts( $row, $reviewer, array( 'title' => false, 'body' => array() ) );
        $this->assertFalse( $none['ok'] );
        $this->assertSame( 'nothing', $none['reason'] );
        $this->assertUnchanged( $object, $draft, $row, $before );

        $unknown = expAiTranslationReviewAccept::acceptParts( $row, $reviewer, array( 'nofield' => true ) );
        $this->assertSame( 'part_unknown', $unknown['reason'] );
        $block = expAiTranslationReviewAccept::acceptParts( $row, $reviewer, array( 'body' => array( 7 ) ) );
        $this->assertSame( 'part_unknown', $block['reason'] );
        $this->assertUnchanged( $object, $draft, $row, $before );
    }

    public function testAWriteThatFailsIsRefused(): void
    {
        $object = $this->article( 'XF bakery write fails', self::plainBody(), array( 'title' => 'Baeckerei' ) );
        list( $object, $draft, $row ) = $this->machineDraft( $object );
        $before = $this->versionCount( $object );

        // the checks of accept() are passed by; writing as a user who may not edit the language throws
        $this->logIn( $this->translator( 'eng-US' ) );
        $made = ( new expAiTranslationReviewFieldwiseProbe() )->partsFor( $object, $row, array( 'title' => true ) );
        $this->logIn( eZUser::fetchByName( 'admin' ) );

        $this->assertSame( 'write', $made['refused'] );
        $this->assertNotSame( '', $made['message'] );
        $this->assertSame( $before, $this->versionCount( $object ), 'no version was made' );
    }

    public function testWrongLanguageIsRefused(): void
    {
        $object = $this->article( 'XF bakery wrong', self::plainBody(), array( 'title' => 'Baeckerei' ) );
        list( $object, $draft, $row ) = $this->machineDraft( $object );
        $before = $this->versionCount( $object );
        $result = expAiTranslationReviewAccept::acceptParts( $row, $this->translator( 'eng-US' ), array( 'title' => true ) );
        $this->assertFalse( $result['ok'] );
        $this->assertSame( 'edit', $result['reason'] );
        $this->assertUnchanged( $object, $draft, $row, $before );
    }
}

/** Exposes partsVersion(), the step after the checks of acceptParts(). */
class expAiTranslationReviewFieldwiseProbe extends expAiTranslationReviewAccept
{
    public function partsFor( eZContentObject $object, expAiTranslationReview $row, array $parts )
    {
        return $this->partsVersion( $object, $row, $parts );
    }
}
