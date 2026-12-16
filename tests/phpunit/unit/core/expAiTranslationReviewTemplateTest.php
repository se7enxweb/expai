<?php
/**
 * The review page of a translation draft (expai/translation_review): its template, stylesheet and script follow the
 * rules of the admin pages (no inline style or colour, the palette tokens of expai.css, icons of the Bootstrap Icons
 * set of admin4, a phone width), the script and stylesheet it names exist, and every text of the template is in the
 * German catalogue. Reads the files only.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expaicoretestcase.php';

class expAiTranslationReviewTemplateTest extends expAiCoreTestCase
{
    private static function root(): string
    {
        return dirname( __DIR__, 4 );
    }

    private static function read( string $path ): string
    {
        $text = file_get_contents( self::root() . '/' . $path );
        self::assertIsString( $text, $path );
        return $text;
    }

    public function testTheTemplateHasNoInlineStyleOrColour(): void
    {
        $tpl = preg_replace( '/\{\*.*?\*\}/s', '', self::read( 'design/admin/templates/expai/translation_review.tpl' ) );
        $this->assertDoesNotMatchRegularExpression( '/<style\b|\sstyle\s*=/i', $tpl );
        $this->assertDoesNotMatchRegularExpression( '/#[0-9a-f]{3,8}\b(?![\w-])/i', preg_replace( '/&#\d+;|\{\$[^}]*\}/', '', $tpl ), 'no colour literal' );
        $this->assertStringNotContainsString( 'onclick', $tpl, 'no inline handler' );
    }

    public function testTheStylesheetUsesOnlyTokens(): void
    {
        $css = preg_replace( '#/\*.*?\*/#s', '', self::read( 'design/admin/stylesheets/expai_review.css' ) );
        $this->assertDoesNotMatchRegularExpression( '/#[0-9a-fA-F]{3,8}\b|rgba?\(|hsla?\(/', $css, 'no colour literal: the tokens of expai.css' );
        preg_match_all( '/var\(--([a-z0-9-]+)/', $css, $used );
        $tokens = self::read( 'design/admin/stylesheets/expai.css' );
        foreach ( array_unique( $used[1] ) as $name )
            $this->assertMatchesRegularExpression( '/--' . preg_quote( $name, '/' ) . '\s*:/', $tokens, "--$name is defined in expai.css" );
        $this->assertMatchesRegularExpression( '/@media \(max-width: 7\d\dpx\)/', $css, 'a phone width' );
        $this->assertDoesNotMatchRegularExpression( '/\b(gray|grey|white|black)\b\s*[;}]/i', $css, 'no named colour' );
    }

    public function testTheIconsAreOfTheBootstrapIconsSetOfAdmin4(): void
    {
        $tpl = self::read( 'design/admin/templates/expai/translation_review.tpl' );
        preg_match_all( '/a4-bi-([a-z0-9-]+)/', $tpl, $icons );
        $this->assertNotEmpty( $icons[1] );
        $admin4 = file_get_contents( dirname( self::root(), 2 ) . '/design/admin4/stylesheets/components.css' );
        if ( $admin4 === false )
            $this->markTestSkipped( 'the admin4 stylesheets are not beside the extension' );
        foreach ( array_unique( $icons[1] ) as $icon )
            $this->assertStringContainsString( '.a4-bi-' . $icon . ' {', $admin4, "a4-bi-$icon exists in admin4" );
        $this->assertDoesNotMatchRegularExpression( '/&#(9\d\d\d|1\d\d\d\d);|&[a-z]+arr;/', $tpl, 'no pictograph characters: icons come from the set' );
    }

    public function testTheTemplateNamesFilesThatExist(): void
    {
        $tpl = self::read( 'design/admin/templates/expai/translation_review.tpl' );
        $this->assertMatchesRegularExpression( "/ezcss_require\( array\( 'expai_review\.css' \) \)/", $tpl );
        $this->assertMatchesRegularExpression( "/ezscript\( array\( 'expai_review\.js' \) \)/", $tpl );
        $this->assertFileExists( self::root() . '/design/admin/stylesheets/expai_review.css' );
        $this->assertFileExists( self::root() . '/design/admin/javascript/expai_review.js' );
        $module = self::read( 'modules/expai/module.php' );
        $this->assertMatchesRegularExpression( "/ViewList\['translation_review'\].*?'functions' => array\( 'translation_review' \)/s", $module );
    }

    public function testTheScriptNeedsNoInlineCodeAndTheServerFunctionsItCalls(): void
    {
        $js = self::read( 'design/admin/javascript/expai_review.js' );
        foreach ( array( "'expaitranslation::'", "'accept'", "'reject'", 'data-exp-ai-rv-act' ) as $needle )
            $this->assertStringContainsString( $needle, $js );
        $tpl = self::read( 'design/admin/templates/expai/translation_review.tpl' );
        foreach ( array( 'accept', 'accept_parts', 'reject' ) as $act )
            $this->assertStringContainsString( 'data-exp-ai-rv-act="' . $act . '"', $tpl );
        $this->assertStringContainsString( 'disabled="disabled"', $tpl, 'the buttons wait for the script' );
    }

    public function testEveryTextOfTheTemplateIsInTheGermanCatalogue(): void
    {
        $tpl = self::read( 'design/admin/templates/expai/translation_review.tpl' );
        $catalogue = new DOMDocument();
        $catalogue->load( self::root() . '/translations/ger-DE/translation.ts' );
        $xpath = new DOMXPath( $catalogue );
        preg_match_all( "/'((?:[^'\\\\]|\\\\.)+)'\|i18n\( '(extension\/expai\/[a-z_]+)'/", $tpl, $m, PREG_SET_ORDER );
        $this->assertGreaterThan( 20, count( $m ) );
        foreach ( $m as $found )
        {
            $source = str_replace( "\\'", "'", $found[1] );
            $query = '//context[name=' . self::quote( $found[2] ) . ']/message[source=' . self::quote( $source ) . ']/translation';
            $this->assertGreaterThan( 0, $xpath->query( $query )->length, $found[2] . ': ' . $source );
        }
    }

    public function testTheSourceChangedNoticeOffersTheCheckOfTheSync(): void
    {
        $tpl = self::read( 'design/admin/templates/expai/translation_review.tpl' );
        $this->assertSame( 1, preg_match( '/\{if \$source_changed\.changed\}(.*?)\{\/if\}\s*\n\s*<p class="exp-ai-act-note/s', $tpl, $block ), 'the source_changed block' );
        $this->assertStringContainsString( 'content/view/full/', $block[1], 'a link to the content, where the Translations section has Check translations' );
        $this->assertStringContainsString( 'Check the translations of this content again', $block[1] );
    }

    public function testTheTranslationsSectionShowsTheReviewBadgeAndButton(): void
    {
        $js = self::read( 'design/admin/javascript/expai_translations.js' );
        foreach ( array( 'row.review', "'expai/translation_review/'", 'review_in_workflow', 'review.can_review', 'exp-ai-tr-review-link' ) as $needle )
            $this->assertStringContainsString( $needle, $js );
        foreach ( array( "review.state === 'review'", 'review.can_review', '!review.in_workflow', '!review.held', 'row.draft_version' ) as $condition )
            $this->assertStringContainsString( $condition, $js, 'the button condition' );
        $tpl = self::read( 'design/admin/templates/expai/panel/translations.tpl' );
        preg_match_all( '/strings\\.(review\\w*)/', $js, $used );
        foreach ( array_unique( $used[1] ) as $key )
            $this->assertStringContainsString( "'" . $key . "'", $tpl, "strings.$key is defined in the template" );
        $catalogue = new DOMDocument();
        $catalogue->load( self::root() . '/translations/ger-DE/translation.ts' );
        $xpath = new DOMXPath( $catalogue );
        foreach ( array( 'review', 'review_open', 'review_in_workflow', 'review_accepted', 'review_rejected' ) as $key )
        {
            $this->assertMatchesRegularExpression( "/'" . $key . "', '([^']+)'\\|i18n\\( 'extension\\/expai\\/translation' \\)/", $tpl, $key );
            preg_match( "/'" . $key . "', '([^']+)'\\|i18n/", $tpl, $m );
            $this->assertGreaterThan( 0, $xpath->query( '//context[name=\'extension/expai/translation\']/message[source=\'' . $m[1] . '\']/translation' )->length, $m[1] );
        }
    }

    private static function quote( string $text ): string
    {
        return strpos( $text, "'" ) === false ? "'" . $text . "'" : 'concat(' . implode( ', "\'", ', array_map( static function ( $p ) { return "'" . $p . "'"; }, explode( "'", $text ) ) ) . ')';
    }
}
