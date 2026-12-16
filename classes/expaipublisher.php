<?php
/**
 * File containing the expAiPublisher class.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * What the editor does with the drafts the assistant wrote: keep them ("Save as drafts"), send them ("Send for
 * approval": the regular content/publish operation as the editor, so a pre-publish approval workflow holds them
 * as pending, else they are published), or discard them. Only the editor's own drafts that are in the log.
 */
class expAiPublisher
{
    /**
     * The log entry, its object and version, when the current user may act on them.
     * @return array( expAiDraftLog, eZContentObject, eZContentObjectVersion )
     * @throws expAiException
     */
    public static function load( $objectID, $versionNumber )
    {
        $user = eZUser::currentUser();
        $log = expAiDraftLog::fetchByVersion( (int) $objectID, (int) $versionNumber );
        $object = expAiObjects::fetch( (int) $objectID );
        $version = $object ? $object->version( (int) $versionNumber ) : null;
        if ( !$log || !$object || !$version || (int) $log->attribute( 'user_id' ) !== (int) $user->attribute( 'contentobject_id' ) )
            throw new expAiException( 'This draft was not written for you by Exponential Intelligence.' );
        if ( (int) $version->attribute( 'creator_id' ) !== (int) $user->attribute( 'contentobject_id' ) )
            throw new expAiException( 'This draft belongs to another user.' );
        return array( $log, $object, $version );
    }

    /**
     * #389 after "Send for approval", "Save as drafts" or Discard: a thread that says "To review" because of the drafts
     * it wrote goes back to its resting state once none of its drafts waits for a decision any more (each one was
     * published, sent for approval, kept or removed). A thread with staged Vector changes or a proposed plan stays
     * in review (expAiThread::restingState()).
     * @param array $pairs list of array( object id, version ) that were decided
     * @return int threads changed
     */
    public static function settleThreads( array $pairs )
    {
        if ( !class_exists( 'expAiThread' ) || !expAiThread::available() )
            return 0;
        $threadIDs = array();
        foreach ( $pairs as $pair )
        {
            $log = expAiDraftLog::fetchByVersion( (int) $pair[0], (int) $pair[1] );
            if ( $log && (int) $log->attribute( 'thread_id' ) > 0 )
                $threadIDs[(int) $log->attribute( 'thread_id' )] = true;
        }
        $changed = 0;
        foreach ( array_keys( $threadIDs ) as $threadID )
        {
            $thread = expAiThread::fetchByID( $threadID );
            if ( !$thread || $thread->attribute( 'state' ) !== 'review' )
                continue;
            $waiting = false;
            foreach ( (array) eZPersistentObject::fetchObjectList( expAiDraftLog::definition(), null,
                          array( 'thread_id' => $threadID, 'status' => expAiDraftLog::STATUS_DRAFT ) ) as $open )
            {
                $object = expAiObjects::fetch( (int) $open->attribute( 'contentobject_id' ) );
                $version = $object ? $object->version( (int) $open->attribute( 'version' ) ) : null;
                if ( $version && (int) $version->attribute( 'status' ) === eZContentObjectVersion::STATUS_DRAFT )
                {
                    $waiting = true;
                    break;
                }
            }
            if ( $waiting )
                continue;
            if ( $thread->setState( $thread->restingState() ) )
            {
                $thread->touch();
                $thread->store();
                $changed++;
            }
        }
        return $changed;
    }

    /** @return bool the current user may edit (and so publish or discard) this version */
    public static function canAct( eZContentObject $object, eZContentObjectVersion $version )
    {
        return (bool) $object->editAccess( $version ) || ( (int) $object->attribute( 'status' ) === eZContentObject::STATUS_DRAFT && $object->draftCreateAccess() );
    }

