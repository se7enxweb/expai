<?php
/**
 * File containing the expAiTranslationReviewAccept class.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * Accepting a translation draft that waits for review (table expai_translation_review).
 *
 * The kernel lets only the creator edit or publish a draft, and the reviewer is often someone else. So the draft is
 * copied into a new version of the reviewer (createNewVersion()), the reviewer's block edits are written into that
 * copy, and the copy goes through the regular publish operation as the reviewer: a workflow that applies holds it as
 * pending. The machine draft is then removed; the review row keeps the link (result_version).
 *
 * Field-wise acceptance (acceptParts()) takes only some fields or blocks: the new version is made from the published
 * translation, and only the accepted parts of the draft are written into it, with the limits of Vector's review.
 *
 * Rejecting (reject()) removes the machine draft as the reviewer and puts the sync state of the translation back, so the
 * translation is offered again; nothing is published and no new translation is queued.
 *
 * Every check runs before anything is written: a refusal changes nothing and names a machine-readable reason:
 *   no_table, not_found, state, in_workflow, not_draft, language, new_language, read, edit, publish, edit_unknown, markup,
 *   structure, write, required, publish_failed, stopped; field-wise also part_unknown, whole_fields, nothing, cell,
 *   loses
 */
class expAiTranslationReviewAccept
{
    /**
     * Accepts the draft of a review row as $user (the current user for the call, restored afterwards).
     *
     * @param array $edits identifier => array( block index => coded text ), the reviewer's text for blocks of the
     *              draft; placeholders as in the draft (<1>...</1>, <2/>), checked as the translation sync checks them
     * @return array ok, reason ('' or a reason above), message, status (published, pending, draft, ''), outcome
     *               (accept_done, accept_held, ''), result_version, state (of the row afterwards), source_changed
     *               (expAiTranslationReviewView::sourceChangedNote()), missing (required fields without content)
     */
    public static function accept( expAiTranslationReview $row, eZUser $user, array $edits = array() )
    {
        return self::asUser( $user, function ( $self ) use ( $row, $user, $edits )
        {
            return $self->run( $row, $user, array( 'edits' => $edits ) );
        } );
    }

    /**
     * Accepts some fields or blocks of the draft of a review row as $user. The new version is made from the published
     * translation and gets the accepted parts of the draft; everything else stays as published. A language without a
     * published translation takes whole fields only (a rejected field keeps the text the kernel copies from the main
     * language). An accepted block replaces the block with the same index in the published text, so blocks are taken
     * only where the draft, its source and the published translation have the same number of blocks in that field;
     * otherwise (blocks added or removed, an empty published field) the field is accepted or rejected whole. A block
     * that would put a table cell in place of a paragraph or the other way round, or drop custom tags, embeds or
     * anchors of the published block, cannot be accepted alone. Nothing taken is refused: the draft is rejected instead.
     *
     * @param array $parts identifier => true (the whole field), false (rejected) or a list of block indexes of the
     *              draft (those blocks taken, the others rejected); a translatable field not named is rejected
     * @return array as accept(); parts_json of the row records the accepted and rejected parts ("title", "body:2")
     */
    public static function acceptParts( expAiTranslationReview $row, eZUser $user, array $parts )
    {
        return self::asUser( $user, function ( $self ) use ( $row, $user, $parts )
        {
            return $self->run( $row, $user, array( 'parts' => $parts ) );
        } );
    }

    /**
     * Rejects the draft of a review row as $user: the machine draft is removed (as the reviewer, who need not be its
     * creator), the sync state of the translation is put back to "waiting" without the draft, the reason is kept in
     * the row and in the sync state, and the row is closed as rejected. Nothing is published and nothing is queued.
     * Refused (nothing changes) for a row that is not in review or is claimed by an accept, for a version a workflow
     * holds (in_workflow), and for a user without the rights of mayReview().
     *
     * @param string $reason optional, kept up to 255 characters
     * @return array as accept(): ok, reason, message, state (of the row afterwards)
     */
    public static function reject( expAiTranslationReview $row, eZUser $user, $reason = '' )
    {
        return self::asUser( $user, function ( $self ) use ( $row, $user, $reason )
        {
            return $self->runReject( $row, $user, trim( (string) $reason ) );
        } );
    }

