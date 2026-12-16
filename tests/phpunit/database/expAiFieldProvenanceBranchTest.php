<?php
/**
 * The mark of a field next to an open draft of another branch, against a throwaway database: a version made from the
 * published one carries the published value and its mark, also while a draft made in between (by the translation sync,
 * or a colleague) carries another value. The newest row below the asked version is not enough: it can belong to that
 * other draft.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expAiDatabaseTestCase.php';

use PHPUnit\Framework\Attributes\Group;

#[Group( 'database' )]
class expAiFieldProvenanceBranchTest extends expAiDatabaseTestCase
{
    const LANGUAGE = 'eng-US';

    protected function setUp(): void
    {
        parent::setUp();
        $admin = eZUser::fetchByName( 'admin' );
        eZUser::setCurrentlyLoggedInUser( $admin, (int) $admin->attribute( 'contentobject_id' ) );
    }

    /** @return array( eZContentObject, title class attribute id ) of an article whose published title is marked ai */
    private function markedArticle( $title )
    {
        $admin = eZUser::fetchByName( 'admin' );
        $object = eZContentFunctions::createAndPublishObject( array( 'parent_node_id' => 2, 'class_identifier' => 'article',
            'creator_id' => (int) $admin->attribute( 'contentobject_id' ), 'language' => self::LANGUAGE,
            'attributes' => array( 'title' => $title ) ), false );
        $this->assertInstanceOf( 'eZContentObject', $object );
        $attribute = $object->fetchDataMap( 1, self::LANGUAGE )['title'];
        $titleID = (int) $attribute->attribute( 'contentclassattribute_id' );
        expAiFieldProvenance::recordWritten( (int) $object->attribute( 'id' ), 1, self::LANGUAGE, $titleID, expAiFieldProvenance::fingerprint( $attribute ) );
        return array( $object, $titleID );
    }

    /** @return int the number of a new draft made from version $from, its title set to $title when given */
    private function draftFrom( eZContentObject $object, $from, $title = null )
    {
        $version = $object->createNewVersion( (int) $from, false );
        $number = (int) $version->attribute( 'version' );
        if ( $title !== null )
        {
            $attribute = $object->fetchDataMap( $number, self::LANGUAGE )['title'];
            $attribute->fromString( $title );
            $attribute->store();
            expAiFieldProvenance::recordWritten( (int) $object->attribute( 'id' ), $number, self::LANGUAGE,
                (int) $attribute->attribute( 'contentclassattribute_id' ), expAiFieldProvenance::fingerprint( $attribute ) );
        }
        return $number;
    }

    public function testADraftOfAnotherBranchDoesNotHideTheMarkOfThePublishedValue(): void
    {
        list( $object, $titleID ) = $this->markedArticle( 'XB published by the assistant' );
        $other = $this->draftFrom( $object, 1, 'XB another machine draft' );
        $mine = $this->draftFrom( eZContentObject::fetch( (int) $object->attribute( 'id' ) ), 1 );
        $this->assertGreaterThan( $other, $mine );
        $object = eZContentObject::fetch( (int) $object->attribute( 'id' ) );

        $this->assertSame( 'ai', expAiFieldProvenance::states( $object, $other, self::LANGUAGE )[$titleID], 'the other draft keeps its own mark' );
        $this->assertSame( 'ai', expAiFieldProvenance::states( $object, $mine, self::LANGUAGE )[$titleID], 'the draft made from the published version' );
    }

    public function testAnArchivedVersionStillCounts(): void
    {
        list( $object, $titleID ) = $this->markedArticle( 'XB archived mark' );
        $next = $this->draftFrom( $object, 1 );
        eZOperationHandler::execute( 'content', 'publish', array( 'object_id' => (int) $object->attribute( 'id' ), 'version' => $next ) );
        $object = eZContentObject::fetch( (int) $object->attribute( 'id' ) );
        $this->assertSame( eZContentObjectVersion::STATUS_ARCHIVED, (int) $object->version( 1 )->attribute( 'status' ) );
        $this->assertSame( 'ai', expAiFieldProvenance::states( $object, $next, self::LANGUAGE )[$titleID], 'the mark of the archived version it came from' );
    }
}
