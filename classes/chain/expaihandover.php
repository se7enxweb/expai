<?php
/**
 * File containing the expAiHandOver class.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * The hand-over of a landing page: what the editor sees when the chain of a page plan has finished. The page tree
 * (page object, containers, entries) with an edit and a preview link each, the layout draft with a preview per
 * language, the web sources, the open points, the cost, and the two decisions "Release page" and "Discard page"
 * (expAiPublisher::release() and discardPage()).
 *
 * build() is a pure function of the collected facts; collect() reads them from the run, the objects and the layout.
 * The thread gets a short event (announce()); the full summary is read when the editor opens it, so the state of
 * the page (still hidden, released, discarded) is always the current one.
 */
class expAiHandOver
{
    /** The chain of a page plan the accept flow starts. */
    const CHAIN = 'landing_page';

    /** The thread event the chain end writes. */
    const EVENT = 'handover';

    /**
     * The hand-over events of a thread, newest first, for the thread view: run id, page node, the short text. The summary
     * itself is read when the editor opens one (expaivector::handover), so it shows the page as it is now.
     *
     * @return array[] run_id, page_node_id, text, created
     */
    public static function events( $threadID, $limit = 5 )
    {
        $rows = (array) eZPersistentObject::fetchObjectList( expAiThreadEvent::definition(), null,
            array( 'thread_id' => (int) $threadID, 'kind' => self::EVENT ), array( 'id' => 'desc' ),
            array( 'offset' => 0, 'length' => max( 1, (int) $limit ) ) );
        $out = array();
        $seen = array();
        foreach ( $rows as $row )
        {
            $payload = $row->payload();
            $runID = isset( $payload['run_id'] ) ? (int) $payload['run_id'] : (int) $row->attribute( 'run_id' );
            // one card per run: a run that handed over again shows its newest event
            if ( !$runID || isset( $seen[$runID] ) )
                continue;
            $seen[$runID] = true;
            $out[] = array( 'run_id' => $runID, 'page_node_id' => isset( $payload['page_node_id'] ) ? (int) $payload['page_node_id'] : 0,
                            'text' => isset( $payload['text'] ) ? (string) $payload['text'] : '', 'created' => (int) $row->attribute( 'created' ) );
        }
        return $out;
    }

    /** @var int the length a name is cut to in the summary */
    const NAME_LENGTH = 80;

    /**
     * The summary of a hand-over from collected facts. No database, no model.
     *
     * @param array $facts run_id, page_node_id, hidden (bool: the page node is still hidden), objects (list of object_id,
     *                     node_id, path, name, class), layout (layout_id, status, preview, languages: main language
     *                     first), sources, open_points, flags, cost, thread_cost, rejection
     * @return array page, tree (list of role page|container|entry, depth, object_id, node_id, name, class, edit,
     *               preview), layout (layout_id, previews: list of language, url), sources, open_points, flags, cost,
     *               thread_cost, rejection, hidden, actions (list of action, label; empty when the page is not hidden any more)
     */
    public static function build( array $facts )
    {
        $rows = isset( $facts['objects'] ) ? array_values( (array) $facts['objects'] ) : array();
        $paths = array();
        foreach ( $rows as $row )
            $paths[] = isset( $row['path'] ) ? (string) $row['path'] : '';
        $tree = array();
        foreach ( $rows as $index => $row )
        {
            $path = $paths[$index];
            $tree[] = array( 'role' => self::role( $path, $paths ), 'depth' => $path === '' ? 0 : substr_count( $path, '-' ) + 1,
                             'object_id' => (int) $row['object_id'], 'node_id' => (int) $row['node_id'],
                             'name' => expAiText::cut( (string) ( isset( $row['name'] ) ? $row['name'] : '' ), self::NAME_LENGTH ),
                             'class' => isset( $row['class'] ) ? (string) $row['class'] : '',
                             'edit' => 'content/edit/' . (int) $row['object_id'], 'preview' => 'content/view/full/' . (int) $row['node_id'] );
        }
        $layout = isset( $facts['layout'] ) ? (array) $facts['layout'] : array();
        $layoutID = isset( $layout['layout_id'] ) ? (int) $layout['layout_id'] : 0;
        $previews = array();
        if ( $layoutID > 0 )
        {
            $status = isset( $layout['status'] ) ? (int) $layout['status'] : 1;
            $base = isset( $layout['preview'] ) && $layout['preview'] !== '' ? (string) $layout['preview'] : 'explayouts/layout_preview/' . $layoutID . '/' . $status;
            foreach ( isset( $layout['languages'] ) ? array_values( array_unique( array_map( 'strval', (array) $layout['languages'] ) ) ) : array() as $index => $language )
                // the main language is the preview without a language parameter
                $previews[] = array( 'language' => $language, 'url' => $index === 0 ? $base : $base . '/(language)/' . $language );
        }
        $hidden = !empty( $facts['hidden'] );
        return array( 'run_id' => isset( $facts['run_id'] ) ? (int) $facts['run_id'] : 0,
                      'page_node_id' => isset( $facts['page_node_id'] ) ? (int) $facts['page_node_id'] : 0,
                      'hidden' => $hidden, 'tree' => $tree,
                      'layout' => array( 'layout_id' => $layoutID, 'previews' => $previews ),
                      'sources' => isset( $facts['sources'] ) ? array_values( (array) $facts['sources'] ) : array(),
                      'open_points' => self::strings( isset( $facts['open_points'] ) ? $facts['open_points'] : array() ),
                      'flags' => self::strings( isset( $facts['flags'] ) ? $facts['flags'] : array() ),
                      'cost' => isset( $facts['cost'] ) ? (string) $facts['cost'] : '',
                      'thread_cost' => isset( $facts['thread_cost'] ) ? (string) $facts['thread_cost'] : '',
                      'rejection' => isset( $facts['rejection'] ) ? (string) $facts['rejection'] : '',
                      'actions' => $hidden ? array( array( 'action' => 'release', 'label' => ezpI18n::tr( 'extension/expai/chain', 'Release page' ) ),
                                                    array( 'action' => 'discard', 'label' => ezpI18n::tr( 'extension/expai/chain', 'Discard page' ) ) )
                                           : array() );
    }