    protected function runReject( expAiTranslationReview $row, eZUser $user, $reason )
    {
        if ( !expAiTranslationReview::tableExists() )
            return self::result( 'no_table' );
        $id = (int) $row->attribute( 'id' );
        $row = eZPersistentObject::fetchObject( expAiTranslationReview::definition(), null, array( 'id' => $id ) );
        if ( !$row instanceof expAiTranslationReview )
            return self::result( 'not_found' );
        if ( $row->attribute( 'state' ) !== expAiTranslationReview::STATE_REVIEW )
            return self::result( 'state', array( 'state' => (string) $row->attribute( 'state' ) ) );

        // the same claim as an acceptance takes: a running accept, or an accept held by a workflow, refuses the rejection
        $token = expAiTranslationReview::claim( $id );
        if ( !$token )
            return self::result( 'state', array( 'state' => expAiTranslationReview::STATE_REVIEW ) );
        try
        {
            $row = eZPersistentObject::fetchObject( expAiTranslationReview::definition(), null, array( 'id' => $id ) );
            return $this->rejectClaimed( $row, $user, function_exists( 'mb_substr' ) ? mb_substr( $reason, 0, 255 ) : substr( $reason, 0, 255 ) );
        }
        finally
        {
            expAiTranslationReview::release( $id, $token );
        }
    }

    protected function rejectClaimed( expAiTranslationReview $row, eZUser $user, $reason )
    {
        $objectID = (int) $row->attribute( 'contentobject_id' );
        $draftNo = (int) $row->attribute( 'version' );
        $language = (string) $row->attribute( 'language_code' );
        $state = array( 'state' => expAiTranslationReview::STATE_REVIEW );
        $object = expAiObjects::fetch( $objectID );
        $draft = $object instanceof eZContentObject ? $object->version( $draftNo ) : null;
        if ( !$draft instanceof eZContentObjectVersion )
            return self::result( 'not_found', $state );
        // decided by the version's status, not by asking the workflow extension: its reviewers decide there
        $status = (int) $draft->attribute( 'status' );
        if ( $status === eZContentObjectVersion::STATUS_PENDING )
            return self::result( 'in_workflow', $state );
        if ( !in_array( $status, array( eZContentObjectVersion::STATUS_DRAFT, eZContentObjectVersion::STATUS_INTERNAL_DRAFT ), true ) )
            return self::result( 'not_draft', $state );
        if ( $draft->initialLanguageCode() !== $language )
            return self::result( 'language', $state );
        $denied = $this->mayReview( $object, $language, $user );
        if ( $denied !== '' )
            return self::result( $denied, $state );

        $log = expAiDraftLog::fetchByVersion( $objectID, $draftNo );
        $db = eZDB::instance();
        $db->begin();
        try
        {
            expAiPublisher::removeVersion( $object, $draft );
            $db->commit();
        }
        catch ( Throwable $e )
        {
            if ( $db->transactionCounter() > 0 )
                $db->rollback();
            eZDebug::writeError( $e->getMessage(), __METHOD__ );
            return self::result( 'write', array( 'message' => $e->getMessage() ) + $state );
        }
        if ( $log )
            $log->setStatus( expAiDraftLog::STATUS_DISCARDED );

        // the sync state goes back only while it still describes this draft: a newer draft or a new decision stays
        $current = expAiTranslationSync::state( $objectID, $language );
        if ( !empty( $current['draft_version'] ) && (int) $current['draft_version'] === $draftNo )
            expAiTranslationSync::saveState( $objectID, $language, array( 'state' => 'waiting', 'draft_version' => 0, 'draft_source_version' => 0,
                                                                          'error' => '', 'written' => array(), 'review_rejected' => $reason,
                                                                          'review_version' => $draftNo ) );
        $row = eZPersistentObject::fetchObject( expAiTranslationReview::definition(), null, array( 'id' => (int) $row->attribute( 'id' ) ) );
        $row->decide( 'reject', array( 'reviewer_id' => (int) $user->attribute( 'contentobject_id' ), 'reason' => $reason, 'result_version' => 0 ) );
        return self::result( '', array( 'state' => (string) $row->attribute( 'state' ) ) );
    }

    /** Runs $run( new static() ) as $user, the current user restored afterwards. */
    protected static function asUser( eZUser $user, callable $run )
    {
        $previous = eZUser::currentUser();
        $switch = !$previous instanceof eZUser || (int) $previous->attribute( 'contentobject_id' ) !== (int) $user->attribute( 'contentobject_id' );
        if ( $switch )
            eZUser::setCurrentlyLoggedInUser( $user, (int) $user->attribute( 'contentobject_id' ), eZUser::NO_SESSION_REGENERATE );
        try
        {
            return $run( new static() );
        }
        finally
        {
            if ( $switch && $previous instanceof eZUser )
                eZUser::setCurrentlyLoggedInUser( $previous, (int) $previous->attribute( 'contentobject_id' ), eZUser::NO_SESSION_REGENERATE );
        }
    }

    /** @return array the result of accept() */
    protected static function result( $reason, array $extra = array() )
    {
        return $extra + array( 'ok' => $reason === '', 'reason' => (string) $reason, 'message' => '', 'status' => '', 'outcome' => '',
                               'result_version' => 0, 'state' => '', 'source_changed' => array( 'changed' => false, 'from' => 0, 'to' => 0 ),
                               'missing' => array() );
    }

