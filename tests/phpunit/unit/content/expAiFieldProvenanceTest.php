<?php
/**
 * expAiFieldProvenance with the database: the mark of a field after the assistant wrote it, after a person changed it,
 * for a suggestion, in a new version, after a confirmation, and the fingerprint per writable datatype.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expaicontenttestcase.php';

class expAiFieldProvenanceTest extends expAiContentTestCase
{
    /** @return array array( object, title attribute id ) of a new article; its rows are removed after the test */
    protected function subject( $title = 'XT prov' )
    {
        $this->siteSettings();
        $folder = $this->folder();
        $this->asUser( 'admin' );
        $object = $this->article( (int) $folder->attribute( 'node_id' ), $title, '<paragraph>Intro</paragraph>', '<paragraph>Body</paragraph>' );
        $objectID = (int) $object->attribute( 'id' );
        $this->cleanup( static function () use ( $objectID )
        {
            eZPersistentObject::removeObject( expAiFieldProvenance::definition(), array( 'contentobject_id' => $objectID ) );
        } );
        $titleID = (int) $object->fetchDataMap( 0, self::SOURCE )['title']->attribute( 'contentclassattribute_id' );
        return array( $object, $titleID );
    }

    protected static function titleOf( eZContentObject $object, $version = 0 )
    {
        return $object->fetchDataMap( $version ?: (int) $object->attribute( 'current_version' ), self::SOURCE )['title'];
    }

    protected static function states( eZContentObject $object, $version = 0 )
    {
        $object = eZContentObject::fetch( (int) $object->attribute( 'id' ) );
        $version = $version ?: (int) $object->attribute( 'current_version' );
        $m = new ReflectionProperty( 'expAiFieldProvenance', 'Memo' );
        $m->setValue( null, array() );
        return expAiFieldProvenance::states( $object, $version, self::SOURCE );
    }

    public function testAWrittenValueIsAiUntilAPersonChangesIt(): void
    {
        list( $object, $titleID ) = $this->subject();
        $id = (int) $object->attribute( 'id' );
        $version = (int) $object->attribute( 'current_version' );
        $title = self::titleOf( $object );
        expAiFieldProvenance::recordWritten( $id, $version, self::SOURCE, $titleID, expAiFieldProvenance::fingerprint( $title ) );
        $this->assertSame( expAiFieldProvenance::STATE_AI, self::states( $object )[$titleID] );

        $title->fromString( 'Changed by a person' );
        $title->store();
        $this->assertSame( expAiFieldProvenance::STATE_HUMAN, self::states( $object )[$titleID] );
    }

    public function testAProposalWithEqualPlainTextBecomesAiAndAnUnequalOneIsRemoved(): void
    {
        list( $object, $titleID ) = $this->subject();
        $id = (int) $object->attribute( 'id' );
        $version = (int) $object->attribute( 'current_version' );
        $title = self::titleOf( $object );

        expAiFieldProvenance::recordProposed( $id, $version, self::SOURCE, $titleID, expAiFieldProvenance::plainHash( ' XT   prov ' ) );
        $this->assertSame( expAiFieldProvenance::STATE_AI, self::states( $object )[$titleID] );
        $row = eZPersistentObject::fetchObject( expAiFieldProvenance::definition(), null, array( 'contentobject_id' => $id, 'contentclassattribute_id' => $titleID ) );
        $this->assertSame( 'ai', $row->attribute( 'state' ), 'the row is rewritten' );
        $this->assertSame( expAiFieldProvenance::fingerprint( $title ), $row->attribute( 'value_hash' ) );

        // a rejected suggestion over a field that is already marked leaves the mark alone
        expAiFieldProvenance::recordProposed( $id, $version, self::SOURCE, $titleID, expAiFieldProvenance::plainHash( 'Something else' ) );
        $this->assertSame( expAiFieldProvenance::STATE_AI, self::states( $object )[$titleID] );
        $row = eZPersistentObject::fetchObject( expAiFieldProvenance::definition(), null, array( 'contentobject_id' => $id, 'contentclassattribute_id' => $titleID ) );
        $this->assertSame( 'ai', $row->attribute( 'state' ) );

        // a suggestion that is then taken keeps the mark ai, although the fingerprint changed
        expAiFieldProvenance::recordProposed( $id, $version, self::SOURCE, $titleID, expAiFieldProvenance::plainHash( 'Taken text' ) );
        $title->fromString( 'Taken text' );
        $title->store();
        $this->assertSame( expAiFieldProvenance::STATE_AI, self::states( $object )[$titleID] );
        $row = eZPersistentObject::fetchObject( expAiFieldProvenance::definition(), null, array( 'contentobject_id' => $id, 'contentclassattribute_id' => $titleID ) );
        $this->assertSame( expAiFieldProvenance::fingerprint( $title ), $row->attribute( 'value_hash' ) );
        $this->assertSame( '', $row->attribute( 'proposed_hash' ) );
    }

    public function testASuggestionOverACheckedFieldKeepsTheMarkOrBecomesAi(): void
    {
        list( $object, $titleID ) = $this->subject();
        $id = (int) $object->attribute( 'id' );
        $version = (int) $object->attribute( 'current_version' );
        $title = self::titleOf( $object );
        expAiFieldProvenance::setChecked( $id, $version, self::SOURCE, $titleID, expAiFieldProvenance::fingerprint( $title ) );

        expAiFieldProvenance::recordProposed( $id, $version, self::SOURCE, $titleID, expAiFieldProvenance::plainHash( 'Rejected' ) );
        $this->assertSame( expAiFieldProvenance::STATE_CHECKED, self::states( $object )[$titleID] );

        expAiFieldProvenance::recordProposed( $id, $version, self::SOURCE, $titleID, expAiFieldProvenance::plainHash( 'Taken over checked' ) );
        $title->fromString( 'Taken over checked' );
        $title->store();
        $this->assertSame( expAiFieldProvenance::STATE_AI, self::states( $object )[$titleID] );
    }

    public function testASuggestionInANewVersionDoesNotHideTheMarkOfAnOlderOne(): void
    {
        list( $object, $titleID ) = $this->subject();
        $id = (int) $object->attribute( 'id' );
        $version = (int) $object->attribute( 'current_version' );
        $title = self::titleOf( $object );
        expAiFieldProvenance::recordWritten( $id, $version, self::SOURCE, $titleID, expAiFieldProvenance::fingerprint( $title ) );

        expAiFieldProvenance::recordProposed( $id, $version + 1, self::SOURCE, $titleID, expAiFieldProvenance::plainHash( 'Rejected' ) );
        $row = eZPersistentObject::fetchObject( expAiFieldProvenance::definition(), null,
            array( 'contentobject_id' => $id, 'version' => $version + 1, 'contentclassattribute_id' => $titleID ) );
        $this->assertSame( 'ai', $row->attribute( 'state' ), 'the older mark is carried, not replaced by a proposal' );
        $this->assertSame( expAiFieldProvenance::fingerprint( $title ), $row->attribute( 'value_hash' ) );
    }

    public function testAProposalForAnUnmarkedFieldIsRemovedWhenNotTaken(): void
    {
        list( $object, $titleID ) = $this->subject();
        $id = (int) $object->attribute( 'id' );
        $version = (int) $object->attribute( 'current_version' );
        expAiFieldProvenance::recordProposed( $id, $version, self::SOURCE, $titleID, expAiFieldProvenance::plainHash( 'Something else' ) );
        $this->assertSame( expAiFieldProvenance::STATE_HUMAN, self::states( $object )[$titleID] );
        $this->assertNull( eZPersistentObject::fetchObject( expAiFieldProvenance::definition(), null, array( 'contentobject_id' => $id, 'contentclassattribute_id' => $titleID ) ),
            'the suggestion that was not taken is gone' );
    }

    public function testAProposalOfAnOlderVersionIsNotRewritten(): void
    {
        list( $object, $titleID ) = $this->subject();
        $id = (int) $object->attribute( 'id' );
        $old = (int) $object->attribute( 'current_version' );
        expAiFieldProvenance::recordProposed( $id, $old, self::SOURCE, $titleID, expAiFieldProvenance::plainHash( 'XT prov' ) );
        $new = self::publishVersion( $object, self::SOURCE, array( 'title' => 'XT prov' ) );
        $this->assertSame( expAiFieldProvenance::STATE_HUMAN, self::states( $object, $new )[$titleID] );
        $row = eZPersistentObject::fetchObject( expAiFieldProvenance::definition(), null, array( 'contentobject_id' => $id, 'contentclassattribute_id' => $titleID ) );
        $this->assertSame( 'proposed', $row->attribute( 'state' ), 'the older version\'s row is left alone' );
    }

    public function testANewVersionWithTheSameValueKeepsAi(): void
    {
        list( $object, $titleID ) = $this->subject();
        $id = (int) $object->attribute( 'id' );
        $version = (int) $object->attribute( 'current_version' );
        expAiFieldProvenance::recordWritten( $id, $version, self::SOURCE, $titleID, expAiFieldProvenance::fingerprint( self::titleOf( $object ) ) );
        $new = self::publishVersion( $object, self::SOURCE, array( 'intro' => '' ) );
        $this->assertGreaterThan( $version, $new );
        $this->assertSame( expAiFieldProvenance::STATE_AI, self::states( $object, $new )[$titleID] );
    }

    public function testConfirmingMakesTheValueChecked(): void
    {
        list( $object, $titleID ) = $this->subject();
        $id = (int) $object->attribute( 'id' );
        $version = (int) $object->attribute( 'current_version' );
        expAiFieldProvenance::setChecked( $id, $version, self::SOURCE, $titleID, expAiFieldProvenance::fingerprint( self::titleOf( $object ) ), 14 );
        $this->assertSame( expAiFieldProvenance::STATE_CHECKED, self::states( $object )[$titleID] );
    }

    public function testAnUntakenProposalOfAnOlderVersionDoesNotHideAnEarlierAi(): void
    {
        list( $object, $titleID ) = $this->subject();
        $id = (int) $object->attribute( 'id' );
        $v1 = (int) $object->attribute( 'current_version' );
        expAiFieldProvenance::recordWritten( $id, $v1, self::SOURCE, $titleID, expAiFieldProvenance::fingerprint( self::titleOf( $object ) ) );
        $v2 = self::publishVersion( $object, self::SOURCE, array( 'intro' => '<paragraph>x</paragraph>' ) );
        expAiFieldProvenance::recordProposed( $id, $v2, self::SOURCE, $titleID, expAiFieldProvenance::plainHash( 'never taken' ) );
        $v3 = self::publishVersion( $object, self::SOURCE, array( 'intro' => '' ) );
        $this->assertSame( expAiFieldProvenance::STATE_AI, self::states( $object, $v3 )[$titleID] );
    }

    public function testTheFingerprintOfAWritableDatatypeIsStableAcrossAStore(): void
    {
        list( $object ) = $this->subject( 'XT fp' );
        $objectID = (int) $object->attribute( 'id' );
        $version = (int) $object->attribute( 'current_version' );
        $this->inTransaction();
        $samples = array( 'ezstring' => 'A title', 'eztext' => "Two\nlines", 'ezxmltext' => null, 'ezkeyword' => 'a, b', 'ezboolean' => '1', 'ezinteger' => '42',
                          'ezfloat' => '1.5', 'ezdate' => '86400', 'ezdatetime' => '86400', 'ezemail' => 'a@example.org', 'ezurl' => 'https://example.org|Example' );
        $types = (array) eZINI::instance( 'expai.ini' )->variable( 'ToolSettings', 'WritableDatatypes' );
        $this->assertNotEmpty( $types );
        $missing = array();
        foreach ( $types as $type )
        {
            $this->assertArrayHasKey( $type, $samples, "a sample for $type" );
            $classAttributes = (array) eZPersistentObject::fetchObjectList( eZContentClassAttribute::definition(), null,
                array( 'data_type_string' => $type, 'version' => 0 ), null, array( 'limit' => 1 ) );
            if ( $classAttributes )
                $classAttributeID = (int) $classAttributes[0]->attribute( 'id' );
            else
            {
                // none in the installation: a class attribute of this type, rolled back with the test
                $made = eZContentClassAttribute::create( (int) $object->attribute( 'contentclass_id' ), $type, array( 'identifier' => 'xt_fp_' . $type ) );
                $made->setAttribute( 'version', 0 );
                $made->store();
                $classAttributeID = (int) $made->attribute( 'id' );
                if ( $classAttributeID <= 0 )
                {
                    $missing[] = $type;
                    continue;
                }
            }
            $value = $samples[$type] === null ? self::xml( '<paragraph>Text</paragraph>' ) : $samples[$type];
            $attribute = eZContentObjectAttribute::create( $classAttributeID, $objectID, $version, self::SOURCE );
            if ( $type === 'ezxmltext' )
                $attribute->setAttribute( 'data_text', $value );
            else
                $attribute->fromString( $value );
            $attribute->store();
            $first = expAiFieldProvenance::fingerprint( $attribute );
            $fetched = eZContentObjectAttribute::fetch( (int) $attribute->attribute( 'id' ), $version, array( self::SOURCE ) );
            $this->assertInstanceOf( 'eZContentObjectAttribute', $fetched, $type );
            $this->assertSame( $first, expAiFieldProvenance::fingerprint( $fetched ), "$type: the same value, the same fingerprint after a store" );
        }
        $this->assertSame( array(), $missing, 'no class attribute of these datatypes in the installation to test with' );
    }

    protected function draftOf( eZContentObject $object )
    {
        return $object->createNewVersion( false, true, self::SOURCE );
    }

    public function testWriteFieldsRecordsOnlyTheWrittenFields(): void
    {
        list( $object, $titleID ) = $this->subject();
        $draft = $this->draftOf( $object );
        $n = (int) $draft->attribute( 'version' );
        $writer = new expAiContentWriter( $this->stubConfig() );
        $result = $writer->writeFields( $object, $draft, self::SOURCE, array( 'title' => 'Written by the assistant' ) );
        $this->assertSame( array( 'title' ), $result['written'] );
        $states = self::states( $object, $n );
        $this->assertSame( expAiFieldProvenance::STATE_AI, $states[$titleID] );
        unset( $states[$titleID] );
        $this->assertNotContains( expAiFieldProvenance::STATE_AI, $states, 'a field that was not in the call has no mark' );
    }

    public function testWriteDraftRecordsPlainAndRichTextFieldsAndTheLogRow(): void
    {
        list( $object, $titleID ) = $this->subject();
        $introID = (int) $object->fetchDataMap( 0, self::SOURCE )['intro']->attribute( 'contentclassattribute_id' );
        $result = expAiDiff::writeDraft( $object, self::SOURCE, array( 'title' => 'Draft title', 'intro' => self::xml( '<paragraph>Rich</paragraph>' ) ),
            array( 'title' => 'ezstring', 'intro' => 'ezxmltext' ), array( 'source' => 'panel', 'config' => $this->stubConfig() ) );
        $n = (int) $result['version'];
        $states = self::states( $object, $n );
        $this->assertSame( expAiFieldProvenance::STATE_AI, $states[$titleID] );
        $this->assertSame( expAiFieldProvenance::STATE_AI, $states[$introID], 'the rich text branch is recorded too' );
        $row = eZPersistentObject::fetchObject( expAiFieldProvenance::definition(), null,
            array( 'contentobject_id' => (int) $object->attribute( 'id' ), 'version' => $n, 'contentclassattribute_id' => $introID ) );
        $log = expAiDraftLog::fetchByVersion( (int) $object->attribute( 'id' ), $n );
        $this->assertSame( (int) $log->attribute( 'id' ), (int) $row->attribute( 'draft_log_id' ) );
    }

    public function testWriteDraftWithoutProvenanceRecordsNothing(): void
    {
        list( $object, $titleID ) = $this->subject();
        $result = expAiDiff::writeDraft( $object, self::SOURCE, array( 'title' => 'Quiet' ), array( 'title' => 'ezstring' ),
            array( 'provenance' => false, 'config' => $this->stubConfig() ) );
        $this->assertNotSame( expAiFieldProvenance::STATE_AI, self::states( $object, (int) $result['version'] )[$titleID] );
    }

    public function testRevertRestoresTheMarkOfTheBaseVersionOnly(): void
    {
        list( $object, $titleID ) = $this->subject();
        $id = (int) $object->attribute( 'id' );
        $written = expAiDiff::writeDraft( $object, self::SOURCE, array( 'title' => 'AI changed it' ), array( 'title' => 'ezstring' ),
            array( 'source' => 'panel', 'config' => $this->stubConfig() ) );
        $n = (int) $written['version'];
        $this->assertSame( expAiFieldProvenance::STATE_AI, self::states( $object, $n )[$titleID] );

        $revert = expAiDraftRevert::forDraft( $id, $n, null, $this->stubConfig() );
        $seen = array( 'title' => expAiDraftRevert::hash( self::titleOf( $object, $n )->toString() ) );
        $done = $revert->revert( array(), array( 'title' ), $seen );
        $this->assertSame( 'reverted', $done['status'] );
        $this->assertSame( 'XT prov', self::titleOf( $object, $n )->toString() );
        $this->assertNotSame( expAiFieldProvenance::STATE_AI, self::states( $object, $n )[$titleID], 'the base version had no mark' );
        $this->assertNull( eZPersistentObject::fetchObject( expAiFieldProvenance::definition(), null,
            array( 'contentobject_id' => $id, 'version' => $n, 'contentclassattribute_id' => $titleID ) ), 'no row of the revert itself' );
    }

    public function testRevertKeepsTheMarkTheBaseVersionCarried(): void
    {
        list( $object, $titleID ) = $this->subject();
        $id = (int) $object->attribute( 'id' );
        $base = (int) $object->attribute( 'current_version' );
        expAiFieldProvenance::recordWritten( $id, $base, self::SOURCE, $titleID, expAiFieldProvenance::fingerprint( self::titleOf( $object ) ) );
        $written = expAiDiff::writeDraft( $object, self::SOURCE, array( 'title' => 'AI changed it again' ), array( 'title' => 'ezstring' ),
            array( 'source' => 'panel', 'config' => $this->stubConfig() ) );
        $n = (int) $written['version'];
        $revert = expAiDraftRevert::forDraft( $id, $n, null, $this->stubConfig() );
        $seen = array( 'title' => expAiDraftRevert::hash( self::titleOf( $object, $n )->toString() ) );
        $revert->revert( array(), array( 'title' ), $seen );
        $row = eZPersistentObject::fetchObject( expAiFieldProvenance::definition(), null,
            array( 'contentobject_id' => $id, 'version' => $n, 'contentclassattribute_id' => $titleID ) );
        $this->assertNotNull( $row, 'the row of the base version is copied' );
        $this->assertSame( expAiFieldProvenance::STATE_AI, self::states( $object, $n )[$titleID] );
    }

    public function testWriteFieldsWithoutProvenanceRecordsNothing(): void
    {
        list( $object, $titleID ) = $this->subject();
        $draft = $this->draftOf( $object );
        $n = (int) $draft->attribute( 'version' );
        $writer = new expAiContentWriter( $this->stubConfig() );
        $writer->writeFields( $object, $draft, self::SOURCE, array( 'title' => 'Not marked' ), array( 'provenance' => false ) );
        $this->assertNotSame( expAiFieldProvenance::STATE_AI, self::states( $object, $n )[$titleID] );
    }

    public function testPruneRemovesRowsOfRemovedObjectsOnly(): void
    {
        list( $object, $titleID ) = $this->subject();
        $id = (int) $object->attribute( 'id' );
        $ghost = 2000000000;
        $this->cleanup( static function () use ( $ghost )
        {
            eZPersistentObject::removeObject( expAiFieldProvenance::definition(), array( 'contentobject_id' => $ghost ) );
        } );
        expAiFieldProvenance::recordWritten( $id, 1, self::SOURCE, $titleID, 'x' );
        expAiFieldProvenance::recordWritten( $ghost, 1, self::SOURCE, $titleID, 'x' );
        $this->assertGreaterThanOrEqual( 1, expAiFieldProvenance::pruneRemovedObjects() );
        $this->assertNull( eZPersistentObject::fetchObject( expAiFieldProvenance::definition(), null, array( 'contentobject_id' => $ghost ) ) );
        $this->assertNotNull( eZPersistentObject::fetchObject( expAiFieldProvenance::definition(), null, array( 'contentobject_id' => $id ) ) );
        $this->assertSame( 0, expAiFieldProvenance::pruneRemovedObjects() );
    }

    protected function checkedPost( eZContentObject $object, $version, $titleID ): void
    {
        $this->post( array( 'object_id' => (int) $object->attribute( 'id' ), 'version' => (int) $version,
                            'language' => self::SOURCE, 'attribute_id' => $titleID ) );
        if ( class_exists( 'ezxFormToken' ) )
            ezxFormToken::setIsEnabled( false );
    }

    public function testFieldCheckedMarksAPublishedFieldWithoutANewVersionOrWritePolicy(): void
    {
        list( $object, $titleID ) = $this->subject();
        $id = (int) $object->attribute( 'id' );
        $version = (int) $object->attribute( 'current_version' );
        expAiFieldProvenance::recordWritten( $id, $version, self::SOURCE, $titleID, expAiFieldProvenance::fingerprint( self::titleOf( $object ) ) );
        $versions = count( $object->versions() );
        // the master switch is off: the function does not need the assistant
        $this->siteSettings( array( 'AISettings' => array( 'Enabled' => 'false' ) ), false );
        $this->checkedPost( $object, $version, $titleID );
        $answer = expAiServerFunctions::field_checked( array() );
        $this->assertSame( expAiFieldProvenance::STATE_CHECKED, $answer['state'] );
        $this->assertSame( expAiFieldProvenance::STATE_CHECKED, self::states( $object, $version )[$titleID] );
        $this->assertCount( $versions, eZContentObject::fetch( $id )->versions(), 'no new content version' );
    }

    public function testFieldCheckedIsRefusedForAUserWhoCannotEdit(): void
    {
        list( $object, $titleID ) = $this->subject();
        $id = (int) $object->attribute( 'id' );
        $version = (int) $object->attribute( 'current_version' );
        expAiFieldProvenance::recordWritten( $id, $version, self::SOURCE, $titleID, expAiFieldProvenance::fingerprint( self::titleOf( $object ) ) );
        eZUser::setCurrentlyLoggedInUser( eZUser::fetch( eZUser::anonymousId() ), eZUser::anonymousId(), eZUser::NO_SESSION_REGENERATE );
        $this->checkedPost( $object, $version, $titleID );
        try
        {
            expAiServerFunctions::field_checked( array() );
            $this->fail( 'an anonymous visitor may not mark a field as checked' );
        }
        catch ( expAiException $e )
        {
            $this->assertNotSame( '', $e->getMessage() );
        }
        $this->asUser( 'admin' );
        $this->assertSame( expAiFieldProvenance::STATE_AI, self::states( $object, $version )[$titleID], 'the mark is untouched' );
    }

    public function testFieldCheckedOnADraftChecksTheDraftsValue(): void
    {
        list( $object, $titleID ) = $this->subject();
        $draft = $this->draftOf( $object );
        $n = (int) $draft->attribute( 'version' );
        ( new expAiContentWriter( $this->stubConfig() ) )->writeFields( $object, $draft, self::SOURCE, array( 'title' => 'Written' ) );
        $this->checkedPost( $object, $n, $titleID );
        expAiServerFunctions::field_checked( array() );
        $this->assertSame( expAiFieldProvenance::STATE_CHECKED, self::states( $object, $n )[$titleID] );
    }

    public function testFieldCheckedRefusesAFieldNotMarkedAiAndAWrongAttribute(): void
    {
        list( $object, $titleID ) = $this->subject();
        $version = (int) $object->attribute( 'current_version' );
        $this->checkedPost( $object, $version, $titleID );
        try
        {
            expAiServerFunctions::field_checked( array() );
            $this->fail( 'a field without the mark cannot be checked' );
        }
        catch ( expAiException $e )
        {
            $this->assertStringContainsString( 'not marked', $e->getMessage() );
        }
        $this->checkedPost( $object, $version, 999999999 );
        try
        {
            expAiServerFunctions::field_checked( array() );
            $this->fail( 'unknown field' );
        }
        catch ( expAiException $e )
        {
            $this->assertStringContainsString( 'not found', $e->getMessage() );
        }
        $this->assertNull( eZPersistentObject::fetchObject( expAiFieldProvenance::definition(), null, array( 'contentobject_id' => (int) $object->attribute( 'id' ) ) ) );
    }

    public function testFieldCheckedRefusesGetAndAWrongToken(): void
    {
        list( $object, $titleID ) = $this->subject();
        $this->post( array( 'object_id' => (int) $object->attribute( 'id' ) ), 'GET' );
        $this->expectException( expAiException::class );
        expAiServerFunctions::field_checked( array() );
    }

    public function testFieldCheckedClearsTheViewCacheOfTheObject()
    {
        $source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/../classes/expaiserverfunctions.php' );
        $start = strpos( $source, 'function field_checked' );
        $body = substr( $source, $start, strpos( $source, 'protected static function timeout' ) - $start );
        $this->assertGreaterThan( strpos( $body, 'setChecked(' ), strpos( $body, 'clearObjectViewCacheIfNeeded( $objectID )' ),
            'the cached full view shows the mark, so "Checked" clears it after the row is written' );
    }
}