    /** @return array result for the panel */
    public static function keep( $objectID, $versionNumber )
    {
        list( $log, $object, $version ) = self::load( $objectID, $versionNumber );
        if ( (int) $version->attribute( 'status' ) === eZContentObjectVersion::STATUS_DRAFT && $log->attribute( 'status' ) === expAiDraftLog::STATUS_DRAFT )
            $log->setStatus( expAiDraftLog::STATUS_KEPT );
        return array( 'status' => $log->attribute( 'status' ) );
    }

    /**
     * "Send for approval": the publish operation as the current user.
     * @return array status (published, pending, draft), approval (what the check expected), url
     * @throws expAiException
     */
    public static function send( $objectID, $versionNumber )
    {
        list( $log, $object, $version ) = self::load( $objectID, $versionNumber );
        if ( (int) $version->attribute( 'status' ) !== eZContentObjectVersion::STATUS_DRAFT )
            throw new expAiException( 'This version is no longer a draft.' );
        if ( !self::canAct( $object, $version ) )
            throw new expAiException( 'You may not publish this draft.' );
        $writer = new expAiContentWriter();
        $missing = $writer->missingRequired( $object, $version );
        if ( $missing )
            throw new expAiException( 'Required fields are empty: %fields. Open the draft in the edit form to complete it.', '', 0,
                                      array( '%fields' => implode( ', ', $missing ) ) );
        $expected = expAiApprovalCheck::check( $object, $version );

        $status = self::runPublish( $objectID, $versionNumber );
        $url = '';
        if ( $status === eZContentObjectVersion::STATUS_PUBLISHED )
        {
            $log->setStatus( expAiDraftLog::STATUS_PUBLISHED );
            $object = expAiObjects::fetch( (int) $objectID );
            $main = $object ? $object->mainNode() : null;
            $url = $main ? 'content/view/full/' . (int) $main->attribute( 'node_id' ) : '';
            $result = 'published';
        }
        elseif ( $status === eZContentObjectVersion::STATUS_PENDING )
        {
            $log->setStatus( expAiDraftLog::STATUS_PENDING );
            $result = 'pending';
        }
        else
            $result = 'draft';
        return array( 'status' => $result, 'approval' => $expected, 'url' => $url );
    }

    /**
     * Removes the draft (as the edit form's Discard does: the version, and a never published object with it).
     * @return array
     */
    public static function discard( $objectID, $versionNumber )
    {
        list( $log, $object, $version ) = self::load( $objectID, $versionNumber );
        if ( !in_array( (int) $version->attribute( 'status' ), array( eZContentObjectVersion::STATUS_DRAFT, eZContentObjectVersion::STATUS_INTERNAL_DRAFT ), true ) )
            throw new expAiException( 'This version is no longer a draft.' );
        if ( !self::canAct( $object, $version ) )
            throw new expAiException( 'You may not remove this draft.' );
        $db = eZDB::instance();
        $db->begin();
        try
        {
            self::removeVersion( $object, $version );
            $db->commit();
        }
        catch ( Throwable $e )
        {
            if ( $db->transactionCounter() > 0 )
                $db->rollback();
            throw $e;
        }
        $log->setStatus( expAiDraftLog::STATUS_DISCARDED );
        return array( 'status' => expAiDraftLog::STATUS_DISCARDED );
    }

    /**
     * The publish operation as the current user, with asynchronous publishing off for this call, so a workflow that
     * holds the version leaves it pending at once instead of in the publishing queue.
     * @return int the version's status afterwards (eZContentObjectVersion::STATUS_*), -1 when it is gone
     */
    public static function runPublish( $objectID, $versionNumber )
    {
        $behaviour = new ezpContentPublishingBehaviour();
        $behaviour->isTemporary = true;
        $behaviour->disableAsynchronousPublishing = true;
        ezpContentPublishingBehaviour::setBehaviour( $behaviour );
        eZOperationHandler::execute( 'content', 'publish', array( 'object_id' => (int) $objectID, 'version' => (int) $versionNumber ) );

        $fresh = eZContentObjectVersion::fetchVersion( (int) $versionNumber, (int) $objectID );
        return $fresh ? (int) $fresh->attribute( 'status' ) : -1;
    }