    /**
     * Whether $user may accept or reject a draft of $object in $language (expAiPolicy::canReview(): the policy
     * expai/translation_review, read the object, edit and publish in that language).
     *
     * @return string '' when allowed, else the reason (policy, read, edit, publish)
     */
    protected function mayReview( eZContentObject $object, $language, eZUser $user )
    {
        return expAiPolicy::canReview( $object, $language, $user );
    }

    /** @param array $request edits (accept()) or parts (acceptParts()) */
    protected function run( expAiTranslationReview $row, eZUser $user, array $request )
    {
        if ( !expAiTranslationReview::tableExists() )
            return self::result( 'no_table' );
        // the state as stored now, not as the caller read it
        $row = eZPersistentObject::fetchObject( expAiTranslationReview::definition(), null, array( 'id' => (int) $row->attribute( 'id' ) ) );
        if ( !$row instanceof expAiTranslationReview )
            return self::result( 'not_found' );
        if ( $row->attribute( 'state' ) !== expAiTranslationReview::STATE_REVIEW )
            return self::result( 'state', array( 'state' => (string) $row->attribute( 'state' ) ) );

        // one acceptance at a time: a parallel one, or a row already accepted into a held version, is refused
        $id = (int) $row->attribute( 'id' );
        $token = expAiTranslationReview::claim( $id );
        if ( !$token )
            return self::result( 'state', array( 'state' => expAiTranslationReview::STATE_REVIEW ) );
        try
        {
            $row = eZPersistentObject::fetchObject( expAiTranslationReview::definition(), null, array( 'id' => $id ) );
            return $this->runClaimed( $row, $user, $request, $token );
        }
        finally
        {
            // a no-op once the new version is stored in the row
            expAiTranslationReview::release( $id, $token );
        }
    }

