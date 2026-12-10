<?php
/**
 * The step layout_translate without a database: the units of a layout's fields (a parameter is one unit, a list
 * parameter one unit per item), the languages of the step against those of the plan, and the subject that carries
 * the plan's languages. The layout draft, the rows and the status are in the database test of the chain.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expaicoretestcase.php';

class expAiChainLayoutTranslatorTest extends expAiCoreTestCase
{
    public function testTheItemsOfAListAreItsNonEmptyLines(): void
    {
        $this->assertSame( array( 'One', ' Two' ), expAiChainLayoutTranslator::lines( "One\r\n\n Two\r  \n" ) );
        $this->assertSame( array(), expAiChainLayoutTranslator::lines( " \n" ) );
    }

    public function testAFieldWithAUnitBeyondTheLimitIsNamedAndNeverCutForWriting(): void
    {
        $long = str_repeat( 'ä', expAiChainLayoutTranslator::MAX_FIELD_LENGTH + 1 );
        $fields = array(
            array( 'block_id' => 5, 'path' => 'title', 'main' => 'Short', 'list' => false ),
            array( 'block_id' => 6, 'path' => 'body', 'main' => $long, 'list' => false ),
            array( 'block_id' => 7, 'path' => 'items.label', 'main' => "Fine\n" . $long, 'list' => true ),
            array( 'block_id' => 8, 'path' => 'items.text', 'main' => str_repeat( "ok\n", 5000 ), 'list' => true ),
        );
        $this->assertSame( array( '6:body', '7:items.label' ), expAiChainLayoutTranslator::tooLong( $fields ) );
        $this->assertSame( array(), expAiChainLayoutTranslator::tooLong( array() ) );
    }

    public function testAParameterIsOneUnitAndAListOneUnitPerItem(): void
    {
        $fields = array(
            array( 'block_id' => 5, 'path' => 'title', 'main' => 'Welcome', 'list' => false ),
            array( 'block_id' => 6, 'path' => 'items.label', 'main' => "First\nSecond", 'list' => true ),
            array( 'block_id' => 7, 'path' => 'content', 'main' => '<p>Hello</p>', 'list' => false ),
        );
        $registry = new expAiTranslationProviderRegistry( new expAiConfig( eZINI::fetchFromFile( 'extension/expai/settings/expai.ini.append.php' ) ) );
        list( $request, $map ) = expAiChainLayoutTranslator::request( $fields, 'eng-GB', 'fre-FR', 12, 34, 14, $registry );
        $this->assertSame( array( 'eng-GB', 'fre-FR', 'field', array( 12 ), 34, 14 ), array( $request->source, $request->target, $request->purpose, $request->objectIDs, $request->nodeID, $request->userID ) );
        $this->assertSame( array( 'u1' => array( 0, -1 ), 'u2' => array( 1, 0 ), 'u3' => array( 1, 1 ), 'u4' => array( 2, -1 ) ), $map );
        $this->assertSame( array( 'Welcome', 'First', 'Second', '<p>Hello</p>' ), array_column( $request->units, 'text' ) );
        $this->assertSame( array( 'text', 'text', 'text', 'html' ), array_column( $request->units, 'format' ) );
        $this->assertSame( array( 'title', 'items.label', 'items.label', 'content' ), array_column( $request->units, 'field' ) );
    }

    public function testTheLanguagesAreThoseOfThePlanWithoutTheMainLanguage(): void
    {
        $subject = expAiChainPageSubject::fromResult( array( 'state' => 'written', 'page' => array( 'object_id' => 1 ), 'objects' => array() ),
                                                       array( 'layout_id' => 9 ), 0, 'eng-GB', array( 'ger-DE', 'fre-FR', 'ger-DE', '' ) );
        $this->assertSame( array( 'ger-DE', 'fre-FR' ), $subject['languages'] );
        $run = new expAiChainRun( array( 'data' => json_encode( array( 'subject' => $subject ) ) ) );
        $step = array( 'languages' => array( 'ger-DE', 'fre-FR', 'ita-IT', 'eng-GB' ) );
        $this->assertSame( array( 'ger-DE', 'fre-FR' ), expAiChainLayoutTranslator::languages( $run, $step, 'eng-GB' ) );
        $this->assertSame( array( 'fre-FR' ), expAiChainLayoutTranslator::languages( $run, array( 'languages' => array( 'fre-FR', 'ita-IT' ) ), 'ger-DE' ), 'the plan names ger-DE and fre-FR' );
        // a plan that names no language leaves the step's
        $plain = new expAiChainRun( array( 'data' => json_encode( array( 'subject' => array( 'languages' => array() ) ) ) ) );
        $this->assertSame( array( 'ger-DE', 'fre-FR', 'ita-IT' ), expAiChainLayoutTranslator::languages( $plain, $step, 'eng-GB' ) );
    }
}