    /**
     * Removes a draft version as the edit form's Discard does, with one audit record of the removal instead of the
     * purge records of the kernel. The caller checks the right to do so and holds the transaction.
     */
    public static function removeVersion( eZContentObject $object, eZContentObjectVersion $version )
    {
        $auditVersion = array( 'version' => (int) $version->attribute( 'version' ), 'status' => (int) $version->attribute( 'status' ),
                               'language' => (string) $version->initialLanguageCode() );
        $name = (string) $object->attribute( 'name' );
        // the field marks of a draft that never joined the object's line would otherwise count for later versions
        if ( class_exists( 'expAiFieldProvenance' ) && !expAiFieldProvenance::inLine( $auditVersion['status'] ) )
            expAiFieldProvenance::forgetVersion( (int) $object->attribute( 'id' ), $auditVersion['version'] );
        if ( !class_exists( 'expAuditHook' ) )
        {
            $version->removeThis();
            return;
        }
        expAuditHook::muted( 'content.object.purge', function () use ( $version ) { $version->removeThis(); } );
        expAuditHook::emit( 'content.version.remove', array(
            'object' => array( 'type' => 'version', 'id' => (string) $auditVersion['version'], 'object_id' => (int) $object->attribute( 'id' ),
                               'name' => $name !== '' ? $name : null ),
            'before' => array( 'versions' => array( $auditVersion ), 'discard' => true ) ) );
    }

    /** Prefix of the site data row that records that a page of the assistant was shown once. */
    const RELEASED_MARK = 'expai-page-released-';

    /**
     * Releases a page the assistant wrote hidden: the kernel's hide operation on the page node as the current user,
     * the same operation as "Reveal" in the administration interface. It shows the node and the tree below it; the
     * layouts package then publishes the layout draft attached to the page and enables its rule. A workflow on the
     * operation (pre_hide) may hold it: the tree stays hidden and the layout a draft.
     * The kernel operation toggles the node, so the check that the page is still hidden and the operation run under
     * one lock per node: a second request (a double click) waits and is then refused as already visible.
     * @return array state (released: the tree is visible; hidden_above: the page is shown, but a location above it is
     *               hidden; pending: a workflow holds the operation; cancelled: a workflow refused it), node_id, url,
     *               layouts_waiting (rules in the tree that still wait for their layout: the layout is to be
     *               published in the layout editor)
     * @throws expAiException when the node is not a hidden page of the assistant, the user may not show it, or a
     *                        background job is changing that part of the tree
     */
    public static function release( $pageNodeID )
    {
        $pageNodeID = (int) $pageNodeID;
        return self::locked( $pageNodeID, function () use ( $pageNodeID )
        {
            $node = self::hiddenPage( $pageNodeID );
            if ( !$node->canHide() )
                throw new expAiException( 'You may not show node %id.', '', 403, array( '%id' => $pageNodeID ) );
            self::refuseWhileJobRuns( $pageNodeID );

            $status = eZModuleOperationInfo::STATUS_CONTINUE;
            if ( eZOperationHandler::operationIsAvailable( 'content_hide' ) )
            {
                $operation = eZOperationHandler::execute( 'content', 'hide', array( 'node_id' => $pageNodeID ), null, true );
                if ( is_array( $operation ) && isset( $operation['status'] ) )
                    $status = (int) $operation['status'];
            }
            else
                eZContentOperationCollection::changeHideStatus( $pageNodeID );

            eZContentObject::clearCache( array( (int) $node->attribute( 'contentobject_id' ) ) );
            $fresh = eZContentObjectTreeNode::fetch( $pageNodeID );
            if ( !$fresh instanceof eZContentObjectTreeNode )
                throw new expAiException( 'Node %id is gone.', '', 409, array( '%id' => $pageNodeID ) );
            if ( (int) $fresh->attribute( 'is_hidden' ) !== 0 )
            {
                if ( $status === eZModuleOperationInfo::STATUS_CANCELLED )
                    $state = 'cancelled';
                elseif ( in_array( $status, array( eZModuleOperationInfo::STATUS_HALTED, eZModuleOperationInfo::STATUS_QUEUED,
                                                   eZModuleOperationInfo::STATUS_REPEAT ), true ) )
                    $state = 'pending';
                else
                    throw new expAiException( 'Node %id was not shown.', '', 500, array( '%id' => $pageNodeID ) );
            }
            else
            {
                self::markReleased( (int) $fresh->attribute( 'contentobject_id' ) );
                $state = (int) $fresh->attribute( 'is_invisible' ) === 0 ? 'released' : 'hidden_above';
            }
            return array( 'state' => $state, 'node_id' => $pageNodeID, 'url' => 'content/view/full/' . $pageNodeID,
                          'layouts_waiting' => count( self::ownWaitingRules( self::treeNodeIDs( $fresh ) ) ) );
        } );
    }