    protected function runClaimed( expAiTranslationReview $row, eZUser $user, array $request, $token )
    {
        $objectID = (int) $row->attribute( 'contentobject_id' );
        $draftNo = (int) $row->attribute( 'version' );
        $language = (string) $row->attribute( 'language_code' );
        $object = expAiObjects::fetch( $objectID );
        $draft = $object instanceof eZContentObject ? $object->version( $draftNo ) : null;
        if ( !$draft instanceof eZContentObjectVersion )
            return self::result( 'not_found', array( 'state' => expAiTranslationReview::STATE_REVIEW ) );
        $state = array( 'state' => expAiTranslationReview::STATE_REVIEW );
        // a workflow already holds this version: its own reviewers decide
        if ( (int) $draft->attribute( 'status' ) === eZContentObjectVersion::STATUS_PENDING )
            return self::result( 'in_workflow', $state );
        if ( !in_array( (int) $draft->attribute( 'status' ), array( eZContentObjectVersion::STATUS_DRAFT, eZContentObjectVersion::STATUS_INTERNAL_DRAFT ), true ) )
            return self::result( 'not_draft', $state );
        if ( $draft->initialLanguageCode() !== $language )
            return self::result( 'language', $state );
        $denied = $this->mayReview( $object, $language, $user );
        if ( $denied !== '' )
            return self::result( $denied, $state );
        // the copy of a whole draft keeps only languages the object has: for a first translation there is nothing to copy
        // (the field-wise path builds a new translation from the chosen whole fields instead)
        if ( !isset( $request['parts'] ) && !in_array( $language, array_keys( $object->allLanguages() ), true ) )
            return self::result( 'new_language', $state );
        // The whole-draft copy carries every language of the draft; a version published after the draft was made would be
        // undone, also in languages the reviewer may not publish. The field-wise path builds on the published version.
        // Version numbers are taken when a version is created, so an older version published later has a lower number:
        // the publish time decides too.
        $current = $object->currentVersion();
        $publishedSince = (int) $object->attribute( 'current_version' ) > $draftNo
            || ( $current instanceof eZContentObjectVersion && (int) $current->attribute( 'modified' ) > (int) $draft->attribute( 'created' ) );
        if ( !isset( $request['parts'] ) && $publishedSince )
            return self::result( 'stale', $state );

        $sourceLanguage = (string) $object->attribute( 'initial_language_code' );
        $note = expAiTranslationReviewView::sourceChangedNote( (int) $row->attribute( 'source_version' ),
                                                               expAiTranslationReviewView::sourceVersionNow( $object, $sourceLanguage ) );
        $state['source_changed'] = $note;

        if ( isset( $request['parts'] ) )
            $made = $this->partsVersion( $object, $row, (array) $request['parts'] );
        else
        {
            $edit = $this->editDiff( $object, $draftNo, $language, isset( $request['edits'] ) ? (array) $request['edits'] : array() );
            if ( isset( $edit['refused'] ) )
                return self::result( $edit['refused'], array( 'message' => $edit['message'] ) + $state );
            $made = $this->copyDraft( $object, $draftNo, $language, $edit['diff'], $edit['hunks'] ) + array( 'edited' => $edit['edited'] );
        }
        if ( isset( $made['refused'] ) )
            return self::result( $made['refused'], array( 'message' => $made['message'], 'missing' => isset( $made['missing'] ) ? $made['missing'] : array() ) + $state );
        $newNo = $made['version'];
        $record = isset( $made['parts'] ) ? $made['parts'] : array();

        // stored before the publish: the publish listener settles the row by result_version. Only while the claim is
        // still ours: a run that took over a stale claim owns the row now, and this copy is dropped.
        $reviewerID = (int) $user->attribute( 'contentobject_id' );
        if ( !expAiTranslationReview::bindClaim( (int) $row->attribute( 'id' ), $token, $newNo, $reviewerID ) )
        {
            $this->removeCopy( $objectID, $newNo );
            return self::result( 'state', $state );
        }
        $row = eZPersistentObject::fetchObject( expAiTranslationReview::definition(), null, array( 'id' => (int) $row->attribute( 'id' ) ) );
        self::markReviewed( $objectID, $newNo, $language, isset( $made['reviewed'] ) ? $made['reviewed'] : array(),
                            isset( $made['edited'] ) ? $made['edited'] : array(), $reviewerID );

        try
        {
            $status = expAiPublisher::runPublish( $objectID, $newNo );
        }
        catch ( Throwable $e )
        {
            eZDebug::writeError( $e->getMessage(), __METHOD__ );
            $this->undo( $row, $objectID, $newNo );
            return self::result( 'publish_failed', array( 'message' => $e->getMessage() ) + $state );
        }
        eZContentObject::clearCache( array( $objectID ) );
        $newLog = expAiDraftLog::fetchByVersion( $objectID, $newNo );

        if ( $status !== eZContentObjectVersion::STATUS_PUBLISHED && $status !== eZContentObjectVersion::STATUS_PENDING )
        {
            // a workflow stopped it: the copy stays as the reviewer's draft, the machine draft and the row stay as they were
            $row->setAttribute( 'result_version', 0 );
            $row->setAttribute( 'reviewer_id', 0 );
            $row->store();
            return self::result( 'stopped', array( 'status' => 'draft', 'result_version' => $newNo ) + $state );
        }

        $published = $status === eZContentObjectVersion::STATUS_PUBLISHED;
        if ( $newLog )
            $newLog->setStatus( $published ? expAiDraftLog::STATUS_PUBLISHED : expAiDraftLog::STATUS_PENDING );
        $this->removeMachineDraft( $objectID, $draftNo );
        expAiTranslationSync::saveState( $objectID, $language, array( 'draft_version' => $newNo, 'review_version' => $draftNo ) );

        $row = eZPersistentObject::fetchObject( expAiTranslationReview::definition(), null, array( 'id' => (int) $row->attribute( 'id' ) ) );
        $outcome = $published ? 'accept_done' : 'accept_held';
        // the listener may have settled it already during the publish
        if ( !$published )
            $record += array( 'held' => true, 'note' => 'waiting' );
        if ( $row->attribute( 'state' ) === expAiTranslationReview::STATE_REVIEW )
            $row->decide( $outcome, array( 'reviewer_id' => $reviewerID, 'result_version' => $newNo ) + ( $record ? array( 'parts_json' => $record ) : array() ) );
        elseif ( $record )
        {
            // settled by the listener during the publish: the parts are still recorded
            $row->setAttribute( 'parts_json', json_encode( array_merge( $row->parts(), $record ) ) );
            $row->store();
        }
        return self::result( '', array( 'status' => $published ? 'published' : 'pending', 'outcome' => $outcome, 'result_version' => $newNo,
                                        'state' => (string) $row->attribute( 'state' ), 'source_changed' => $note ) );
    }

