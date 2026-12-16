<?php
/**
 * File containing the expAiTranslationSyncServerFunctions class.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * The ezjscore functions of the "Translations" section of the Intelligence tab (ezjscore.ini
 * [ezjscServer_expaitranslation]; the caller needs ezjscore/call with the function list "expai"):
 *
 *   POST <root>/ezjscore/call  ezjscServer_function_arguments=expaitranslation::<function>, ezxform_token, node, ...
 *
 *   status                          the translations of the node's object and their decisions (expai/write)
 *   check, approve, skip            decide again, queue (language, mode), mark as up to date (language)
 *                                   (expai/write and expai/translation_sync)
 *   review, accept, reject          the draft the assistant wrote in a language (language, version): its blocks next to
 *                                   the source, accept it (all of it, with edited blocks, or the parts named) or reject
 *                                   it with a reason (expai/write and expai/translation_review, then the rights of
 *                                   expAiPolicy::canReview())
 *
 * Every function checks POST, the form token, the policies and that the user may read the node; approve and skip
 * also that the user may edit the object in that language. Nothing here is cached.
 */
class expAiTranslationSyncServerFunctions extends ezjscServerFunctions
{
    /** @return string */
    protected static function post( $name, $default = '' )
    {
        return isset( $_POST[$name] ) && is_scalar( $_POST[$name] ) ? (string) $_POST[$name] : $default;
    }

    /**
     * POST, form token, policies, the node.
     * @param bool $act the function changes something (the session stays open for it)
     * @param string|null $policy the policy of expai that is needed besides expai/write; null: translation_sync for
     *                    a function that changes something, none for a read. The review functions work on drafts that
     *                    exist, so they do not need the sync switched on.
     * @return eZContentObject
     */
    protected static function guard( $act, $policy = null )
    {
        if ( !isset( $_SERVER['REQUEST_METHOD'] ) || strtoupper( $_SERVER['REQUEST_METHOD'] ) !== 'POST' )
            throw ( new expAiException( 'Exponential Intelligence only accepts POST requests.' ) )->translated();
        if ( class_exists( 'ezxFormToken' ) && ezxFormToken::isEnabled() )
        {
            $given = self::post( 'ezxform_token', isset( $_SERVER['HTTP_X_CSRF_TOKEN'] ) ? (string) $_SERVER['HTTP_X_CSRF_TOKEN'] : '' );
            if ( $given === '' || !hash_equals( (string) ezxFormToken::getToken(), $given ) )
                throw ( new expAiException( 'The form token is missing or wrong. Please reload the page.' ) )->translated();
        }
        if ( !expAiServerFunctions::hasPolicy( 'write' ) )
            throw ( new expAiException( 'You do not have access to Exponential Intelligence.' ) )->translated();
        if ( $policy === null && $act )
            $policy = 'translation_sync';
        if ( $policy === 'translation_sync' && !expAiServerFunctions::hasPolicy( 'translation_sync' ) )
            throw ( new expAiException( 'You may not start or skip translations.' ) )->translated();
        if ( $policy === 'translation_review' && !expAiServerFunctions::hasPolicy( 'translation_review' ) )
            throw ( new expAiException( 'You may not review translation drafts.' ) )->translated();
        if ( $policy !== 'translation_review' && !( new expAiTranslationSync() )->enabled() )
            throw ( new expAiException( 'The translation sync is switched off.' ) )->translated();
        $node = eZContentObjectTreeNode::fetch( (int) self::post( 'node' ) );
        if ( !$node instanceof eZContentObjectTreeNode || !$node->canRead() )
            throw ( new expAiException( 'Node %id does not exist or you may not read it.', '', 0, array( '%id' => (int) self::post( 'node' ) ) ) )->translated();
        if ( function_exists( 'session_status' ) && session_status() === PHP_SESSION_ACTIVE && !$act )
            session_write_close();
        return $node->attribute( 'object' );
    }

    /** @return string a language code of the object, from POST */
    protected static function language( eZContentObject $object )
    {
        $language = self::post( 'language' );
        if ( !in_array( $language, array_keys( $object->allLanguages() ), true ) )
            throw ( new expAiException( 'The language %language is not a translation of this object.', '', 0, array( '%language' => $language ) ) )->translated();
        return $language;
    }