    /**
     * Discards a page the assistant wrote that was never released: the page node and the tree below it go to the
     * trash through the kernel's delete operation as the current user, the waiting rules that belong only to the
     * tree are removed, and the layout draft the assistant wrote for the page is removed when nothing else waits for
     * it. A layout draft the assistant did not write for this page is kept; only the waiting rule goes.
     * A page that was ever shown (also when it was hidden again by hand), whose layout was published, or with an
     * enabled rule in its tree is refused. So is a page whose tree changed after the assistant's last write: the
     * marks above miss the ways that show a node without the hide operation, so the tree's own record is checked too.
     * @return array status (discarded), node_id, objects (ids moved to the trash), rules (ids removed), layouts
     *               (draft ids removed), rules_kept (waiting rules in the tree that also target something else or
     *               have conditions; left as they are), error (only when the tree is in the trash but the layout part
     *               could not be removed: the message; rules and layouts are then empty)
     * @throws expAiException when the node is not a hidden page of the assistant, the page was released, the user
     *                        may not remove the tree or the layout draft, or a background job is changing that part
     *                        of the tree
     */
    public static function discardPage( $pageNodeID )
    {
        $pageNodeID = (int) $pageNodeID;
        return self::locked( $pageNodeID, function () use ( $pageNodeID )
        {
            $node = self::hiddenPage( $pageNodeID );
            if ( !$node->canRemove() )
                throw new expAiException( 'You may not remove node %id.', '', 403, array( '%id' => $pageNodeID ) );
            $info = eZContentObjectTreeNode::subtreeRemovalInformation( array( $pageNodeID ) );
            if ( !is_array( $info ) || empty( $info['can_remove_all'] ) )
                throw new expAiException( 'You may not remove every item below node %id.', '', 403, array( '%id' => $pageNodeID ) );
            if ( empty( $info['move_to_trash'] ) )
                throw new expAiException( 'Node %id cannot be moved to the trash.', '', 409, array( '%id' => $pageNodeID ) );
            self::refuseWhileJobRuns( $pageNodeID );

            // everything about the layout is decided before anything is removed
            $pageObjectID = (int) $node->attribute( 'contentobject_id' );
            $nodeIDs = self::treeNodeIDs( $node );
            $ownLayout = self::pageLayout( $node );
            if ( self::releasedOnce( $pageObjectID, $nodeIDs, $ownLayout ) )
                throw new expAiException( 'The page of node %id was released once; it is not discarded this way.', '', 409,
                                          array( '%id' => $pageNodeID ) );
            if ( self::changedOutside( $node, $nodeIDs ) )
                throw new expAiException( 'The page of node %id was changed after the assistant wrote it (shown and hidden again, or content published into it); it is not discarded this way.',
                                          '', 409, array( '%id' => $pageNodeID ) );
            $rules = self::ownWaitingRules( $nodeIDs );
            $ruleIDs = array_map( function ( $rule ) { return (int) $rule->attribute( 'id' ); }, $rules );
            $keptRules = array_values( array_diff( array_keys( self::waitingRulesIn( $nodeIDs ) ), $ruleIDs ) );
            $draft = null;
            if ( $ownLayout && (int) $ownLayout->attribute( 'status' ) !== 2 )
            {
                // the draft goes only when no rule outside the removed ones still waits for it
                $others = array_filter( expLayoutsRuleActivation::waitingRules( (string) $ownLayout->attribute( 'identifier' ) ),
                                        function ( $rule ) use ( $ruleIDs ) { return !in_array( (int) $rule->attribute( 'id' ), $ruleIDs, true ); } );
                if ( !$others )
                    $draft = $ownLayout;
            }
            if ( ( $rules || $draft ) && !expLayoutsLanguageAccess::canEditLayout( 'explayouts', $draft ) )
                throw new expAiException( 'You may not remove the layout draft of node %id: the policy explayouts/edit is missing.', '', 403,
                                          array( '%id' => $pageNodeID ) );

            $db = eZDB::instance();
            $objectIDs = array_map( 'intval', array_column( (array) $db->arrayQuery( 'SELECT DISTINCT contentobject_id FROM ezcontentobject_tree WHERE '
                . $db->generateSQLINStatement( $nodeIDs, 'node_id', false, true, 'int' ) ), 'contentobject_id' ) );

            if ( eZOperationHandler::operationIsAvailable( 'content_delete' ) )
                eZOperationHandler::execute( 'content', 'delete', array( 'node_id_list' => array( $pageNodeID ), 'move_to_trash' => true ), null, true );
            else
                eZContentOperationCollection::deleteObject( array( $pageNodeID ), true );
            eZContentObject::clearCache( $objectIDs );
            if ( eZContentObjectTreeNode::fetch( $pageNodeID ) instanceof eZContentObjectTreeNode )
                throw new expAiException( 'Node %id was not removed (a workflow held it); its layout draft is left as it is.', '', 409,
                                          array( '%id' => $pageNodeID ) );

            // an object that keeps a location outside the removed tree is not in the trash: its log stays as it is
            if ( $objectIDs )
            {
                $left = array_map( 'intval', array_column( (array) $db->arrayQuery( 'SELECT DISTINCT contentobject_id FROM ezcontentobject_tree WHERE '
                    . $db->generateSQLINStatement( $objectIDs, 'contentobject_id', false, true, 'int' ) ), 'contentobject_id' ) );
                $objectIDs = array_values( array_diff( $objectIDs, $left ) );
            }

            // the tree is in the trash: the log says so before the layout part, which may still fail
            if ( $objectIDs )
                foreach ( (array) eZPersistentObject::fetchObjectList( expAiDraftLog::definition(), null,
                              array( 'contentobject_id' => array( $objectIDs ),
                                     'status' => array( array( expAiDraftLog::STATUS_DRAFT, expAiDraftLog::STATUS_KEPT,
                                                               expAiDraftLog::STATUS_PENDING, expAiDraftLog::STATUS_PUBLISHED ) ) ) ) as $log )
                    $log->setStatus( expAiDraftLog::STATUS_DISCARDED );

            $result = array( 'status' => expAiDraftLog::STATUS_DISCARDED, 'node_id' => $pageNodeID, 'objects' => $objectIDs,
                             'rules' => array(), 'layouts' => array(), 'rules_kept' => $keptRules );
            try
            {
                list( $result['rules'], $result['layouts'] ) = self::removeLayoutPart( $ruleIDs, $draft );
            }
            catch ( Throwable $e )
            {
                eZDebug::writeError( "Node $pageNodeID: the tree is in the trash, the layout part failed: " . get_class( $e ) . ': ' . $e->getMessage(), __METHOD__ );
                $result['error'] = 'The page is in the trash, but its layout draft and waiting rule could not be removed: ' . $e->getMessage();
            }
            return $result;
        } );
    }