    /**
     * The diff between the draft and the draft with the reviewer's edits, checked: the placeholders of each edited
     * block (compose(), as the translation sync does) and nothing of the markup lost (apply()'s structure guard).
     *
     * @return array diff (expAiDiffResult), hunks (ids); or refused and message
     */
    protected function editDiff( eZContentObject $object, $draftNo, $language, array $edits )
    {
        $values = $edits ? array_intersect_key( expAiDiff::values( $object, $draftNo, $language ), $edits ) : array();
        $edited = $values;
        foreach ( $edits as $identifier => $blocks )
        {
            if ( !isset( $values[$identifier] ) || !expAiTranslationReviewView::reviewable( $values[$identifier] ) || !is_array( $blocks ) )
                return array( 'refused' => 'edit_unknown', 'message' => 'no translatable field ' . $identifier );
            $segmenter = expAiSegmenterRegistry::forDatatype( $values[$identifier]['datatype'] );
            $value = (string) $values[$identifier]['value'];
            $count = count( $segmenter->segment( $value, array( 'language' => $language ) ) );
            $texts = array();
            foreach ( $blocks as $index => $text )
            {
                if ( !is_numeric( $index ) || (int) $index < 0 || (int) $index >= $count || !is_scalar( $text ) )
                    return array( 'refused' => 'edit_unknown', 'message' => 'no block ' . $index . ' in ' . $identifier );
                $texts[(int) $index] = array( 'text' => (string) $text, 'from' => array( $value, (int) $index ) );
            }
            try
            {
                $edited[$identifier]['value'] = $segmenter->compose( $value, $texts );
            }
            catch ( expAiException $e )
            {
                return array( 'refused' => 'markup', 'message' => $identifier . ': ' . $e->getMessage() . ' (' . $e->detail() . ')' );
            }
        }
        $side = function ( array $v ) use ( $object, $draftNo, $language )
        {
            return array( 'values' => $v, 'language' => $language, 'object_id' => (int) $object->attribute( 'id' ), 'version' => (int) $draftNo );
        };
        $diff = expAiDiff::compare( $side( $values ), $side( $edited ), array( 'language' => $language ) );
        $hunks = $diff->hunkIds();
        try
        {
            expAiDiff::apply( $diff, $hunks, array( 'structure_guard' => true ) );
        }
        catch ( expAiException $e )
        {
            return array( 'refused' => 'structure', 'message' => $e->getMessage() );
        }
        $changed = array();
        foreach ( $edited as $identifier => $value )
            if ( (string) $value['value'] !== (string) $values[$identifier]['value'] )
                $changed[] = $identifier;
        return array( 'diff' => $diff, 'hunks' => $hunks, 'edited' => $changed );
    }

    /**
     * The reviewer's copy of the draft with the edits written, in one transaction: a copy that cannot be completed
     * (a write error, a required field without content) is rolled back.
     *
     * @return array version; or refused, message, missing
     */
    protected function copyDraft( eZContentObject $object, $draftNo, $language, expAiDiffResult $diff, array $hunks )
    {
        $objectID = (int) $object->attribute( 'id' );
        $machineLog = expAiDraftLog::fetchByVersion( $objectID, $draftNo );
        $db = eZDB::instance();
        $db->begin();
        try
        {
            $copy = $object->createNewVersion( $draftNo, false );
            $copy->setAttribute( 'modified', time() );
            $copy->store();
            $newNo = (int) $copy->attribute( 'version' );
            $object = eZContentObject::fetch( $objectID );
            // also without edits: the copy gets its own log entry, so the published version keeps the label
            // marked by markReviewed(): the reviewer, not the assistant, decided what the version says
            $written = expAiDiff::apply( $diff, $hunks, array( 'write' => true, 'object' => $object, 'language' => $language,
                'reuse_version' => $newNo, 'structure_guard' => true, 'source' => 'translation', 'provenance' => false,
                'model' => $machineLog ? (string) $machineLog->attribute( 'model' ) : '',
                'prompt_summary' => 'Translation draft v' . (int) $draftNo . ' accepted in review' )
                + ( $machineLog && (string) $machineLog->attribute( 'provider' ) !== '' ? array( 'provider' => (string) $machineLog->attribute( 'provider' ) ) : array() ) );
            if ( $written['errors'] )
            {
                $db->rollback();
                return array( 'refused' => 'write', 'missing' => array(),
                              'message' => implode( '; ', array_map( function ( $k, $v ) { return "$k: $v"; }, array_keys( $written['errors'] ), $written['errors'] ) ) );
            }
            $missing = ( new expAiContentWriter() )->missingRequired( $object, $object->version( $newNo ) );
            if ( $missing )
            {
                $db->rollback();
                return array( 'refused' => 'required', 'missing' => $missing, 'message' => 'Required fields are empty: ' . implode( ', ', $missing ) );
            }
            $db->commit();
        }
        catch ( Throwable $e )
        {
            if ( $db->transactionCounter() > 0 )
                $db->rollback();
            throw $e;
        }
        // reviewed: the fields the draft changes against the published translation; the others keep their marks
        $published = expAiDiff::values( $object, (int) $object->attribute( 'current_version' ), $language );
        $reviewed = array();
        foreach ( expAiDiff::values( $object, $draftNo, $language ) as $identifier => $value )
            if ( expAiTranslationReviewView::reviewable( $value )
                 && ( !isset( $published[$identifier] ) || (string) $published[$identifier]['value'] !== (string) $value['value'] ) )
                $reviewed[] = $identifier;
        return array( 'version' => $newNo, 'reviewed' => $reviewed );
    }