    /** @return array the status for the browser */
    protected static function result( eZContentObject $object, $message = '' )
    {
        $sync = new expAiTranslationSync();
        $status = $sync->status( $object );
        $rows = array();
        $reviews = self::reviewsOf( $object, $status['languages'] );
        foreach ( $status['languages'] as $code => $row )
        {
            $rows[] = array( 'language' => $code, 'name' => $row['name'], 'state' => (string) $row['state'], 'decision' => (string) $row['decision'],
                             'mode' => isset( $row['mode'] ) ? (string) $row['mode'] : '', 'reason' => isset( $row['reason'] ) ? (string) $row['reason'] : '',
                             'ratio' => isset( $row['change_ratio'] ) ? round( 100 * (float) $row['change_ratio'] ) : null,
                             'blocks' => isset( $row['blocks_changed'] ) ? (int) $row['blocks_changed'] : 0, 'units' => isset( $row['units'] ) ? (int) $row['units'] : 0,
                             'estimate' => (string) $row['estimate'], 'lane' => isset( $row['lane'] ) ? (string) $row['lane'] : '',
                             // the translation service (doc/translation-providers.md): an id, its name, llm or mt, why none can take it
                             'provider' => isset( $row['provider'] ) ? (string) $row['provider'] : '',
                             'provider_label' => isset( $row['provider_label'] ) ? (string) $row['provider_label'] : '',
                             'provider_kind' => isset( $row['provider_kind'] ) ? (string) $row['provider_kind'] : '',
                             'provider_reason' => isset( $row['provider_reason'] ) ? expAiText::cut( (string) $row['provider_reason'], 300 ) : '',
                             'from_version' => isset( $row['from_version'] ) ? (int) $row['from_version'] : 0, 'to_version' => isset( $row['to_version'] ) ? (int) $row['to_version'] : 0,
                             'stale' => (bool) $row['stale'], 'job_uuid' => (string) $row['job_uuid'], 'job_state' => (string) $row['job_state'],
                             'draft_version' => isset( $row['draft_version'] ) && $row['state'] === 'draft' ? (int) $row['draft_version'] : 0,
                             'error' => isset( $row['error'] ) ? expAiText::cut( (string) $row['error'], 300 ) : '',
                             'review_rejected' => isset( $row['review_rejected'] ) ? expAiText::cut( (string) $row['review_rejected'], 255 ) : '',
                             'can_edit' => (bool) $object->canEdit( false, false, false, $code ),
                             // the review of the draft of this language (null: none), see reviewData()
                             'review' => isset( $reviews[$code] ) ? $reviews[$code] : null );
        }
        $queueView = eZUser::currentUser()->hasAccessTo( 'expqueue', 'view' );
        return array( 'object_id' => (int) $object->attribute( 'id' ), 'source' => $status['source'], 'source_name' => $status['source_name'],
                      'current_version' => $status['current_version'], 'languages' => $rows, 'message' => $message,
                      'can_act' => expAiServerFunctions::hasPolicy( 'translation_sync' ),
                      'can_review_policy' => expAiServerFunctions::hasPolicy( 'translation_review' ), 'queue' => expAiQueue::available(),
                      'has_queue_view' => isset( $queueView['accessWord'] ) && $queueView['accessWord'] !== 'no' );
    }

    /**
     * What the Translations section shows of a review row.
     *
     * @param array $extra reviewer (the name), in_workflow (a workflow holds the version: no actions), can_review
     *              (the user may decide it now)
     * @return array state, version, result_version (the version an acceptance made, 0 while none or only claimed),
     *               source_version, reviewer, reason (raw, 255 characters at most: whoever prints it escapes it), held
     *               (an acceptance waits for a workflow), in_workflow, can_review
     */
    public static function reviewData( expAiTranslationReview $row, array $extra = array() )
    {
        $extra += array( 'reviewer' => '', 'in_workflow' => false, 'can_review' => false );
        $reason = (string) $row->attribute( 'reason' );
        return array( 'state' => (string) $row->attribute( 'state' ), 'version' => (int) $row->attribute( 'version' ),
                      'result_version' => max( 0, (int) $row->attribute( 'result_version' ) ), 'source_version' => (int) $row->attribute( 'source_version' ),
                      'reviewer' => (string) $extra['reviewer'], 'reason' => function_exists( 'mb_substr' ) ? mb_substr( $reason, 0, 255 ) : substr( $reason, 0, 255 ),
                      'held' => !empty( $row->parts()['held'] ), 'in_workflow' => (bool) $extra['in_workflow'], 'can_review' => (bool) $extra['can_review'] );
    }

