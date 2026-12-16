<?php
/**
 * The landing page section of the Vector system prompt: the rules it carries, the variant without web research and
 * where the assistant adds it. No database, no model.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

use PHPUnit\Framework\TestCase;

class expAiLandingPageSectionTest extends TestCase
{
    public function testTheSectionCarriesTheRules(): void
    {
        $text = expAiPrompts::landingPageSection( true );
        $this->assertStringContainsString( 'propose_plan', $text );
        $this->assertStringContainsString( 'search_content', $text );
        $this->assertStringContainsString( 'web_search', $text );
        $this->assertStringContainsString( 'Never copy web text', $text );
        $this->assertStringContainsString( 'sources[]', $text );
        $this->assertStringContainsString( 'images=true', $text );
        $this->assertStringContainsString( 'image_node', $text );
        $this->assertStringContainsString( 'Never use images from the web', $text );
        $this->assertStringContainsString( 'open_points[]', $text );
        $this->assertStringContainsString( 'write nothing before the editor accepts', $text );
        $this->assertLessThan( strpos( $text, 'web_search' ), strpos( $text, 'search_content' ), 'the site comes before the web' );
    }

    public function testWithoutWebResearchThePlanSaysSo(): void
    {
        $text = expAiPrompts::landingPageSection( false );
        $this->assertStringContainsString( 'Web research is not possible', $text );
        $this->assertStringContainsString( 'no web research was done', $text );
        $this->assertStringNotContainsString( 'web_fetch', $text );
        $this->assertStringContainsString( 'Never use images from the web', $text );
    }

    public function testAddedOnlyForVectorWithLayoutTools(): void
    {
        $vector = array( 'action' => 'vector' );
        $this->assertStringContainsString( 'Landing pages', expAiPrompts::landingPageNote( $vector, array( 'get_layout_options', 'search_content' ) ) );
        $this->assertSame( '', expAiPrompts::landingPageNote( $vector, array( 'search_content', 'web_search' ) ) );
        $this->assertSame( '', expAiPrompts::landingPageNote( array( 'action' => 'panel' ), array( 'get_layout_options' ) ) );
    }

    public function testWebIsOnlyMentionedWhenAWebToolIsOffered(): void
    {
        $vector = array( 'action' => 'vector' );
        $this->assertStringContainsString( 'web_fetch', expAiPrompts::landingPageNote( $vector, array( 'get_layout_options', 'web_fetch' ) ) );
        $this->assertStringContainsString( 'no web research was done', expAiPrompts::landingPageNote( $vector, array( 'get_layout_options' ) ) );
    }
}