    /**
     * The new version of a field-wise acceptance: made from the published translation (expAiDiff::writeDraft(), as the
     * current user), with the accepted whole fields as the draft has them and each accepted block of the draft written
     * over the published block with the same index (expAiDiff::apply() with index-paired operations, not the aligner's:
     * a block with little in common would otherwise be inserted beside the one it replaces). Written in one
     * transaction: a version that cannot be completed, or whose writing fails, is rolled back and refused (write).
     *
     * @return array version, parts (accepted, rejected); or refused, message, missing
     */
    protected function partsVersion( eZContentObject $object, expAiTranslationReview $row, array $parts )
    {
        $objectID = (int) $object->attribute( 'id' );
        $draftNo = (int) $row->attribute( 'version' );
        $language = (string) $row->attribute( 'language_code' );
        $refuse = function ( $reason, $message ) { return array( 'refused' => $reason, 'message' => (string) $message, 'missing' => array() ); };

        $fields = array();
        foreach ( expAiDiff::values( $object, $draftNo, $language ) as $identifier => $value )
            if ( expAiTranslationReviewView::reviewable( $value ) )
                $fields[$identifier] = $value;
        foreach ( $parts as $identifier => $part )
            if ( !isset( $fields[$identifier] ) || ( !is_bool( $part ) && !is_array( $part ) ) )
                return $refuse( 'part_unknown', 'no translatable field ' . $identifier );

        $isNew = !in_array( $language, array_keys( $object->allLanguages() ), true );
        $currentNo = (int) $object->attribute( 'current_version' );
        $published = $isNew ? array() : array_intersect_key( expAiDiff::values( $object, $currentNo, $language ), $fields );
        $diff = expAiDiff::compare( array( 'values' => $published, 'language' => $language, 'object_id' => $objectID, 'version' => $currentNo ),
                                    array( 'values' => $fields, 'language' => $language, 'object_id' => $objectID, 'version' => $draftNo ),
                                    array( 'language' => $language ) );
        $source = null;
        $sourceLanguage = (string) $object->attribute( 'initial_language_code' );

        $values = array();
        $accepted = array();
        $rejected = array();
        $restricted = array();
        $ids = array();
        foreach ( $fields as $identifier => $field )
        {
            $part = isset( $parts[$identifier] ) ? $parts[$identifier] : false;
            if ( $part === true )
            {
                $values[$identifier] = (string) $field['value'];
                $accepted[] = $identifier;
                continue;
            }
            $attribute = $diff->attribute( $identifier );
            $baseBlocks = $attribute['base_blocks'];
            $propBlocks = $attribute['prop_blocks'];
            $count = count( $propBlocks );
            $chosen = array();
            foreach ( is_array( $part ) ? $part : array() as $index )
            {
                if ( !( is_int( $index ) || ( is_string( $index ) && ctype_digit( $index ) ) ) || (int) $index < 0 || (int) $index >= $count )
                    return $refuse( 'part_unknown', 'no block ' . ( is_scalar( $index ) ? $index : gettype( $index ) ) . ' in ' . $identifier );
                $chosen[(int) $index] = true;
            }
            if ( !$chosen )
            {
                $rejected[] = $identifier;
                continue;
            }
            if ( $isNew )
                return $refuse( 'whole_fields', 'A new translation is accepted by whole fields only: ' . $identifier );
            // the review pairs source and draft blocks by index only when their counts match
            if ( $source === null )
            {
                $sourceNo = (int) $row->attribute( 'source_version' ) ?: $currentNo;
                $source = expAiDiff::values( $object, $sourceNo, $sourceLanguage );
                if ( !$source )
                    return $refuse( 'whole_fields', 'The source version ' . $sourceNo . ' the draft was made from is no longer there: accept or reject whole fields.' );
            }
            $segmenter = expAiSegmenterRegistry::forDatatype( $field['datatype'] );
            if ( !isset( $source[$identifier] ) || count( $segmenter->segment( (string) $source[$identifier]['value'], array( 'language' => $sourceLanguage ) ) ) !== $count )
                return $refuse( 'whole_fields', 'The blocks of ' . $identifier . ' do not pair with the source: accept or reject the whole field.' );
            // block i replaces published block i: blocks added or removed since cannot be placed
            if ( count( $baseBlocks ) !== $count )
                return $refuse( 'whole_fields', 'The draft has ' . $count . ' blocks in ' . $identifier . ', the published translation ' . count( $baseBlocks )
                                                . ': accept or reject the whole field.' );

            $ops = array();
            $hunks = array();
            for ( $i = 0; $i < $count; ++$i )
            {
                if ( isset( $chosen[$i] ) )
                    $accepted[] = $identifier . ':' . $i;
                else
                    $rejected[] = $identifier . ':' . $i;
                $same = $baseBlocks[$i]['hash'] === $propBlocks[$i]['hash'];
                $op = array( 'op' => $same ? 'equal' : 'modify', 'base' => $i, 'prop' => $i, 'moved' => false, 'hunk' => '' );
                if ( !$same && isset( $chosen[$i] ) )
                {
                    if ( self::isMergeable( $baseBlocks[$i] ) !== self::isMergeable( $propBlocks[$i] ) )
                        return $refuse( 'cell', 'Block ' . $i . ' of ' . $identifier . ' is a table cell on one side only: accept the whole field.' );
                    $lost = expAiDiff::loses( array( $i ), $baseBlocks, array( $i ), $propBlocks );
                    if ( $lost )
                        return $refuse( 'loses', 'Block ' . $i . ' of ' . $identifier . ' would remove ' . expAiRichTextTokens::describe( $lost, false ) . '.' );
                    $op['hunk'] = $identifier . ':' . $i;
                    $hunks[] = array( 'id' => $op['hunk'] );
                    $ids[] = $op['hunk'];
                }
                $ops[] = $op;
            }
            $attribute['ops'] = $ops;
            $attribute['hunks'] = $hunks;
            $restricted[$identifier] = $attribute;
        }
        if ( !$accepted )
            return $refuse( 'nothing', 'No part was accepted: reject the draft instead.' );

        try
        {
            if ( $restricted )
                $values += expAiDiff::apply( new expAiDiffResult( $restricted, array( 'language' => $language ) ), $ids, array( 'structure_guard' => true ) )['values'];
            expAiDiff::guardStructure( $diff, $values );
        }
        catch ( expAiException $e )
        {
            return $refuse( strpos( $e->detail(), 'table cell' ) !== false ? 'cell' : 'structure', $e->getMessage() . ( $e->detail() !== '' ? ' (' . $e->detail() . ')' : '' ) );
        }

        $machineLog = expAiDraftLog::fetchByVersion( $objectID, $draftNo );
        $types = array();
        foreach ( $fields as $identifier => $field )
            $types[$identifier] = $field['datatype'];
        $db = eZDB::instance();
        $db->begin();
        try
        {
            // marked by markReviewed(): the reviewer chose every part the version takes from the draft
            $written = expAiDiff::writeDraft( $object, $language, $values, $types, array( 'source' => 'translation', 'provenance' => false,
                'model' => $machineLog ? (string) $machineLog->attribute( 'model' ) : '',
                'prompt_summary' => 'Translation draft v' . $draftNo . ' accepted in part in review' )
                + ( $machineLog && (string) $machineLog->attribute( 'provider' ) !== '' ? array( 'provider' => (string) $machineLog->attribute( 'provider' ) ) : array() ) );
            if ( $written['errors'] )
            {
                $db->rollback();
                return $refuse( 'write', implode( '; ', array_map( function ( $k, $v ) { return "$k: $v"; }, array_keys( $written['errors'] ), $written['errors'] ) ) );
            }
            $newNo = (int) $written['version'];
            $object = eZContentObject::fetch( $objectID );
            $missing = ( new expAiContentWriter() )->missingRequired( $object, $object->version( $newNo ) );
            if ( $missing )
            {
                $db->rollback();
                return array( 'refused' => 'required', 'missing' => $missing, 'message' => 'Required fields are empty: ' . implode( ', ', $missing ) );
            }
            $db->commit();
        }
        catch ( Throwable $e )
        {
            if ( $db->transactionCounter() > 0 )
                $db->rollback();
            eZDebug::writeError( $e->getMessage(), __METHOD__ );
            return $refuse( 'write', $e->getMessage() );
        }
        $reviewed = array_values( array_unique( array_map( function ( $part ) { return explode( ':', $part )[0]; }, $accepted ) ) );
        return array( 'version' => $newNo, 'parts' => array( 'accepted' => $accepted, 'rejected' => $rejected ), 'reviewed' => $reviewed );
    }