    /** @return array what reviewData() takes as $extra for the row, as the current user sees it */
    protected static function reviewExtra( eZContentObject $object, expAiTranslationReview $row )
    {
        $reviewer = (int) $row->attribute( 'reviewer_id' ) ? eZContentObject::fetch( (int) $row->attribute( 'reviewer_id' ) ) : null;
        $version = $object->version( (int) $row->attribute( 'version' ) );
        return array( 'reviewer' => $reviewer instanceof eZContentObject ? (string) $reviewer->attribute( 'name' ) : '',
                      'in_workflow' => $version instanceof eZContentObjectVersion && (int) $version->attribute( 'status' ) === eZContentObjectVersion::STATUS_PENDING,
                      'can_review' => $row->attribute( 'state' ) === expAiTranslationReview::STATE_REVIEW
                                      && !( $version instanceof eZContentObjectVersion && (int) $version->attribute( 'status' ) === eZContentObjectVersion::STATUS_PENDING )
                                      && expAiPolicy::canReview( $object, (string) $row->attribute( 'language_code' ) ) === '' );
    }

    /**
     * @param array $languages the languages of the sync status
     * @return array language code => reviewData() of the draft the sync state names, in one query for the object
     */
    protected static function reviewsOf( eZContentObject $object, array $languages )
    {
        $objectID = (int) $object->attribute( 'id' );
        // per language the draft the state names, and the draft a decision was made on (review_version): after an
        // acceptance the state names the version it made, after a rejection no draft at all
        $wanted = array();
        $versions = array();
        foreach ( $languages as $code => $row )
        {
            $state = expAiTranslationSync::state( $objectID, $code );
            $wanted[$code] = array();
            foreach ( array( 'draft_version', 'review_version' ) as $name )
                if ( !empty( $state[$name] ) )
                {
                    $wanted[$code][] = (int) $state[$name];
                    $versions[] = (int) $state[$name];
                }
        }
        $found = $versions ? expAiTranslationReview::fetchForObject( $objectID, $versions ) : array();
        $reviews = array();
        foreach ( $wanted as $code => $list )
            foreach ( $list as $number )
            {
                $key = $objectID . ':' . $number;
                if ( isset( $found[$key] ) && $found[$key]->attribute( 'language_code' ) === $code )
                {
                    $reviews[$code] = self::reviewData( $found[$key], self::reviewExtra( $object, $found[$key] ) );
                    break;
                }
            }
        return $reviews;
    }

    /**
     * @param string $json {"<field>": {"<block index>": "<text>"}}
     * @return array field => array( block index => text ); everything that does not have this shape is left out
     */
    public static function readEdits( $json )
    {
        $data = json_decode( (string) $json, true );
        $edits = array();
        if ( !is_array( $data ) )
            return $edits;
        foreach ( $data as $identifier => $blocks )
        {
            if ( !is_string( $identifier ) || !is_array( $blocks ) )
                continue;
            foreach ( $blocks as $index => $text )
                if ( is_int( $index ) && $index >= 0 && is_string( $text ) )
                    $edits[$identifier][$index] = $text;
        }
        return $edits;
    }

    /**
     * @param string $json {"<field>": true | false | [<block index>, ...]}
     * @return array field => true (whole field), false (none) or the block indexes taken (as expAiTranslationReviewAccept::acceptParts()
     *               takes them); an empty list is false, everything of another shape is left out
     */
    public static function readParts( $json )
    {
        $data = json_decode( (string) $json, true );
        $parts = array();
        if ( !is_array( $data ) )
            return $parts;
        foreach ( $data as $identifier => $value )
        {
            if ( !is_string( $identifier ) )
                continue;
            if ( is_bool( $value ) )
                $parts[$identifier] = $value;
            elseif ( is_array( $value ) )
            {
                $indexes = array();
                foreach ( $value as $index )
                    if ( ( is_int( $index ) || ( is_string( $index ) && ctype_digit( $index ) ) ) && (int) $index >= 0 )
                        $indexes[(int) $index] = (int) $index;
                $parts[$identifier] = $indexes ? array_values( $indexes ) : false;
            }
        }
        return $parts;
    }

