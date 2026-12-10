<?php
/**
 * The throwaway database of the expai database tests: it has the expai tables, and a row written in it is read back.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expAiDatabaseTestCase.php';

use PHPUnit\Framework\Attributes\Group;

#[Group( 'database' )]
class expAiTranslationReviewHarnessTest extends expAiDatabaseTestCase
{
    public function testTheThrowawayDatabaseHasTheExpaiTables(): void
    {
        $db = eZDB::instance();
        $this->assertSame( array(), expAiSchema::missingTables( $db ) );
        $this->assertMatchesRegularExpression( '/(^|_)test(_|$)/', (string) $db->DB, 'a throwaway database' );
    }

    public function testADraftLogRowRoundTrips(): void
    {
        $log = expAiDraftLog::record( array( 'contentobject_id' => 4242, 'version' => 3, 'user_id' => 14, 'action' => 'update', 'source' => 'queue' ) );
        $this->assertGreaterThan( 0, (int) $log->attribute( 'id' ) );
        $found = expAiDraftLog::fetchByVersion( 4242, 3 );
        $this->assertInstanceOf( expAiDraftLog::class, $found );
        $this->assertSame( (int) $log->attribute( 'id' ), (int) $found->attribute( 'id' ) );
        $this->assertNull( expAiDraftLog::fetchByVersion( 4242, 4 ) );
    }
}
