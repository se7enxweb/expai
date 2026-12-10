<?php
/**
 * The web sources noted on a draft log entry (the note of a version written from web pages): stored as a JSON list on
 * the entry, cut to http(s) pages, and given to the label of the version only when there are some.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expaicoretestcase.php';

class expAiDraftLogSourcesTest extends expAiCoreTestCase
{
    public function testTheTableAndTheSchemaHaveTheColumn(): void
    {
        $this->assertArrayHasKey( 'sources', expAiDraftLog::definition()['fields'] );
        $this->assertSame( 'longtext', expAiSchema::definition()['expai_draft_log']['fields']['sources']['type'] );
        $dba = expAiSchema::dbaText();
        $schema = null;
        eval( '?>' . $dba );
        $this->assertArrayHasKey( 'sources', $schema['expai_draft_log']['fields'] );
        $this->assertStringContainsString( "'sources' =>", (string) file_get_contents( __DIR__ . '/../../../../share/db_schema.dba' ) );
    }

    public function testSourceListKeepsHttpPagesOnly(): void
    {
        $json = json_encode( array( array( 'url' => 'https://example.org/a', 'title' => 'A', 'used_for' => 'facts' ),
                                    array( 'url' => 'javascript:alert(1)', 'title' => 'B' ),
                                    array( 'url' => 'ftp://example.org/c', 'title' => 'C' ) ) );
        $log = new expAiDraftLog( array( 'sources' => $json ) );
        $this->assertSame( array( array( 'url' => 'https://example.org/a', 'title' => 'A', 'used_for' => 'facts' ) ), $log->sourceList() );
        $this->assertSame( array(), ( new expAiDraftLog( array() ) )->sourceList() );
        $this->assertSame( array(), ( new expAiDraftLog( array( 'sources' => 'not json' ) ) )->sourceList() );
    }

    public function testRecordKeepsTheSourcesAndTheLabelListsThem(): void
    {
        $this->requireDatabase();
        $folder = $this->folder();
        $object = $folder->object();
        $objectID = (int) $object->attribute( 'id' );
        $versionNo = (int) $object->attribute( 'current_version' );
        $log = expAiDraftLog::record( array( 'contentobject_id' => $objectID, 'version' => $versionNo, 'user_id' => self::TEST_USER, 'action' => 'create',
            'sources' => array( array( 'url' => 'https://example.org/a', 'title' => '<b>A</b>', 'used_for' => 'facts' ),
                                array( 'url' => 'javascript:alert(1)', 'title' => 'B' ) ) ) );
        $this->cleanup( static function () use ( $objectID ) { eZPersistentObject::removeObject( expAiDraftLog::definition(), array( 'contentobject_id' => $objectID ) ); } );
        $stored = expAiDraftLog::fetchByVersion( $objectID, $versionNo );
        $this->assertSame( array( 'https://example.org/a' ), array_column( $stored->sourceList(), 'url' ) );
        $this->assertSame( (int) $log->attribute( 'id' ), (int) $stored->attribute( 'id' ) );
    }

    public function testARowWithoutSourcesStoresNone(): void
    {
        $this->requireDatabase();
        $folder = $this->folder();
        $object = $folder->object();
        $objectID = (int) $object->attribute( 'id' );
        $log = expAiDraftLog::record( array( 'contentobject_id' => $objectID, 'version' => (int) $object->attribute( 'current_version' ),
                                             'user_id' => self::TEST_USER, 'action' => 'create' ) );
        $this->cleanup( static function () use ( $objectID ) { eZPersistentObject::removeObject( expAiDraftLog::definition(), array( 'contentobject_id' => $objectID ) ); } );
        $this->assertSame( '', (string) $log->attribute( 'sources' ) );
        $this->assertSame( array(), $log->sourceList() );
    }

    public function testATableWithoutTheColumnLeavesItOut(): void
    {
        expAiSchema::forgetColumns();
        expAiUsageLog::$columnLister = static function ( $table ) { return array( 'id', 'created' ); };
        $this->cleanup( static function () { expAiUsageLog::$columnLister = null; expAiSchema::forgetColumns(); } );
        $this->assertFalse( expAiDraftLog::sourcesColumn() );
        $this->assertArrayNotHasKey( 'sources', expAiDraftLog::definition()['fields'] );
        $this->assertSame( array(), ( new expAiDraftLog( array( 'sources' => '[{"url":"https://example.org"}]' ) ) )->sourceList() );
    }
}