    /**
     * Removes the waiting rules and the layout draft in one transaction.
     * @return array( int[] rule ids removed, int[] layout ids removed )
     */
    protected static function removeLayoutPart( array $ruleIDs, ?expLayoutsLayout $draft )
    {
        $rules = array();
        $layouts = array();
        $db = eZDB::instance();
        $db->begin();
        try
        {
            $ruleService = new expLayoutsCoreRuleService();
            foreach ( $ruleIDs as $ruleID )
                if ( $ruleService->delete( $ruleID ) )
                    $rules[] = (int) $ruleID;
            if ( $draft && ( new expLayoutsCoreLayoutService() )->delete( (int) $draft->attribute( 'id' ) ) )
                $layouts[] = (int) $draft->attribute( 'id' );
            $db->commit();
        }
        catch ( Throwable $e )
        {
            if ( $db->transactionCounter() > 0 )
                $db->rollback();
            throw $e;
        }
        return array( $rules, $layouts );
    }

    /**
     * Listener of the kernel event content/hide (site.ini [Event] Listeners[]): showing the page node of the
     * assistant in any way (the administration interface, a reviewed release) records that the page was released,
     * so it is never discarded as unreleased later. Never throws into the operation.
     */
    public static function nodeShown( $nodeID, $hidden )
    {
        if ( $hidden !== false )
            return;
        try
        {
            $node = eZContentObjectTreeNode::fetch( (int) $nodeID );
            $object = $node instanceof eZContentObjectTreeNode ? $node->object() : null;
            if ( $object instanceof eZContentObject && (int) $node->attribute( 'is_hidden' ) === 0
                 && strpos( (string) $object->attribute( 'remote_id' ), expAiPageTree::PAGE_PREFIX ) === 0 )
                self::markReleased( (int) $object->attribute( 'id' ) );
        }
        catch ( Throwable $e )
        {
            eZDebug::writeError( get_class( $e ) . ': ' . $e->getMessage(), __METHOD__ );
        }
    }

