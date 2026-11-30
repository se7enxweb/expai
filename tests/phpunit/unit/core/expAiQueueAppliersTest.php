<?php
/**
 * The appliers of queued requests ([QueueSettings] Appliers[] in expai.ini): other extensions register theirs in their
 * own expai.ini.append.php. A list reset in expai's shipped file would drop every applier read before it, that is the
 * one of any extension activated after expai. Reads files and needs no database.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

class expAiQueueAppliersTest extends PHPUnit\Framework\TestCase
{
    private $files = array();

    private static function shipped()
    {
        return dirname( __DIR__, 4 ) . '/settings/expai.ini.append.php';
    }

    protected function tearDown(): void
    {
        foreach ( $this->files as $file )
            @unlink( $file );
        $this->files = array();
    }

    public function testTheShippedSettingsDoNotResetTheAppliers(): void
    {
        $this->assertDoesNotMatchRegularExpression( '/^\s*Appliers\[\]\s*$/m', (string) file_get_contents( self::shipped() ) );
    }

    public function testAnApplierOfAnotherExtensionSurvivesTheShippedSettings(): void
    {
        // the settings of an extension activated after expai are read first, expai's shipped file on top of them
        $other = tempnam( sys_get_temp_dir(), 'expai-appliers-' );
        $this->files[] = $other;
        file_put_contents( $other, "[QueueSettings]\nAppliers[other_extension]=otherExtensionApplier\n" );

        $ini = eZINI::fetchFromFile( 'extension/expai/settings/expai.ini.append.php' );
        $ini->parse( array( $other, self::shipped() ), 'expai.ini' );
        $appliers = $ini->variable( 'QueueSettings', 'Appliers' );
        $this->assertSame( 'otherExtensionApplier', $appliers['other_extension'] ?? null );
        $this->assertSame( 'expAiChainApplier', $appliers['chain'] ?? null, 'expai\'s own appliers are still there' );
    }
}
