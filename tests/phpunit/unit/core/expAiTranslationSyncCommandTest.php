<?php
/**
 * bin/php/translation-sync.php --accept, --reject and --reason=: the combinations of options the command refuses, the
 * declaration of the options (one colon per value option, as the long options of eZScript need), and the help text.
 * No database.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expaicoretestcase.php';

class expAiTranslationSyncCommandTest extends expAiCoreTestCase
{
    private static function script(): string
    {
        return (string) file_get_contents( EXPAI_TEST_CHECKOUT . '/bin/php/translation-sync.php' );
    }

    public function testActionIsTheOneThatIsGiven(): void
    {
        $this->assertSame( '', expAiTranslationReviewCommand::action( array( 'accept' => false, 'reject' => false ) ) );
        $this->assertSame( 'accept', expAiTranslationReviewCommand::action( array( 'accept' => true, 'reject' => false ) ) );
        $this->assertSame( 'reject', expAiTranslationReviewCommand::action( array( 'reject' => true ) ) );
    }

    public function testNoReviewOptionIsNoProblem(): void
    {
        $this->assertSame( '', expAiTranslationReviewCommand::problem( array( 'approve' => true, 'languages' => 'ger-DE' ), false ) );
        $this->assertSame( '', expAiTranslationReviewCommand::problem( array(), false ) );
    }

    public function testAcceptAndRejectNeedLanguagesAndAUser(): void
    {
        foreach ( array( 'accept', 'reject' ) as $action )
        {
            $this->assertSame( '', expAiTranslationReviewCommand::problem( array( $action => true, 'languages' => 'ger-DE' ), true ) );
            $this->assertSame( "--languages is required with --$action", expAiTranslationReviewCommand::problem( array( $action => true ), true ) );
            $this->assertSame( "--login is required with --$action", expAiTranslationReviewCommand::problem( array( $action => true, 'languages' => 'ger-DE' ), false ) );
        }
    }

    public function testTheActionsExcludeEachOtherAndTheOtherModes(): void
    {
        $this->assertSame( '--accept and --reject exclude each other',
                           expAiTranslationReviewCommand::problem( array( 'accept' => true, 'reject' => true, 'languages' => 'ger-DE' ), true ) );
        foreach ( array( 'approve', 'skip', 'status', 'diff', 'dry-run', 'mode', 'provider' ) as $other )
            $this->assertSame( "--accept cannot be combined with --$other",
                               expAiTranslationReviewCommand::problem( array( 'accept' => true, 'languages' => 'ger-DE', $other => 'x' ), true ), $other );
    }

    public function testTheReasonBelongsToReject(): void
    {
        $this->assertSame( '', expAiTranslationReviewCommand::problem( array( 'reject' => true, 'languages' => 'ger-DE', 'reason' => 'wrong term' ), true ) );
        $this->assertSame( '--reason belongs to --reject', expAiTranslationReviewCommand::problem( array( 'accept' => true, 'languages' => 'ger-DE', 'reason' => 'x' ), true ) );
        $this->assertSame( '--reason belongs to --reject', expAiTranslationReviewCommand::problem( array( 'reason' => 'x' ), true ) );
        $this->assertSame( '', expAiTranslationReviewCommand::problem( array( 'accept' => true, 'languages' => 'ger-DE', 'reason' => false ), true ), 'an absent value option is false' );
    }

    public function testRefusedCountsTheLanguagesThatWereNotDecided(): void
    {
        $this->assertSame( 2, expAiTranslationReviewCommand::refused( array( 'ger-DE' => array( 'ok' => true ), 'fre-FR' => array( 'ok' => false ), 'esl-ES' => array() ) ), 'a row without ok is refused' );
        $this->assertSame( 0, expAiTranslationReviewCommand::refused( array( 'ger-DE' => array( 'ok' => true ) ) ) );
    }

    public function testValueOptionsHaveOneColon(): void
    {
        $this->assertSame( 1, preg_match( '/getOptions\(\s*\'([^\']*)\'/', self::script(), $m ) );
        $this->assertStringContainsString( '[accept][reject][reason:]', $m[1] );
        $this->assertStringNotContainsString( '::', $m[1], 'one colon per value option' );
    }

    public function testTheHelpListsTheLongOptionsInEqualsForm(): void
    {
        $script = self::script();
        $this->assertMatchesRegularExpression( '/^ \*   --accept\s/m', $script );
        $this->assertMatchesRegularExpression( '/^ \*   --reject\s/m', $script );
        $this->assertMatchesRegularExpression( '/^ \*   --reason=<text>\s/m', $script );
        $this->assertDoesNotMatchRegularExpression( '/--reason <text>/', $script );
    }

    public function testTheScriptRefusesBeforeItDecidesAndExitsNonZeroOnARefusal(): void
    {
        $script = self::script();
        $this->assertLessThan( strpos( $script, 'expAiTranslationReviewCommand::decide' ), strpos( $script, 'expAiTranslationReviewCommand::problem' ) );
        $this->assertStringContainsString( '$unserved || $refused ? 2 : 0', $script );
    }
}