    /** Records that the page object was shown once. */
    protected static function markReleased( $objectID )
    {
        if ( !eZSiteData::fetchByName( self::RELEASED_MARK . (int) $objectID ) )
            eZSiteData::createNew( self::RELEASED_MARK . (int) $objectID, (string) time() );
    }

    /**
     * Whether the page was released once: it was shown (site data mark), the layout written for it was published,
     * or a rule in the tree is enabled or waits for a layout that has a published version.
     */
    protected static function releasedOnce( $pageObjectID, array $nodeIDs, ?expLayoutsLayout $ownLayout )
    {
        if ( eZSiteData::fetchByName( self::RELEASED_MARK . (int) $pageObjectID ) )
            return true;
        if ( !class_exists( 'expLayoutsRuleTarget' ) )
            return false;
        if ( $ownLayout && expLayoutsLayout::fetchByIdentifier( (string) $ownLayout->attribute( 'identifier' ), 2 ) )
            return true;
        foreach ( self::rulesIn( $nodeIDs ) as $rule )
        {
            if ( (int) $rule->attribute( 'enabled' ) !== 0 )
                return true;
            $identifier = (string) $rule->attribute( 'activate_with_layout' );
            if ( $identifier !== '' && expLayoutsLayout::fetchByIdentifier( $identifier, 2 ) )
                return true;
        }
        return false;
    }