    /** @return string the sentence for a reason a decision was refused (expAiTranslationReviewAccept) */
    public static function refusalText( $reason )
    {
        switch ( (string) $reason )
        {
            case 'no_table': return ezpI18n::tr( 'extension/expai/translation_review', 'The review table is not installed (bin/php/expaischema.php --install).' );
            case 'not_found': return ezpI18n::tr( 'extension/expai/translation_review', 'There is no draft to review here any more.' );
            case 'state': return ezpI18n::tr( 'extension/expai/translation_review', 'The draft was decided already, or someone is deciding it now. Reload the page.' );
            case 'in_workflow': return ezpI18n::tr( 'extension/expai/translation_review', 'A workflow holds this version. The reviewers of the workflow decide it.' );
            case 'not_draft': return ezpI18n::tr( 'extension/expai/translation_review', 'This version is not a draft any more.' );
            case 'language': return ezpI18n::tr( 'extension/expai/translation_review', 'The draft is not in a language that can be reviewed.' );
            case 'new_language': return ezpI18n::tr( 'extension/expai/translation_review', 'The object has no translation in this language yet: the draft cannot be accepted here, reject it or publish it from the edit view.' );
            case 'policy': return ezpI18n::tr( 'extension/expai/translation_review', 'You may not review translation drafts.' );
            case 'read': return ezpI18n::tr( 'extension/expai/translation_review', 'You may not read this content.' );
            case 'edit': return ezpI18n::tr( 'extension/expai/translation_review', 'You may not edit this content in this language.' );
            case 'publish': return ezpI18n::tr( 'extension/expai/translation_review', 'You may not publish this content in this language.' );
            case 'edit_unknown': return ezpI18n::tr( 'extension/expai/translation_review', 'An edited block does not belong to this draft.' );
            case 'markup': return ezpI18n::tr( 'extension/expai/translation_review', 'An edited block lost or changed a placeholder (links, embeds, emphasis). Keep every <n>...</n> and <n/> of the block.' );
            case 'structure': return ezpI18n::tr( 'extension/expai/translation_review', 'The text would lose links, embeds or anchors the published text has.' );
            case 'write': return ezpI18n::tr( 'extension/expai/translation_review', 'The new version could not be written. Nothing was changed.' );
            case 'required': return ezpI18n::tr( 'extension/expai/translation_review', 'A required field has no content.' );
            case 'publish_failed': return ezpI18n::tr( 'extension/expai/translation_review', 'The version could not be published. Nothing was changed.' );
            case 'stopped': return ezpI18n::tr( 'extension/expai/translation_review', 'A workflow stopped the publication.' );
            case 'stale': return ezpI18n::tr( 'extension/expai/translation_review', 'A newer version was published after this draft was made: accepting the whole draft would undo it. Take the fields one by one, or reject the draft.' );
            case 'part_unknown': return ezpI18n::tr( 'extension/expai/translation_review', 'A chosen part does not belong to this draft.' );
            case 'whole_fields': return ezpI18n::tr( 'extension/expai/translation_review', 'Blocks of this field cannot be taken one by one: take or leave the whole field.' );
            case 'nothing': return ezpI18n::tr( 'extension/expai/translation_review', 'Nothing was chosen. Choose a part, or reject the draft.' );
            case 'cell': return ezpI18n::tr( 'extension/expai/translation_review', 'A table cell cannot be taken alone: take the whole field.' );
            case 'loses': return ezpI18n::tr( 'extension/expai/translation_review', 'A chosen block would drop links, embeds or anchors of the published text: take the whole field.' );
        }
        return ezpI18n::tr( 'extension/expai/translation_review', 'The decision was refused.' );
    }