    /**
     * The field marks of an accepted version (expai_field_provenance): a field the reviewer took from the draft is
     * "checked" (a person confirmed the text), a field with a block the reviewer changed gets no row and shows as
     * "human". Never "ai": the version says what the reviewer decided. A field the draft left as published is not
     * listed and keeps its mark.
     *
     * @param string[] $reviewed identifiers of the fields taken from the draft (that it changed)
     * @param string[] $edited identifiers of the fields the reviewer changed
     */
    protected static function markReviewed( $objectID, $versionNo, $language, array $reviewed, array $edited, $reviewerID )
    {
        if ( !class_exists( 'expAiFieldProvenance' ) || !$reviewed )
            return;
        $object = eZContentObject::fetch( (int) $objectID );
        $dataMap = $object ? $object->fetchDataMap( (int) $versionNo, $language ) : array();
        foreach ( $reviewed as $identifier )
        {
            if ( !isset( $dataMap[$identifier] ) || in_array( $identifier, $edited, true ) )
                continue;
            $attribute = $dataMap[$identifier];
            expAiFieldProvenance::setChecked( (int) $objectID, (int) $versionNo, $language, (int) $attribute->attribute( 'contentclassattribute_id' ),
                                              expAiFieldProvenance::fingerprint( $attribute ), (int) $reviewerID );
        }
    }