    /**
     * Whether the tree was changed by something else than the assistant after it was written. Showing or hiding a node
     * (in any way, also without the hide operation) and every publication below the page stamp the page node's
     * modified_subnode; each write of the assistant logs a draft log row after its publication. A stamp younger than
     * the newest row of the tree's objects, or an object version published without a row, means a change from
     * outside: the page may have been visible, or holds someone else's work.
     */
    protected static function changedOutside( eZContentObjectTreeNode $node, array $nodeIDs )
    {
        $db = eZDB::instance();
        $rows = $db->arrayQuery( 'SELECT modified_subnode FROM ezcontentobject_tree WHERE node_id = ' . (int) $node->attribute( 'node_id' ) );
        $stamp = $rows ? (int) $rows[0]['modified_subnode'] : 0;
        $objects = $db->arrayQuery( 'SELECT DISTINCT t.contentobject_id, o.current_version FROM ezcontentobject_tree t, ezcontentobject o WHERE o.id = t.contentobject_id AND '
            . $db->generateSQLINStatement( $nodeIDs, 't.node_id', false, true, 'int' ) );
        $newest = 0;
        foreach ( (array) $objects as $row )
        {
            $logged = false;
            foreach ( (array) eZPersistentObject::fetchObjectList( expAiDraftLog::definition(), null,
                          array( 'contentobject_id' => (int) $row['contentobject_id'] ) ) as $log )
            {
                $newest = max( $newest, (int) $log->attribute( 'created' ) );
                if ( (int) $log->attribute( 'version' ) === (int) $row['current_version'] )
                    $logged = true;
            }
            if ( !$logged )
                return true;
        }
        return $stamp > $newest;
    }

    /**
     * The layout the assistant wrote for this page: the layout of the applied layout change whose key the page's
     * remote id carries, found through the draft log of the page object.
     * @return expLayoutsLayout|null
     */
    protected static function pageLayout( eZContentObjectTreeNode $node )
    {
        if ( !class_exists( 'expLayoutsLayout' ) || !class_exists( 'expAiChange' ) )
            return null;
        $object = $node->object();
        $key = substr( (string) $object->attribute( 'remote_id' ), strlen( expAiPageTree::PAGE_PREFIX ) );
        $changeIDs = array();
        foreach ( (array) eZPersistentObject::fetchObjectList( expAiDraftLog::definition(), null,
                      array( 'contentobject_id' => (int) $object->attribute( 'id' ) ) ) as $log )
            if ( (int) $log->attribute( 'change_id' ) > 0 )
                $changeIDs[(int) $log->attribute( 'change_id' )] = true;
        foreach ( array_keys( $changeIDs ) as $changeID )
        {
            $change = expAiChange::fetchByID( $changeID );
            if ( !$change instanceof expAiChange || !expAiLayoutChange::isLayout( $change ) || (string) $change->attribute( 'new_key' ) !== $key
                 || (string) $change->attribute( 'decision' ) !== 'applied' || (int) $change->attribute( 'applied_version' ) <= 0 )
                continue;
            $layout = expLayoutsLayout::fetch( (int) $change->attribute( 'applied_version' ) );
            if ( $layout instanceof expLayoutsLayout )
                return $layout;
        }
        return null;
    }

    /**
     * Runs $work under a lock of the page node, shared by release and discard.
     * @throws expAiException when the lock cannot be taken
     */
    protected static function locked( $pageNodeID, callable $work )
    {
        $mutex = new eZMutex( 'expai-page-node-' . (int) $pageNodeID );
        if ( !$mutex->lock() )
            throw new expAiException( 'Node %id is locked; try again.', '', 409, array( '%id' => (int) $pageNodeID ) );
        try
        {
            return $work();
        }
        finally
        {
            $mutex->unlock();
        }
    }

    /**
     * Refuses while a background content job changes the part of the tree the node lies in (the same lock the
     * administration interface checks before a synchronous change).
     * @throws expAiException
     */
    protected static function refuseWhileJobRuns( $pageNodeID )
    {
        if ( !class_exists( 'expContentJobLock' ) )
            return;
        try
        {
            $holder = expContentJobLock::checkNodes( array( (int) $pageNodeID ) );
        }
        catch ( Exception $e )
        {
            eZDebug::writeError( 'Content jobs: ' . $e->getMessage(), __METHOD__ );
            $holder = false;
        }
        if ( $holder )
            throw new expAiException( 'A background job is changing the content tree at node %id. Try again when the job is done.', '', 409,
                                      array( '%id' => (int) $pageNodeID ) );
    }

