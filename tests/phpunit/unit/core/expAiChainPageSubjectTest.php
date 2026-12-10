<?php
/**
 * The definition of a chain whose subject is an accepted page plan (Subject=page_plan): it has no generate step and
 * cannot revise, a chain of a class keeps its definition, and the chain landing_page of the shipped settings is valid
 * and costs at most 3.00 a run. No database.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expaicoretestcase.php';

class expAiChainPageSubjectTest extends expAiCoreTestCase
{
    private static function steps(): array
    {
        return array(
            'review' => array( 'Type' => 'review', 'Model' => 'm.a', 'PromptText' => 'Review.', 'PassCriteria' => array( 'score>=80' ), 'OnFail' => 'escalate' ),
            'seo' => array( 'Type' => 'transform', 'Model' => 'm.a', 'PromptText' => 'SEO.' ),
            'checkpoint' => array( 'Type' => 'human' ),
        );
    }

    private static function group( array $more = array() ): array
    {
        return $more + array( 'Label' => 'Page', 'Subject' => 'page_plan', 'Steps' => array( 'review', 'seo', 'checkpoint' ), 'MaxCostPerRun' => '3.00' );
    }

    public function testAPagePlanChainNeedsNeitherClassNorFields(): void
    {
        $chain = expAiChain::fromArrays( 'p', self::group(), self::steps() );
        $this->assertSame( 'page_plan', $chain->subject() );
        $this->assertSame( 3000000, $chain->maxCostMicros() );
        $this->assertSame( 'page_plan', $chain->toArray()['subject'] );
    }

    public function testAChainOfAClassKeepsItsDefinition(): void
    {
        $chain = expAiChain::fromArrays( 'a', array( 'Label' => 'A', 'Fields' => array( 'title' ), 'Steps' => array( 'write' ) ),
                                         array( 'write' => array( 'Type' => 'generate', 'Model' => 'm.a', 'PromptText' => 'Write.' ) ) );
        $this->assertSame( 'class', $chain->subject() );
        $this->assertArrayNotHasKey( 'subject', $chain->toArray() );
    }

    public function testAPagePlanChainRefusesAGenerateStepAndRevising(): void
    {
        $steps = self::steps();
        $steps['review']['OnFail'] = 'revise';
        $steps['review']['ReviseStep'] = 'seo';
        try
        {
            expAiChain::fromArrays( 'p', self::group(), $steps );
            $this->fail( 'revise must be refused' );
        }
        catch ( expAiException $e )
        {
            $this->assertStringContainsString( 'no generate step', $e->detail() );
        }
        $steps = self::steps();
        $steps['write'] = array( 'Type' => 'generate', 'Model' => 'm.a', 'PromptText' => 'Write.' );
        try
        {
            expAiChain::fromArrays( 'p', self::group( array( 'Steps' => array( 'write', 'review' ) ) ), $steps );
            $this->fail( 'a generate step must be refused' );
        }
        catch ( expAiException $e )
        {
            $this->assertStringContainsString( 'no generate step', $e->detail() );
        }
        try
        {
            expAiChain::fromArrays( 'p', self::group( array( 'Subject' => 'nothing' ) ), self::steps() );
            $this->fail( 'an unknown subject must be refused' );
        }
        catch ( expAiException $e )
        {
            $this->assertStringContainsString( 'Subject must be', $e->detail() );
        }
    }

    public function testTheShippedLandingPageChainIsValid(): void
    {
        $ini = eZINI::fetchFromFile( 'extension/expai/settings/expai.ini.append.php' );
        $this->assertContains( 'landing_page', $ini->variable( 'ChainSettings', 'Chains' ) );
        $group = $ini->group( 'Chain_landing_page' );
        $steps = array();
        foreach ( $group['Steps'] as $name )
            $steps[$name] = $ini->group( 'ChainStep_landing_page.' . $name );
        $chain = expAiChain::fromArrays( 'landing_page', $group, $steps );
        $this->assertSame( 'page_plan', $chain->subject() );
        $this->assertSame( array( 'review', 'seo', 'checkpoint', 'translate', 'layout_translate' ), $chain->order() );
        $this->assertSame( 3000000, $chain->maxCostMicros() );
        $this->assertSame( 'human', $chain->step( 'checkpoint' )['type'] );
        $this->assertSame( 'layout_translate', $chain->step( 'layout_translate' )['type'] );
    }

    public function testALayoutTranslateStepNeedsAChainOfAPagePlan(): void
    {
        $steps = array( 'write' => array( 'Type' => 'generate', 'Model' => 'm.a', 'PromptText' => 'Write.' ),
                        'layout' => array( 'Type' => 'layout_translate', 'Languages' => array( 'all' ) ) );
        try
        {
            expAiChain::fromArrays( 'a', array( 'Label' => 'A', 'Fields' => array( 'title' ), 'Steps' => array( 'write', 'layout' ) ), $steps );
            $this->fail( 'a layout_translate step in a chain of a class must be refused' );
        }
        catch ( expAiException $e )
        {
            $this->assertStringContainsString( 'needs a chain of a page plan', $e->detail() );
        }
        $steps = self::steps() + array( 'layout' => array( 'Type' => 'layout_translate' ) );
        $chain = expAiChain::fromArrays( 'p', self::group( array( 'Steps' => array( 'review', 'layout' ) ) ), $steps );
        $this->assertSame( 'layout_translate', $chain->step( 'layout' )['type'] );
    }
}
