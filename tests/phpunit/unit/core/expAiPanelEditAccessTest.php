<?php
/**
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * The edit-access rule of the Intelligence tab: the tab needs edit or create access, and sections that rewrite the
 * node carry RequiresEdit. No database.
 *
 * @package expai
 */

require_once __DIR__ . '/expaicoretestcase.php';

class expAiPanelEditAccessTest extends expAiCoreTestCase
{
    private static function root()
    {
        return dirname( __DIR__, 4 );
    }

    public function testTabAndHeaderNeedEditOrCreateAccess(): void
    {
        foreach ( array( 'expai_header.tpl', 'expai.tpl' ) as $file )
        {
            $tpl = file_get_contents( self::root() . '/design/admin/templates/tabs/' . $file );
            $this->assertStringContainsString( 'or( $node.can_edit, $node.can_create )', $tpl, $file );
        }
    }

    public function testSectionsAreIncludedOnlyWithEditWhenRequired(): void
    {
        $tpl = file_get_contents( self::root() . '/design/admin/templates/tabs/expai.tpl' );
        $this->assertStringContainsString( "'RequiresEdit', 'expai.ini'", $tpl );
        $this->assertStringContainsString( '{if or( $node.can_edit, $exp_ai_needs_edit|not )}', $tpl );
        $this->assertStringContainsString( 'ezini_hasvariable( $exp_ai_section_group', $tpl );
    }

    public function testCreateOnlyUsersGetTheirOwnIntro(): void
    {
        $tpl = file_get_contents( self::root() . '/design/admin/templates/tabs/expai.tpl' );
        $this->assertStringContainsString( 'You may create content below it but not change it.', $tpl );
        $ts = file_get_contents( self::root() . '/translations/untranslated/translation.ts' );
        $this->assertStringContainsString( 'You may create content below it but not change it.', $ts );
    }

    public function testEverySectionHasRequiresEditWithTheDesignDefaults(): void
    {
        $ini = file_get_contents( self::root() . '/settings/expai.ini.append.php' );
        $expected = array( 'translations' => 'true', 'chains' => 'true', 'drafts' => 'false', 'threads' => 'false', 'conversation' => 'false' );
        preg_match_all( '/^\[PanelSection_(\w+)\]\n(.*?)(?=^\[|\z)/ms', $ini, $m, PREG_SET_ORDER );
        $this->assertCount( count( $expected ), $m );
        foreach ( $m as $section )
        {
            $this->assertArrayHasKey( $section[1], $expected );
            $this->assertMatchesRegularExpression( '/^RequiresEdit=' . $expected[$section[1]] . '$/m', $section[2], $section[1] );
        }
    }
}