    /**
     * The main node of a page object the assistant wrote (expAiPageTree::isPreparedObject()) while it is hidden.
     * @throws expAiException
     */
    protected static function hiddenPage( $pageNodeID )
    {
        $node = eZContentObjectTreeNode::fetch( (int) $pageNodeID );
        if ( !$node instanceof eZContentObjectTreeNode || !$node->canRead() )
            throw new expAiException( 'Node %id does not exist or you may not read it.', '', 404, array( '%id' => (int) $pageNodeID ) );
        $object = $node->object();
        if ( !$object instanceof eZContentObject || !expAiPageTree::isPreparedObject( $object )
             || (int) $object->attribute( 'main_node_id' ) !== (int) $pageNodeID )
            throw new expAiException( 'Node %id is not a page written by Exponential Intelligence.', '', 409, array( '%id' => (int) $pageNodeID ) );
        if ( (int) $node->attribute( 'is_hidden' ) !== 1 )
            throw new expAiException( 'The page of node %id is already visible.', '', 409, array( '%id' => (int) $pageNodeID ) );
        return $node;
    }

    /** @return int[] the node ids of the subtree of $node, itself included */
    protected static function treeNodeIDs( eZContentObjectTreeNode $node )
    {
        $db = eZDB::instance();
        $path = $db->escapeString( (string) $node->attribute( 'path_string' ) );
        return array_map( 'intval', array_column( (array) $db->arrayQuery(
            "SELECT node_id FROM ezcontentobject_tree WHERE path_string LIKE '$path%'" ), 'node_id' ) );
    }

    /** @return expLayoutsRule[] rule id => every rule with a node target among $nodeIDs */
    protected static function rulesIn( array $nodeIDs )
    {
        if ( !class_exists( 'expLayoutsRuleTarget' ) )
            return array();
        $rules = array();
        foreach ( $nodeIDs as $nodeID )
            foreach ( expLayoutsRuleTarget::fetchByTarget( 'node', (string) $nodeID ) as $target )
            {
                $id = (int) $target->attribute( 'rule_id' );
                if ( isset( $rules[$id] ) )
                    continue;
                $rule = expLayoutsRule::fetch( $id );
                if ( $rule instanceof expLayoutsRule )
                    $rules[$id] = $rule;
            }
        ksort( $rules );
        return $rules;
    }

    /** @return expLayoutsRule[] rule id => the disabled rules in rulesIn() that wait for a layout */
    protected static function waitingRulesIn( array $nodeIDs )
    {
        return array_filter( self::rulesIn( $nodeIDs ), function ( $rule ) {
            return (int) $rule->attribute( 'enabled' ) === 0 && (string) $rule->attribute( 'activate_with_layout' ) !== '';
        } );
    }

    /**
     * @return expLayoutsRule[] the waiting rules whose targets are all nodes among $nodeIDs and that have no
     *                          condition: the rules that belong to the tree alone
     */
    protected static function ownWaitingRules( array $nodeIDs )
    {
        if ( !class_exists( 'expLayoutsRuleActivation' ) || !class_exists( 'expLayoutsCoreRuleService' ) )
            return array();
        $own = array();
        foreach ( self::waitingRulesIn( $nodeIDs ) as $rule )
        {
            // a rule that also targets something outside the page, or has a condition, is not the page's own
            if ( $rule->conditions() || count( $rule->targets() ) !== count( array_intersect( expLayoutsRuleActivation::nodeTargets( $rule ), $nodeIDs ) ) )
                continue;
            $own[] = $rule;
        }
        return $own;
    }
}