    /** Removes the machine draft once its copy is published or held. */
    protected function removeMachineDraft( $objectID, $draftNo )
    {
        $object = eZContentObject::fetch( (int) $objectID );
        $draft = $object ? $object->version( (int) $draftNo ) : null;
        if ( !$draft || !in_array( (int) $draft->attribute( 'status' ), array( eZContentObjectVersion::STATUS_DRAFT, eZContentObjectVersion::STATUS_INTERNAL_DRAFT ), true ) )
            return;
        // read before the removal: an entry of a version that no longer exists is not found
        $log = expAiDraftLog::fetchByVersion( (int) $objectID, (int) $draftNo );
        $db = eZDB::instance();
        $db->begin();
        try
        {
            expAiPublisher::removeVersion( $object, $draft );
            $db->commit();
        }
        catch ( Throwable $e )
        {
            if ( $db->transactionCounter() > 0 ) $db->rollback();
            throw $e;
        }
        if ( $log )
            $log->setStatus( expAiDraftLog::STATUS_DISCARDED );
    }

    /** @return bool whether a block may be written on its own (a table cell may not) */
    protected static function isMergeable( array $block )
    {
        return !isset( $block['mergeable'] ) || $block['mergeable'] !== false;
    }

    /** Removes a copy that is still a draft; a copy that is pending or published is left alone. */
    protected function removeCopy( $objectID, $newNo )
    {
        $object = eZContentObject::fetch( (int) $objectID );
        $copy = $object ? $object->version( (int) $newNo ) : null;
        if ( !$copy || !in_array( (int) $copy->attribute( 'status' ), array( eZContentObjectVersion::STATUS_DRAFT, eZContentObjectVersion::STATUS_INTERNAL_DRAFT ), true ) )
            return;
        $log = expAiDraftLog::fetchByVersion( (int) $objectID, (int) $newNo );
        $db = eZDB::instance();
        $db->begin();
        try
        {
            expAiPublisher::removeVersion( $object, $copy );
            $db->commit();
        }
        catch ( Throwable $e )
        {
            if ( $db->transactionCounter() > 0 ) $db->rollback();
            throw $e;
        }
        if ( $log )
            $log->setStatus( expAiDraftLog::STATUS_DISCARDED );
    }

    /** @return int|null the status of a version, -1 when it is gone, null when it cannot be read */
    protected function versionStatus( $objectID, $versionNo )
    {
        try
        {
            $version = eZContentObjectVersion::fetchVersion( (int) $versionNo, (int) $objectID );
            return $version instanceof eZContentObjectVersion ? (int) $version->attribute( 'status' ) : -1;
        }
        catch ( Throwable $e )
        {
            eZDebug::writeError( $e->getMessage(), __METHOD__ );
            return null;
        }
    }

    /**
     * After a failed publish: the copy is removed while it is still a draft, and the row is as it was. A copy that is
     * pending or published belongs to the workflow or the site now: it stays, and the row keeps the link to it, so the
     * publish listener or the next read settles the row. The status is read before the row is touched, also when the
     * removal fails.
     */
    protected function undo( expAiTranslationReview $row, $objectID, $newNo )
    {
        $row = eZPersistentObject::fetchObject( expAiTranslationReview::definition(), null, array( 'id' => (int) $row->attribute( 'id' ) ) ) ?: $row;
        if ( (int) $row->attribute( 'result_version' ) !== (int) $newNo || $row->attribute( 'state' ) !== expAiTranslationReview::STATE_REVIEW )
            return;
        $kept = function ( $status ) use ( $row )
        {
            if ( !in_array( $status, array( eZContentObjectVersion::STATUS_PENDING, eZContentObjectVersion::STATUS_QUEUED,
                                            eZContentObjectVersion::STATUS_PUBLISHED, eZContentObjectVersion::STATUS_ARCHIVED ), true ) )
                return false;
            if ( $status !== eZContentObjectVersion::STATUS_PUBLISHED && $status !== eZContentObjectVersion::STATUS_ARCHIVED )
            {
                $row->setAttribute( 'parts_json', json_encode( array_merge( $row->parts(), array( 'held' => true, 'note' => 'waiting' ) ) ) );
                $row->store();
            }
            return true;
        };
        if ( $kept( $this->versionStatus( $objectID, $newNo ) ) )
            return;
        $db = eZDB::instance();
        try
        {
            $this->removeCopy( $objectID, $newNo );
            $this->resetRow( $row );
        }
        catch ( Throwable $e )
        {
            if ( $db->transactionCounter() > 0 )
                $db->rollback();
            eZDebug::writeError( $e->getMessage(), __METHOD__ );
            // a copy that is still a draft, or whose state cannot be read, does not keep the row bound to it
            if ( !$kept( $this->versionStatus( $objectID, $newNo ) ) )
                $this->resetRow( $row );
        }
    }

    /** The row as before the acceptance: no new version, no reviewer. */
    protected function resetRow( expAiTranslationReview $row )
    {
        $row->setAttribute( 'result_version', 0 );
        $row->setAttribute( 'reviewer_id', 0 );
        $row->store();
    }
}