    /**
     * page for the root, container for an object that has objects below it, entry for the others.
     * @param string[] $paths the paths of all objects ('' is the page, '1-2' the second child of the first)
     */
    protected static function role( $path, array $paths )
    {
        if ( $path === '' )
            return 'page';
        foreach ( $paths as $other )
            if ( strpos( $other, $path . '-' ) === 0 )
                return 'container';
        return 'entry';
    }

    /** @return string[] non-empty strings of a list */
    protected static function strings( $list )
    {
        return array_values( array_filter( array_map( function ( $s ) { return trim( (string) $s ); }, is_array( $list ) ? $list : array() ),
                                           function ( $s ) { return $s !== ''; } ) );
    }

    /**
     * The facts of the hand-over of a run, read from the database.
     * @return array the input of build()
     */
    public static function collect( expAiChainRun $run )
    {
        $subject = expAiChainPageSubject::of( $run );
        $pageNodeID = (int) $run->attribute( 'node_id' );
        $node = $pageNodeID > 0 ? eZContentObjectTreeNode::fetch( $pageNodeID ) : null;
        $rows = array();
        $sources = array();
        foreach ( isset( $subject['drafts'] ) ? (array) $subject['drafts'] : array() as $draft )
        {
            $object = expAiObjects::fetch( (int) $draft['object_id'] );
            if ( !$object instanceof eZContentObject )
                continue;
            $rows[] = array( 'object_id' => (int) $draft['object_id'], 'node_id' => (int) $draft['node_id'], 'path' => (string) $draft['path'],
                             'name' => (string) $object->attribute( 'name' ), 'class' => (string) $object->attribute( 'class_identifier' ) );
            $log = expAiDraftLog::fetchByVersion( (int) $draft['object_id'], (int) $draft['version'] );
            foreach ( $log ? $log->sourceList() : array() as $source )
                $sources[$source['url']] = $source;
        }
        $layout = array();
        $layoutID = isset( $subject['layout_id'] ) ? (int) $subject['layout_id'] : 0;
        $draft = $layoutID > 0 && class_exists( 'expLayoutsLayout' ) ? expLayoutsLayout::fetch( $layoutID ) : null;
        if ( $draft instanceof expLayoutsLayout )
        {
            $main = (string) $draft->mainLanguageCode();
            $languages = array( $main );
            // a language is offered when the layout has all its translations
            foreach ( isset( $subject['languages'] ) && $subject['languages'] ? (array) $subject['languages'] : eZContentLanguage::fetchLocaleList() as $language )
                if ( $language !== $main && !expAiChainLayoutTranslator::pendingFields( $draft, $language ) )
                    $languages[] = (string) $language;
            $layout = array( 'layout_id' => $layoutID, 'status' => (int) $draft->attribute( 'status' ), 'preview' => isset( $subject['preview'] ) ? (string) $subject['preview'] : '',
                             'languages' => $languages );
        }
        $thread = !empty( $subject['thread_id'] ) ? expAiThread::fetchByID( (int) $subject['thread_id'] ) : null;
        $openPoints = array();
        if ( $thread instanceof expAiThread )
        {
            $plan = expAiChangeStager::approvedPlan( $thread );
            $estimate = $plan ? $plan->estimate() : array();
            $meta = isset( $estimate['meta'] ) ? (array) $estimate['meta'] : array();
            $openPoints = isset( $meta['open_points'] ) ? (array) $meta['open_points'] : array();
            foreach ( expAiLayoutPlan::sources( isset( $meta['sources'] ) ? $meta['sources'] : array() ) as $source )
                $sources[$source['url']] = $source;
            $thread->refreshCost();
        }
        $data = $run->dataArray();
        $hidden = $node instanceof eZContentObjectTreeNode && (int) $node->attribute( 'is_hidden' ) === 1;
        return array( 'run_id' => (int) $run->attribute( 'id' ), 'page_node_id' => $pageNodeID, 'hidden' => $hidden, 'objects' => $rows,
                      'layout' => $layout, 'sources' => array_values( $sources ), 'open_points' => $openPoints,
                      'flags' => isset( $data['flags'] ) ? (array) $data['flags'] : array(), 'cost' => $run->costMoney(),
                      'thread_cost' => $thread instanceof expAiThread ? $thread->costText() : '',
                      'rejection' => $hidden && (int) $run->attribute( 'finished' ) > 0 ? self::rejection( (int) $run->attribute( 'object_id' ), (int) $run->attribute( 'finished' ) ) : '' );
    }

