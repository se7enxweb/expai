<?php
/**
 * File containing the expAiChainTreeTranslator class.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * The translation of the objects of a page plan for the translate step of a chain of a page plan: every object of the
 * hidden tree gets a new version in a target language, translated in full from its main language by the translation
 * service of the pair (the plan and the composition of the translation sync, expAiTranslationSync), and published at
 * once while the page node is hidden. Nothing becomes visible: the objects stay below the hidden page node until the
 * page is released.
 *
 * An object that already has the language (a translation of the plan, or one written before a hold) or waits for the
 * approval of a version in it is not sent again, so a held run that continues never pays a written translation twice.
 */
class expAiChainTreeTranslator
{
    /**
     * Whether an object may be translated into a language for a run: the owner of the run needs the edit right on the
     * object in that language, and so does the current user when another editor continues the run in this request
     * (the version is written and published as the current user).
     *
     * @param int $ownerID the user id of the run's owner
     */
    public static function mayEdit( eZContentObject $object, $language, $ownerID )
    {
        if ( (int) $ownerID <= 0 || (int) $object->checkAccess( 'edit', false, false, false, (string) $language, (int) $ownerID ) !== 1 )
            return false;
        if ( (int) eZUser::currentUserID() === (int) $ownerID )
            return true;
        return (int) $object->checkAccess( 'edit', false, false, false, (string) $language ) === 1;
    }

    /**
     * @return string '' when the object needs a translation into the language; else why not: existing (it has the
     *                language), pending (a version in it waits for approval)
     */
    public static function done( eZContentObject $object, $language )
    {
        if ( in_array( (string) $language, array_keys( $object->allLanguages() ), true ) )
            return 'existing';
        return expAiPageTree::pendingVersion( $object, (string) $language ) ? 'pending' : '';
    }

    /**
     * The full translation of an object from its main language: what is sent, the service the pair and the data policy
     * chose (expAiTranslationSync::plan()).
     * @return array the plan
     */
    public static function plan( expAiTranslationSync $sync, eZContentObject $object, $language )
    {
        return $sync->plan( $object, (string) $language, array( 'mode' => 'full', 'source' => (string) $object->attribute( 'initial_language_code' ) ) );
    }

    /**
     * The translation request of a plan for a chain run.
     * @return expAiTranslationRequest
     */
    public static function request( expAiTranslationSync $sync, array $plan, $nodeID, $userID )
    {
        $request = $sync->translationRequest( $plan, 'full' );
        $request->action = 'chain.translate';
        $request->objectIDs = array( (int) $plan['object_id'] );
        $request->nodeID = (int) $nodeID;
        $request->userID = (int) $userID;
        return $request;
    }

    /**
     * Writes a complete translation as a new version of the object in the language and publishes it as the current
     * user (the page stays hidden). A field that could not be written stops the publication: the version is left as
     * a draft for the editor.
     *
     * @param array $log the fields of the draft log rows (thread_id, model, provider, prompt_summary)
     * @return array version, status (published or pending)
     * @throws expAiException when the units do not compose, a field cannot be written, or the publication is refused
     */
    public static function write( expAiTranslationSync $sync, eZContentObject $object, array $plan, expAiTranslationResult $result, $language, array $log )
    {
        $fail = function ( $message, $class )
        {
            throw new expAiException( 'The translation could not be written: %reason', (string) $class, 0, array( '%reason' => (string) $message ) );
        };
        list( $values, $types ) = $sync->composeValues( $plan, $result->units, $fail );
        $written = expAiDiff::writeDraft( $object, (string) $language, $values, $types, array(
            'source' => 'translation', 'model' => (string) $result->engine, 'thread_id' => isset( $log['thread_id'] ) ? (int) $log['thread_id'] : 0,
            'prompt_summary' => isset( $log['prompt_summary'] ) ? (string) $log['prompt_summary'] : '' )
            + ( !empty( $log['provider'] ) ? array( 'provider' => (string) $log['provider'] ) : array() ) );
        if ( $written['errors'] )
            throw new expAiException( 'Fields of object %id could not be written: %errors', 'write', 0, array( '%id' => (int) $object->attribute( 'id' ),
                '%errors' => implode( '; ', array_map( function ( $k, $v ) { return "$k: $v"; }, array_keys( $written['errors'] ), $written['errors'] ) ) ) );
        eZContentObject::clearCache( array( (int) $object->attribute( 'id' ) ) );
        $object = eZContentObject::fetch( (int) $object->attribute( 'id' ) );
        $version = $object->version( (int) $written['version'] );
        $status = ( new expAiPageTree( new expAiContentWriter(), $log ) )->publishVersion( $object, $version, (string) $language );
        // the row of the written draft follows its version
        foreach ( (array) eZPersistentObject::fetchObjectList( expAiDraftLog::definition(), null, array( 'contentobject_id' => (int) $object->attribute( 'id' ),
                      'version' => (int) $written['version'], 'source' => 'translation', 'status' => expAiDraftLog::STATUS_DRAFT ) ) as $row )
            $row->setStatus( $status === 'published' ? expAiDraftLog::STATUS_PUBLISHED : expAiDraftLog::STATUS_PENDING );
        // the translation sync reads this translation as made from the version it was translated from
        expAiTranslationSync::saveState( (int) $object->attribute( 'id' ), (string) $language, array(
            'source' => (string) $plan['source'], 'state' => 'up_to_date', 'decision' => 'full', 'base_version' => (int) $plan['to_version'],
            'to_version' => (int) $plan['to_version'], 'draft_version' => (int) $written['version'], 'draft_source_version' => (int) $plan['to_version'],
            'provider' => isset( $log['provider'] ) ? (string) $log['provider'] : '', 'error' => '', 'job_uuid' => '' ) );
        return array( 'version' => (int) $written['version'], 'status' => $status );
    }
}
