<?php
/**
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * The provenance mark of the content edit form: content.ini [EditSettings] AttributeTemplates[] names
 * content/edit/expai_provenance.tpl, which is independent of the field bar. No database.
 *
 * @package expai
 */

require_once __DIR__ . '/expaicoretestcase.php';

class expAiFieldProvenanceTemplateTest extends expAiCoreTestCase
{
    private static function root()
    {
        return dirname( __DIR__, 4 );
    }

    private static function template()
    {
        return file_get_contents( self::root() . '/design/admin/templates/content/edit/expai_provenance.tpl' );
    }

    public function testTheHookNamesTheTemplate(): void
    {
        $ini = file_get_contents( self::root() . '/settings/content.ini.append.php' );
        $this->assertMatchesRegularExpression( '/^AttributeTemplates\[\]=content\/edit\/expai_provenance\.tpl$/m', $ini );
        $this->assertFileExists( self::root() . '/design/admin/templates/content/edit/expai_provenance.tpl' );
    }

    public function testTheFetchFunctionIsRegistered(): void
    {
        $FunctionList = array();
        require self::root() . '/modules/expai/function_definition.php';
        $this->assertSame( 'fetchFieldStates', $FunctionList['field_states']['call_method']['method'] );
        $this->assertTrue( method_exists( 'expAiFunctionCollection', 'fetchFieldStates' ) );
    }

    public function testTheMarkSitsInsideTheAiGuard(): void
    {
        $tpl = self::template();
        $this->assertSame( 1, preg_match( '/\{if\s+eq\(\s*\$exp_ai_states\[\$attribute\.contentclassattribute_id\]\s*,\s*\'ai\'\s*\)\s*\}(.*?)\{\/if\}/s', $tpl, $m ),
                           'the template guards the mark with the state ai' );
        $this->assertStringContainsString( 'exp-ai-provenance-badge', $m[1], 'the badge is inside the guard' );
        $this->assertStringContainsString( 'data-action="checked"', $m[1], 'the button is inside the guard' );
    }

    public function testAnUnknownObjectHasNoStates(): void
    {
        $this->assertSame( array( 'result' => array() ), ( new expAiFunctionCollection() )->fetchFieldStates( 0, 1, 'eng-GB' ) );
    }

    public function testTheTemplateIsPlainMarkup(): void
    {
        $tpl = self::template();
        $this->assertStringNotContainsString( 'style=', $tpl, 'no inline style' );
        $this->assertDoesNotMatchRegularExpression( '/<script/i', $tpl, 'no inline script' );
        $this->assertStringContainsString( 'data-action="checked"', $tpl );
        $this->assertStringContainsString( "fetch( 'expai', 'field_states'", $tpl );
        $this->assertStringContainsString( "'extension/expai/provenance'", $tpl );
    }

    public function testTheTemplateIsIndependentOfTheFieldBar(): void
    {
        $tpl = self::template();
        $this->assertStringNotContainsString( "'function', 'write'", $tpl, 'no expai/write condition' );
        $this->assertStringNotContainsString( 'switched_on', $tpl, 'no master switch condition' );
        $this->assertStringNotContainsString( 'has_access_to', $tpl );
    }

    private static function viewTemplate()
    {
        return file_get_contents( self::root() . '/design/admin/templates/content/view/expai_provenance.tpl' );
    }

    public function testTheFullViewHookNamesTheTemplate(): void
    {
        $ini = file_get_contents( self::root() . '/settings/content.ini.append.php' );
        $this->assertMatchesRegularExpression( '/^\[AdminPreviewSettings\]\R(?:#.*\R)*AttributeTemplates\[\]=content\/view\/expai_provenance\.tpl$/m', $ini );
        $this->assertFileExists( self::root() . '/design/admin/templates/content/view/expai_provenance.tpl' );
    }

    public function testTheFullViewMarkSitsInsideTheAiGuard(): void
    {
        $tpl = self::viewTemplate();
        $this->assertSame( 1, preg_match( '/\{if\s+eq\(\s*\$exp_ai_states\[\$attribute\.contentclassattribute_id\]\s*,\s*\'ai\'\s*\)\s*\}(.*?)\{undef/s', $tpl, $m ) );
        $this->assertStringContainsString( 'exp-ai-provenance-badge', $m[1] );
        $this->assertStringContainsString( 'data-action="checked"', $m[1] );
    }

    public function testTheCheckedButtonOfTheFullViewNeedsEditAccess(): void
    {
        $tpl = self::viewTemplate();
        $this->assertSame( 1, preg_match( '/\{if \$node\.can_edit\} <button[^>]*data-action="checked"[^>]*>.*?<\/button>\{\/if\}/s', $tpl ), 'the button sits inside can_edit' );
        $this->assertSame( 1, preg_match( '/\{if \$node\.can_edit\}\{ezscript_require/', $tpl ), 'the script is loaded only with edit access' );
        $this->assertSame( 1, substr_count( $tpl, 'data-action="checked"' ), 'one button only' );
    }

    public function testTheFullViewTemplateIsPlainMarkup(): void
    {
        $tpl = self::viewTemplate();
        $this->assertStringNotContainsString( 'style=', $tpl );
        $this->assertDoesNotMatchRegularExpression( '/<script/i', $tpl );
        $this->assertStringContainsString( "fetch( 'expai', 'field_states'", $tpl );
        $this->assertStringNotContainsString( "'function', 'write'", $tpl );
        $this->assertStringNotContainsString( 'switched_on', $tpl );
    }
}