    /**
     * The row of the draft named by POST (language, version), for a user who may review it.
     * @return expAiTranslationReview
     */
    protected static function reviewRow( eZContentObject $object )
    {
        $language = self::language( $object );
        $row = expAiTranslationReview::fetchByVersion( (int) $object->attribute( 'id' ), (int) self::post( 'version' ), $language );
        if ( !$row instanceof expAiTranslationReview )
            throw ( new expAiException( 'There is no draft to review here any more.' ) )->translated();
        return $row;
    }

    /** @return array the answer of a decision: the status for the browser, with what happened */
    protected static function decided( eZContentObject $object, array $outcome )
    {
        $text = $outcome['ok'] ? '' : self::refusalText( $outcome['reason'] );
        $result = self::result( $object );
        $result['decision'] = array( 'ok' => (bool) $outcome['ok'], 'reason' => (string) $outcome['reason'], 'text' => trim( $text ),
                                     'status' => (string) $outcome['status'], 'outcome' => (string) $outcome['outcome'],
                                     'result_version' => (int) $outcome['result_version'], 'state' => (string) $outcome['state'],
                                     'missing' => array_values( (array) $outcome['missing'] ) );
        return $result;
    }

    /** review: the draft of a language next to its source, block by block */
    public static function review( $args )
    {
        $object = self::guard( false, 'translation_review' );
        $row = self::reviewRow( $object );
        // read on the object is not enough for the content of an unpublished draft
        $view = expAiPolicy::canReadDraft( $object, (int) $row->attribute( 'version' ), (string) $row->attribute( 'language_code' ) ) ? expAiTranslationReviewView::forRow( $row ) : array();
        return array( 'review' => self::reviewData( $row, self::reviewExtra( $object, $row ) ),
                      'attributes' => isset( $view['attributes'] ) ? $view['attributes'] : array(),
                      'source_changed' => isset( $view['source_changed'] ) ? $view['source_changed'] : array( 'changed' => false, 'from' => 0, 'to' => 0 ) );
    }

    /**
     * accept: publishes the draft. With "parts" (JSON, readParts()) only the parts named, else all of it with the
     * "edits" (JSON, readEdits()) of the reviewer's blocks.
     */
    public static function accept( $args )
    {
        $object = self::guard( true, 'translation_review' );
        $row = self::reviewRow( $object );
        $user = eZUser::currentUser();
        if ( self::post( 'parts' ) !== '' )
            $outcome = expAiTranslationReviewAccept::acceptParts( $row, $user, self::readParts( self::post( 'parts' ) ) );
        else
            $outcome = expAiTranslationReviewAccept::accept( $row, $user, self::readEdits( self::post( 'edits' ) ) );
        return self::decided( $object, $outcome );
    }

    /** reject: removes the draft, with a reason */
    public static function reject( $args )
    {
        $object = self::guard( true, 'translation_review' );
        $row = self::reviewRow( $object );
        return self::decided( $object, expAiTranslationReviewAccept::reject( $row, eZUser::currentUser(), self::post( 'reason' ) ) );
    }

    /** status: the translations of the node's object */
    public static function status( $args )
    {
        $object = self::guard( false );
        return self::result( $object );
    }

    /** check: decide again for every translation (queues the small patches) */
    public static function check( $args )
    {
        $object = self::guard( true );
        ( new expAiTranslationSync() )->check( $object, array( 'trigger' => 'manual' ) );
        return self::result( $object );
    }

    /** approve: queue the patch or the full translation of one language (mode: '' = the decision, patch, full) */
    public static function approve( $args )
    {
        $object = self::guard( true );
        $language = self::language( $object );
        $mode = self::post( 'mode' );
        if ( !in_array( $mode, array( '', 'patch', 'full' ), true ) )
            $mode = '';
        try
        {
            ( new expAiTranslationSync() )->approve( $object, $language, $mode );
        }
        catch ( expAiException $e )
        {
            throw $e->translated();
        }
        return self::result( $object );
    }

    /** skip: the translation counts as up to date */
    public static function skip( $args )
    {
        $object = self::guard( true );
        $language = self::language( $object );
        try
        {
            ( new expAiTranslationSync() )->skip( $object, $language );
        }
        catch ( expAiException $e )
        {
            throw $e->translated();
        }
        return self::result( $object );
    }
}
