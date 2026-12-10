<?php
/**
 * Who may review a translation draft (expAiPolicy::canReview()): the policy expai/translation_review, content/read on
 * the object, content/edit and content/publish in the draft's language, each asked for the user given. And the policy
 * function itself in module.php, without a limitation. No database: the users and objects are made in memory.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

require_once __DIR__ . '/expaicoretestcase.php';

class expAiPolicyTestUser extends eZUser
{
    public $testID = 0;
    public $testRegistered = true;
    /** @var string accessWord of expai/translation_review */
    public $testReview = 'yes';

    public function isRegistered()
    {
        return $this->testRegistered;
    }

    public function attribute( $name, $noFunction = false )
    {
        return $name === 'contentobject_id' ? $this->testID : null;
    }

    public function hasAccessTo( $module, $function = false )
    {
        if ( $module === 'expai' && $function === 'translation_review' )
            return array( 'accessWord' => $this->testReview );
        return array( 'accessWord' => 'no' );
    }
}

/** An object that grants content functions per language to the users it lists, and records what it was asked. */
class expAiPolicyTestObject extends eZContentObject
{
    /** @var array function => user id => languages (true: every language) */
    public $grants = array();

    /** @var array[] function, language, user id of each question */
    public $asked = array();

    public function checkAccess( $functionName, $originalClassID = false, $parentClassID = false, $returnAccessList = false, $language = false, $userID = false )
    {
        $this->asked[] = array( $functionName, $language, $userID );
        $languages = isset( $this->grants[$functionName][(int) $userID] ) ? $this->grants[$functionName][(int) $userID] : array();
        return $languages === true || in_array( $language, (array) $languages, true ) ? 1 : 0;
    }

    public function canRead( $originalClassID = false, $parentClassID = false, $returnAccessList = false, $language = false )
    {
        throw new LogicException( 'canRead() checks the current user, not the user asked about' );
    }

    public function canEdit( $originalClassID = false, $parentClassID = false, $returnAccessList = false, $language = false )
    {
        throw new LogicException( 'canEdit() checks the current user, not the user asked about' );
    }
}

class expAiPolicyTest extends expAiCoreTestCase
{
    const LANGUAGE = 'ger-DE';
    const USER = 21;

    private function user( $review = 'yes' )
    {
        $user = new expAiPolicyTestUser( array() );
        $user->testID = self::USER;
        $user->testReview = $review;
        return $user;
    }

    /** @param array $grants function => languages (true: every language) for the test user */
    private function object( array $grants )
    {
        $object = new expAiPolicyTestObject( array() );
        foreach ( $grants as $function => $languages )
            $object->grants[$function][self::USER] = $languages;
        return $object;
    }

    private function fullRights()
    {
        return $this->object( array( 'read' => true, 'edit' => array( self::LANGUAGE ), 'publish' => array( self::LANGUAGE ) ) );
    }

    public function testFullRightsMayReview(): void
    {
        $object = $this->fullRights();
        $this->assertSame( '', expAiPolicy::canReview( $object, self::LANGUAGE, $this->user() ) );
        $this->assertSame( array( array( 'read', false, self::USER ), array( 'edit', self::LANGUAGE, self::USER ), array( 'publish', self::LANGUAGE, self::USER ) ),
                           $object->asked, 'read for the object, edit and publish in the language, all for the user given' );
    }

    public function testAPolicyWithALimitationCountsAsHeld(): void
    {
        $this->assertSame( '', expAiPolicy::canReview( $this->fullRights(), self::LANGUAGE, $this->user( 'limited' ) ) );
    }

    public function testWithoutThePolicyNothingElseIsAsked(): void
    {
        $object = $this->fullRights();
        $this->assertSame( 'policy', expAiPolicy::canReview( $object, self::LANGUAGE, $this->user( 'no' ) ) );
        $this->assertSame( array(), $object->asked );
    }

    public function testAnAnonymousUserIsRefused(): void
    {
        $user = $this->user();
        $user->testRegistered = false;
        $this->assertSame( 'policy', expAiPolicy::canReview( $this->fullRights(), self::LANGUAGE, $user ) );
    }

    public function testThePolicyWithoutContentRightsIsNotEnough(): void
    {
        $this->assertSame( 'read', expAiPolicy::canReview( $this->object( array() ), self::LANGUAGE, $this->user() ) );
    }

    public function testEachMissingContentRightIsNamed(): void
    {
        $this->assertSame( 'read', expAiPolicy::canReview( $this->object( array( 'edit' => true, 'publish' => true ) ), self::LANGUAGE, $this->user() ) );
        $this->assertSame( 'edit', expAiPolicy::canReview( $this->object( array( 'read' => true, 'publish' => true ) ), self::LANGUAGE, $this->user() ) );
        $this->assertSame( 'publish', expAiPolicy::canReview( $this->object( array( 'read' => true, 'edit' => true ) ), self::LANGUAGE, $this->user() ) );
    }

    public function testRightsInAnotherLanguageAreRefused(): void
    {
        $this->assertSame( 'edit', expAiPolicy::canReview( $this->object( array( 'read' => true, 'edit' => array( 'eng-US' ), 'publish' => array( 'eng-US' ) ) ),
                                                           self::LANGUAGE, $this->user() ) );
        $this->assertSame( 'publish', expAiPolicy::canReview( $this->object( array( 'read' => true, 'edit' => array( self::LANGUAGE ), 'publish' => array( 'eng-US' ) ) ),
                                                              self::LANGUAGE, $this->user() ) );
    }

    public function testTheRightsOfAnotherUserDoNotCount(): void
    {
        $object = $this->fullRights();
        $other = $this->user();
        $other->testID = self::USER + 1;
        $this->assertSame( 'read', expAiPolicy::canReview( $object, self::LANGUAGE, $other ) );
    }

    public function testTheModuleDefinesThePolicyWithoutALimitation(): void
    {
        $module = (string) file_get_contents( EXPAI_TEST_CHECKOUT . '/modules/expai/module.php' );
        $this->assertMatchesRegularExpression( "/^\\\$FunctionList\\['translation_review'\\]\\s*=\\s*array\\(\\);\$/m", $module );
        $this->assertMatchesRegularExpression( '/^ \*\s+expai\/translation_review\s/m', $module, 'the header lists the policy' );
    }

    public function testThePermissionsPageDocumentsThePolicy(): void
    {
        $page = (string) file_get_contents( EXPAI_TEST_CHECKOUT . '/doc/permissions.md' );
        $this->assertMatchesRegularExpression( '/^\| `expai\/translation_review` \|.*`content\/edit`.*`content\/publish`/m', $page );
    }

    public function testTheReviewActionsUseThePolicyCheck(): void
    {
        $source = (string) file_get_contents( EXPAI_TEST_CHECKOUT . '/classes/diff/expaitranslationreviewaccept.php' );
        $this->assertStringContainsString( 'return expAiPolicy::canReview( $object, $language, $user );', $source );
        $this->assertSame( 2, substr_count( $source, '$this->mayReview( $object, $language, $user )' ),
                           'runClaimed() (accept and field-wise accept) and rejectClaimed() ask mayReview()' );
    }
}