    /** @return array the summary of a run */
    public static function summary( expAiChainRun $run )
    {
        return self::build( self::collect( $run ) );
    }

    /**
     * Tells the thread of the plan that the page is ready: a short text and an event of kind "handover" that names the
     * run. The summary itself is read when the editor opens it (expaivector::handover), so it never shows an old state.
     */
    public static function announce( expAiChainRun $run )
    {
        $subject = expAiChainPageSubject::of( $run );
        $thread = !empty( $subject['thread_id'] ) ? expAiThread::fetchByID( (int) $subject['thread_id'] ) : null;
        if ( !$thread instanceof expAiThread )
            return;
        $facts = self::collect( $run );
        $thread->addEvent( self::EVENT, array( 'run_id' => (int) $run->attribute( 'id' ), 'page_node_id' => (int) $facts['page_node_id'],
                                               'objects' => count( $facts['objects'] ), 'previews' => count( self::build( $facts )['layout']['previews'] ),
                                               'text' => ezpI18n::tr( 'extension/expai/chain', 'The page is ready: it is written, checked and hidden. Look at the tree and the layout previews, then release or discard the page.' ) ),
                           (int) $run->attribute( 'id' ) );
        $thread->setState( 'waiting_input', array( 'run_id' => (int) $run->attribute( 'id' ) ) );
        $thread->touch();
        $thread->store();
    }

    /**
     * Starts the chain of a page plan for each page tree the accepted changes wrote, with the layout draft written for
     * it. Best effort: a page that cannot start a chain is reported, the acceptance is not undone.
     *
     * @param array $result expAiChangeApplier::apply()
     * @return array list of change, run_id (the run started) or error (a translated message)
     */
    public static function startChains( expAiThread $thread, array $result, ?expAiChainEngine $engine = null )
    {
        $layouts = array();
        foreach ( isset( $result['layouts'] ) ? (array) $result['layouts'] : array() as $layout )
            if ( isset( $layout['change'] ) )
                $layouts[(int) $layout['change']] = $layout;
        $options = array( 'thread_id' => (int) $thread->attribute( 'id' ) );
        $plan = expAiChangeStager::approvedPlan( $thread );
        $estimate = $plan ? $plan->estimate() : array();
        if ( !empty( $estimate['meta']['languages'] ) )
            $options['languages'] = (array) $estimate['meta']['languages'];
        $engine = $engine ?: new expAiChainEngine();
        $started = array();
        foreach ( isset( $result['pages'] ) ? (array) $result['pages'] : array() as $page )
        {
            $change = isset( $page['change'] ) ? (int) $page['change'] : 0;
            if ( empty( $page['state'] ) || $page['state'] !== 'written' || !isset( $layouts[$change] ) )
                continue;
            try
            {
                $run = $engine->startForPage( self::CHAIN, $page, $layouts[$change], $options );
                $started[] = array( 'change' => $change, 'run_id' => (int) $run->attribute( 'id' ) );
            }
            catch ( expAiException $e )
            {
                $started[] = array( 'change' => $change, 'error' => $e->translatedMessage() );
            }
            catch ( Throwable $e )
            {
                // the pages are written already: nothing here may fail the acceptance
                eZDebug::writeError( get_class( $e ) . ': ' . $e->getMessage(), __METHOD__ );
                $started[] = array( 'change' => $change, 'error' => ezpI18n::tr( 'extension/expai/chain', 'The chain for this page could not be started.' ) );
            }
        }
        return $started;
    }

