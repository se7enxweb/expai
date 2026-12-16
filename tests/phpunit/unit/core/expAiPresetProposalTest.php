<?php
/**
 * Copyright CJW Network and Exponential Foundation. All rights reserved.
 *
 * An editor preset ("Suggest a title", "Write a summary", "Improve") proposes a value like a field action does, so it
 * records the proposal (expAiEditForm::proposed()): taken over and stored, the field is marked as written by AI. Without
 * the row the value stayed unmarked. A refusal (empty answer) proposes nothing, and a part of an xrowmetadata field is
 * not the field's whole value, so its proposal could never match the stored text and is not recorded. No database.
 *
 * @package expai
 */

require_once __DIR__ . '/expaicoretestcase.php';

class expAiPresetProposalTest extends expAiCoreTestCase
{
    private static function source()
    {
        return (string) file_get_contents( dirname( __DIR__, 4 ) . '/classes/fieldactions/expaieditpresets.php' );
    }

    public function testAPresetRecordsItsProposalLikeAFieldAction(): void
    {
        $source = self::source();
        $this->assertMatchesRegularExpression( '/\$log = self::mark\( \$object, \$version, \$language, \'field\'/', $source, 'the log row is kept for the proposal' );
        $this->assertMatchesRegularExpression(
            '/if \( \$part === \'\' \)\s*\n\s*self::proposed\( \$object, \$version, \$language, \$log, array\( array\( \'attribute\' => \$attribute, \'value\' => \$result\[\'value\'\] \) \) \);/',
            $source );
        $mark = strpos( $source, '$log = self::mark(' );
        $proposed = strpos( $source, 'self::proposed(' );
        $refused = strpos( $source, 'if ( !$refused )' );
        $this->assertTrue( $refused !== false && $refused < $mark && $mark < $proposed, 'only an answer that is not a refusal, after the log row' );
    }
}
