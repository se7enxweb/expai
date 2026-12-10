<?php
/**
 * expai/translation_review (policy expai/translation_review): the review of a translation draft the assistant wrote
 * (doc/translation-review.md). (translation_review)/<object id>/<version>: for each translatable field the blocks of
 * the source language on the left and of the draft on the right, the changed ones marked. The reviewer edits a block,
 * accepts the draft, accepts some fields or blocks, or rejects it with a reason; the buttons send those decisions
 * through expaitranslation::accept and expaitranslation::reject (expai_review.js), which check the rights again.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/** @var eZModule $Module */
$Module = $Params['Module'];

if ( !expAiServerFunctions::hasPolicy( 'write' ) )
    return $Module->handleError( eZError::KERNEL_ACCESS_DENIED, 'kernel' );

$objectID = (int) $Params['ObjectID'];
$version = (int) $Params['Version'];
$language = isset( $Params['UserParameters']['language'] ) ? (string) $Params['UserParameters']['language'] : '';

$object = expAiObjects::fetch( $objectID );
if ( !$object instanceof eZContentObject || !$object->canRead() )
    return $Module->handleError( eZError::KERNEL_NOT_AVAILABLE, 'kernel' );

$row = expAiTranslationReview::fetchByVersion( $objectID, $version, $language );
$data = array();
$reason = '';
$inWorkflow = false;
if ( $row instanceof expAiTranslationReview )
{
    $language = (string) $row->attribute( 'language_code' );
    $reason = expAiPolicy::canReview( $object, $language );
    $draft = $object->version( $version );
    $inWorkflow = $draft instanceof eZContentObjectVersion && (int) $draft->attribute( 'status' ) === eZContentObjectVersion::STATUS_PENDING;
    // read on the object is not enough for the content of an unpublished draft
    $data = expAiPolicy::canReadDraft( $object, $version, $language ) ? expAiTranslationReviewView::forRow( $row ) : array();
}

$languages = eZContentLanguage::fetchByLocale( $language );
$tpl = eZTemplate::factory();
$tpl->setVariable( 'object', $object );
$tpl->setVariable( 'version', $version );
$tpl->setVariable( 'language', $language );
$tpl->setVariable( 'language_name', $languages instanceof eZContentLanguage ? $languages->attribute( 'name' ) : $language );
$tpl->setVariable( 'row', $row instanceof expAiTranslationReview ? $row : false );
$tpl->setVariable( 'attributes', isset( $data['attributes'] ) ? $data['attributes'] : array() );
$tpl->setVariable( 'source_changed', isset( $data['source_changed'] ) ? $data['source_changed'] : array( 'changed' => false, 'from' => 0, 'to' => 0 ) );
// "": the user may decide it; else the first missing right (expAiPolicy::canReview())
$tpl->setVariable( 'denied', $reason );
$tpl->setVariable( 'in_workflow', $inWorkflow );
$tpl->setVariable( 'can_decide', $row instanceof expAiTranslationReview && $row->attribute( 'state' ) === expAiTranslationReview::STATE_REVIEW && $reason === '' && !$inWorkflow );
$tpl->setVariable( 'reviewer_name', '' );
if ( $row instanceof expAiTranslationReview && (int) $row->attribute( 'reviewer_id' ) )
{
    $reviewer = eZContentObject::fetch( (int) $row->attribute( 'reviewer_id' ) );
    $tpl->setVariable( 'reviewer_name', $reviewer instanceof eZContentObject ? (string) $reviewer->attribute( 'name' ) : '' );
}

$Result = array();
$Result['content'] = $tpl->fetch( 'design:expai/translation_review.tpl' );
$Result['path'] = array( array( 'url' => 'expai/dashboard', 'text' => ezpI18n::tr( 'extension/expai/translation_review', 'Exponential Intelligence' ) ),
                         array( 'url' => false, 'text' => ezpI18n::tr( 'extension/expai/translation_review', 'Review of a translation' ) ) );