    /**
     * Why the review of the release sent the page back: the note of the last step of the newest ended workflow
     * instance of the page object that ended after the run did. Empty without expworkflow or without such a note.
     */
    public static function rejection( $pageObjectID, $since )
    {
        if ( !class_exists( 'expWorkflowDbInstanceRepository' ) )
            return '';
        try
        {
            $repository = new expWorkflowDbInstanceRepository();
            foreach ( $repository->endedForObject( (int) $pageObjectID, 1 ) as $instance )
            {
                if ( $instance->status !== 'cancelled' || (int) $instance->modified < (int) $since )
                    continue;
                $history = $repository->history( (int) $instance->id );
                $last = $history ? end( $history ) : null;
                return $last && trim( (string) $last->note ) !== '' ? expAiText::cut( trim( (string) $last->note ), 500 ) : '';
            }
        }
        catch ( Throwable $e )
        {
            eZDebug::writeWarning( get_class( $e ) . ': ' . $e->getMessage(), __METHOD__ );
        }
        return '';
    }

    /**
     * Releases or discards the page of a run and tells the thread what happened.
     *
     * @param string $action release or discard
     * @return array state (released, hidden_above, pending, cancelled, discarded), message (the text posted to the thread),
     *               and the result of expAiPublisher
     * @throws expAiException from expAiPublisher (rights, state of the page)
     */
    public static function decide( expAiChainRun $run, $action )
    {
        $nodeID = (int) $run->attribute( 'node_id' );
        $start = time();
        if ( $action === 'release' )
        {
            $result = expAiPublisher::release( $nodeID );
            $state = $result['state'];
            if ( $state === 'cancelled' )
            {
                $reason = self::rejection( (int) $run->attribute( 'object_id' ), $start );
                $text = $reason !== ''
                    ? ezpI18n::tr( 'extension/expai/chain', 'The release was sent back by the review: %reason The page stays hidden.', null, array( '%reason' => $reason ) )
                    : ezpI18n::tr( 'extension/expai/chain', 'The release was sent back by the review. The page stays hidden.' );
            }
            elseif ( $state === 'pending' )
                $text = ezpI18n::tr( 'extension/expai/chain', 'The release waits for the review. The page stays hidden until it is accepted.' );
            elseif ( $state === 'hidden_above' )
                $text = ezpI18n::tr( 'extension/expai/chain', 'The page is shown, but a page above it is still hidden.' );
            else
                $text = ezpI18n::tr( 'extension/expai/chain', 'The page is released.' );
        }
        elseif ( $action === 'discard' )
        {
            $result = expAiPublisher::discardPage( $nodeID );
            $state = 'discarded';
            $text = ezpI18n::tr( 'extension/expai/chain', 'The page is discarded: the tree is in the trash.' );
            if ( !empty( $result['error'] ) )
                $text .= ' ' . ezpI18n::tr( 'extension/expai/chain', 'Its layout draft could not be removed.' );
        }
        else
            throw new expAiException( 'Unknown decision.' );

        $subject = expAiChainPageSubject::of( $run );
        $thread = !empty( $subject['thread_id'] ) ? expAiThread::fetchByID( (int) $subject['thread_id'] ) : null;
        if ( $thread instanceof expAiThread )
        {
            $thread->addEvent( 'text', array( 'text' => $text, 'run_id' => (int) $run->attribute( 'id' ), 'state' => $state ), (int) $run->attribute( 'id' ) );
            if ( in_array( $state, array( 'released', 'hidden_above', 'discarded' ), true ) )
                $thread->setState( $thread->restingState() );
            $thread->touch();
            $thread->store();
        }
        return array( 'state' => $state, 'message' => $text, 'result' => $result );
    }
}
