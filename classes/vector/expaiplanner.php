<?php
/**
 * File containing the expAiPlanner class.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * Plan mode (doc/plan-mode.md): the plan propose_plan stores, its validation against the thread's scope and the
 * editor's permissions, the editor's approval (with items deselected or their instructions edited), the reservation
 * of the estimate against limits and budgets, and the run of the approved items.
 *
 * An approved plan runs as turns of the thread's lead run, one turn per item, in write mode with staged review (every
 * write becomes a staged change, new objects too): in the job queue (job expai.thread.turn with the item messages,
 * the estimate reserved on the job) when the queue is there, else in the browser (the item messages wait as queued
 * follow-ups and are sent one after the other). With [VectorSettings] ParallelRuns=enabled each item is a child run of
 * its own, side by side, translations after their source item (expAiThreadFanout, doc/parallel-runs.md); on a batch
 * lane each item is one provider batch request (expAiPlanBatch).
 */
class expAiPlanner
{
    /** @var string[] */
    public static $actions = array( 'create', 'update', 'translate', 'layout' );

    /**
     * Checks the items of a proposed plan: target readable and inside the scope, the user may edit it in the languages
     * (or create the class under the parent), the class and the languages exist. Items that fail stay in the plan with
     * the reason in "refused" (the editor sees them; they never run).
     * @param array $raw the tool input's items
     * @return array the items
     */
    public static function validateItems( expAiThread $thread, array $raw, ?expAiConfig $config = null )
    {
        $config = $config ?: expAiConfig::instance();
        $max = $config->int( 'VectorSettings', 'MaxPlanItems', 50, 1, 500 );
        $siteLanguages = static::siteLanguages();
        $scope = $thread->scope();
        $raw = array_slice( array_values( $raw ), 0, $max );
        // a plan with a page: a new object without a location goes where the thread works
        $page = array( 'layout' => false, 'default_node' => 0 );
        foreach ( $raw as $in )
            if ( is_array( $in ) && isset( $in['action'] ) && $in['action'] === expAiLayoutPlan::ACTION )
                $page = array( 'layout' => true, 'default_node' => $scope['nodes'] ? $scope['nodes'][0] : ( $scope['subtrees'] ? $scope['subtrees'][0] : 0 ) );
        $items = array();
        foreach ( $raw as $n => $in )
        {
            $in = is_array( $in ) ? $in : array();
            $item = self::newItem( $in, $n );
            $item['refused'] = static::check( $thread, $item, $siteLanguages, $scope, $items, $page );
            if ( $item['refused'] === '' || $item['target_name'] === '' )
                $item['target_name'] = static::targetName( $item );
            // dependencies (doc/parallel-runs.md): the numbers of earlier items this one waits for (1-based in the tool
            // input, kept as indexes); an index the item already has (a plan read back for approval) stays as it is
            $item['depends_on'] = self::dependencies( $in, $n );
            $items[] = $item;
        }
        return self::autoDependencies( $items );
    }

    /**
     * An item of the tool input in the stored form, not yet checked (no database is read).
     * @param array $in an item of the tool input
     * @param int $n its index
     * @return array index, action, target (node_id, object_id, parent_node_id), target_name, parent_item (index of the
     *               item the object is created below, or null), page (the page plan of a layout item), class, languages,
     *               fields, summary, refused, selected
     */
    public static function newItem( array $in, $n )
    {
        $action = isset( $in['action'] ) && in_array( $in['action'], self::$actions, true ) ? (string) $in['action'] : 'update';
        $languages = array_values( array_unique( array_filter( array_map( 'strval', isset( $in['languages'] ) ? (array) $in['languages'] : array() ),
            function ( $l ) { return preg_match( '/^[a-z]{3}-[A-Z]{2}$/', $l ) === 1; } ) ) );
        $fields = array_values( array_unique( array_filter( array_map( 'strval', isset( $in['fields'] ) ? (array) $in['fields'] : array() ),
            function ( $f ) { return preg_match( '/^[A-Za-z0-9_]{1,100}$/', $f ) === 1; } ) ) );
        // "parent": an earlier item that creates an object ("item:<n>"), or a node
        $parent = expAiLayoutPlan::parseParent( isset( $in['parent'] ) ? $in['parent'] : null );
        $parentItem = $parent && isset( $parent['item'] ) ? (int) $parent['item'] : null;
        $parentNode = isset( $in['parent_node_id'] ) ? (int) $in['parent_node_id'] : ( $parent && isset( $parent['node'] ) ? (int) $parent['node'] : 0 );
        return array( 'index' => (int) $n, 'action' => $action,
                      'target' => array( 'node_id' => isset( $in['node_id'] ) ? (int) $in['node_id'] : 0, 'object_id' => isset( $in['object_id'] ) ? (int) $in['object_id'] : 0,
                                         'parent_node_id' => $parentNode ),
                      'target_name' => '', 'parent_item' => $parentItem, 'page' => $action === expAiLayoutPlan::ACTION ? expAiLayoutPlan::pagePlan( $in ) : null,
                      'class' => isset( $in['class'] ) ? mb_substr( (string) $in['class'], 0, 100, 'UTF-8' ) : '',
                      'languages' => $languages, 'fields' => array_slice( $fields, 0, 30 ),
                      'summary' => expAiText::cut( expAiText::oneLine( isset( $in['summary'] ) ? (string) $in['summary'] : '' ), 500 ),
                      'refused' => '', 'selected' => true );
    }

    /** @return int[] the earlier item indexes an input item names in depends_on (1-based numbers, or indexes as stored) */
    protected static function dependencies( array $in, $n )
    {
        $out = array();
        $list = isset( $in['depends_on'] ) ? (array) $in['depends_on'] : array();
        $stored = !empty( $in['depends_stored'] );
        foreach ( $list as $value )
        {
            if ( !is_numeric( $value ) )
                continue;
            $index = $stored ? (int) $value : (int) $value - 1;
            if ( $index >= 0 && $index < $n && !in_array( $index, $out, true ) )
                $out[] = $index;
        }
        sort( $out );
        return $out;
    }

    /**
     * A translation waits for the item that updates or creates its source: an earlier update item of the same object
     * (the translation then works from the staged source text, not the published one).
     * @return array the items with depends_on completed
     */
    public static function autoDependencies( array $items )
    {
        // an object waits for the object it is created below, a layout for its page object and the objects it lists
        foreach ( $items as $i => $item )
        {
            $needs = array_merge( isset( $item['parent_item'] ) && $item['parent_item'] !== null ? array( (int) $item['parent_item'] ) : array(),
                                  isset( $item['page_refs'] ) ? array_map( function ( $n ) { return (int) $n - 1; }, (array) $item['page_refs'] ) : array() );
            foreach ( $needs as $j )
                if ( $j >= 0 && $j < $i && !in_array( $j, $item['depends_on'], true ) )
                    $items[$i]['depends_on'][] = $j;
            sort( $items[$i]['depends_on'] );
        }
        foreach ( $items as $i => $item )
        {
            if ( $item['action'] !== 'translate' || empty( $item['target']['object_id'] ) )
                continue;
            for ( $j = 0; $j < $i; $j++ )
                if ( $items[$j]['action'] === 'update' && (int) $items[$j]['target']['object_id'] === (int) $item['target']['object_id']
                     && !array_intersect( $items[$j]['languages'], $item['languages'] ) && !in_array( $j, $item['depends_on'], true ) )
                    $items[$i]['depends_on'][] = $j;
            sort( $items[$i]['depends_on'] );
        }
        return $items;
    }

    /**
     * The dependencies of the runnable items among each other: a dependency on an item that does not run (deselected
     * or refused) is dropped, the item runs without waiting.
     * @param array $run the runnable items
     * @return array index => int[] runnable indexes it waits for
     */
    public static function runnableDependencies( array $run )
    {
        $indexes = array_map( function ( $i ) { return (int) $i['index']; }, $run );
        $out = array();
        foreach ( $run as $item )
            $out[(int) $item['index']] = array_values( array_intersect( isset( $item['depends_on'] ) ? array_map( 'intval', (array) $item['depends_on'] ) : array(), $indexes ) );
        return $out;
    }

    /** @return string '' or why the item cannot run (translated) */
    protected static function check( expAiThread $thread, array &$item, array $siteLanguages, array $scope, array $before = array(), array $page = array() )
    {
        $tr = function ( $text, $args = array() ) { return ezpI18n::tr( 'extension/expai/vector', $text, null, $args ); };
        if ( !$item['languages'] )
            return $tr( 'No language given.' );
        foreach ( $item['languages'] as $language )
        {
            if ( !in_array( $language, $siteLanguages, true ) )
                return $tr( 'The language %language is not used on this site.', array( '%language' => $language ) );
            if ( !expAiChangeStager::languageInScope( $thread, $language ) )
                return $tr( 'The language %language is not in the scope of this thread.', array( '%language' => $language ) );
        }
        if ( $item['action'] === expAiLayoutPlan::ACTION )
            return static::checkLayout( $thread, $item, $before );
        if ( $item['action'] === 'create' )
        {
            if ( $item['parent_item'] !== null )
                return static::checkChild( $thread, $item, $scope, $before );
            $parentID = $item['target']['parent_node_id'] ?: $item['target']['node_id'];
            if ( !$parentID && !empty( $page['layout'] ) )
            {
                if ( empty( $page['default_node'] ) )
                    return $tr( 'The location is not set.' );
                $parentID = (int) $page['default_node'];
            }
            return static::checkCreateAt( $thread, $item, $parentID, $scope );
        }
        return static::checkExisting( $thread, $item );
    }

    /** @return string[] the content languages of the site */
    protected static function siteLanguages()
    {
        return eZContentLanguage::fetchLocaleList();
    }

    /** @return string '' or why an object cannot be created under a node (the checks of a new object with a location) */
    protected static function checkCreateAt( expAiThread $thread, array &$item, $parentID, array $scope )
    {
        $tr = function ( $text, $args = array() ) { return ezpI18n::tr( 'extension/expai/vector', $text, null, $args ); };
        $parent = eZContentObjectTreeNode::fetch( $parentID );
        if ( !$parent instanceof eZContentObjectTreeNode || !$parent->canRead() )
            return $tr( 'The location does not exist or you may not read it.' );
        $item['target']['parent_node_id'] = (int) $parent->attribute( 'node_id' );
        $item['target_name'] = (string) $parent->attribute( 'name' );
        if ( !expAiChangeStager::nodeInScope( $thread, $parent ) )
            return $tr( 'The location lies outside the scope of this thread.' );
        $class = eZContentClass::fetchByIdentifier( $item['class'] );
        if ( !$class instanceof eZContentClass )
            return $tr( 'There is no content class "%class".', array( '%class' => $item['class'] ) );
        if ( $scope['classes'] && !in_array( $item['class'], $scope['classes'], true ) )
            return $tr( 'The class "%class" is not in the scope of this thread.', array( '%class' => $item['class'] ) );
        $parentObject = $parent->object();
        foreach ( $item['languages'] as $language )
            if ( $parent->checkAccess( 'create', $class->attribute( 'id' ), $parentObject->attribute( 'contentclass_id' ), false, $language ) != 1 )
                return $tr( 'You may not create %class objects in %language here.', array( '%class' => $item['class'], '%language' => $language ) );
        return '';
    }

    /** @return string '' or why an object cannot be created below an earlier item of the plan */
    protected static function checkChild( expAiThread $thread, array &$item, array $scope, array $before )
    {
        $tr = function ( $text, $args = array() ) { return ezpI18n::tr( 'extension/expai/vector', $text, null, $args ); };
        $why = expAiLayoutPlan::parentProblem( array( 'item' => $item['parent_item'] ), (int) $item['index'], $before );
        if ( $why === 'not_create' )
            return $tr( 'The parent item %n must be an earlier item that creates an object.', array( '%n' => (int) $item['parent_item'] + 1 ) );
        if ( $why === 'refused' )
            return $tr( 'The parent item %n cannot run.', array( '%n' => (int) $item['parent_item'] + 1 ) );
        $parent = $before[$item['parent_item']];
        $item['target']['parent_node_id'] = (int) $parent['target']['parent_node_id'];
        $item['target_name'] = $tr( 'below item %n', array( '%n' => (int) $item['parent_item'] + 1 ) );
        if ( !static::classExists( $item['class'] ) )
            return $tr( 'There is no content class "%class".', array( '%class' => $item['class'] ) );
        if ( $scope['classes'] && !in_array( $item['class'], $scope['classes'], true ) )
            return $tr( 'The class "%class" is not in the scope of this thread.', array( '%class' => $item['class'] ) );
        return '';
    }

    /** @return bool the content class exists */
    protected static function classExists( $identifier )
    {
        return eZContentClass::fetchByIdentifier( $identifier ) instanceof eZContentClass;
    }

    /**
     * @return string '' or why a layout item cannot run: its parent (the page object of an earlier item, or a node
     * the thread may work on) and the page plan, which the layouts domain checks as it would when writing it
     */
    protected static function checkLayout( expAiThread $thread, array &$item, array $before )
    {
        $tr = function ( $text, $args = array() ) { return ezpI18n::tr( 'extension/expai/vector', $text, null, $args ); };
        if ( $item['parent_item'] !== null )
        {
            $why = expAiLayoutPlan::parentProblem( array( 'item' => $item['parent_item'] ), (int) $item['index'], $before );
            if ( $why === 'not_create' )
                return $tr( 'The parent item %n must be an earlier item that creates an object.', array( '%n' => (int) $item['parent_item'] + 1 ) );
            if ( $why === 'refused' )
                return $tr( 'The parent item %n cannot run.', array( '%n' => (int) $item['parent_item'] + 1 ) );
            $item['target']['parent_node_id'] = (int) $before[$item['parent_item']]['target']['parent_node_id'];
            $item['target_name'] = $tr( 'page of item %n', array( '%n' => (int) $item['parent_item'] + 1 ) );
        }
        elseif ( $item['target']['parent_node_id'] )
        {
            $why = static::checkNode( $thread, $item );
            if ( $why !== '' )
                return $why;
        }
        else
            return $tr( 'The layout needs a parent: the item that creates its page object (item:<n>) or the node of the page.' );
        if ( !is_array( $item['page'] ) )
            return $tr( 'The page plan is missing.' );
        $stripped = expAiLayoutPlan::withoutItemRefs( $item['page'], $refs );
        $item['page_refs'] = $refs;
        $bad = expAiLayoutPlan::refProblems( $refs, (int) $item['index'], $before );
        $problems = array_map( function ( $n ) use ( $tr ) { return $tr( 'The page refers to %ref, which is not an earlier item that creates an object.', array( '%ref' => $n ) ); }, $bad );
        foreach ( static::pageProblems( $stripped ) as $problem )
            $problems[] = ( isset( $problem['path'] ) && $problem['path'] !== '' ? $problem['path'] . ': ' : '' ) . ( isset( $problem['message'] ) ? $problem['message'] : '' );
        return $problems ? expAiText::cut( $tr( 'The page plan is not valid: %problems', array( '%problems' => implode( ' | ', $problems ) ) ), 1500 ) : '';
    }

    /** @return string '' or why the node a layout is attached to cannot be used (read, inside the scope); names the target */
    protected static function checkNode( expAiThread $thread, array &$item )
    {
        $tr = function ( $text, $args = array() ) { return ezpI18n::tr( 'extension/expai/vector', $text, null, $args ); };
        $node = eZContentObjectTreeNode::fetch( (int) $item['target']['parent_node_id'] );
        if ( !$node instanceof eZContentObjectTreeNode || !$node->canRead() )
            return $tr( 'The location does not exist or you may not read it.' );
        if ( !expAiChangeStager::nodeInScope( $thread, $node ) )
            return $tr( 'The location lies outside the scope of this thread.' );
        $item['target_name'] = (string) $node->attribute( 'name' );
        return '';
    }

    /** @return array[] the problems of a page plan (path, message) as the layouts domain reports them; none without the domain */
    protected static function pageProblems( array $page )
    {
        return class_exists( 'expLayoutsPlanValidator' ) ? expLayoutsPlanValidator::checkPlan( $page, array() ) : array();
    }

    /** @return string '' or why an update or translation cannot run */
    protected static function checkExisting( expAiThread $thread, array &$item )
    {
        $tr = function ( $text, $args = array() ) { return ezpI18n::tr( 'extension/expai/vector', $text, null, $args ); };
        $object = null;
        if ( $item['target']['object_id'] )
            $object = expAiObjects::fetch( $item['target']['object_id'] );
        elseif ( $item['target']['node_id'] )
        {
            $node = eZContentObjectTreeNode::fetch( $item['target']['node_id'] );
            $object = $node ? $node->object() : null;
        }
        if ( !$object instanceof eZContentObject || !$object->canRead() )
            return $tr( 'The object does not exist or you may not read it.' );
        $item['target']['object_id'] = (int) $object->attribute( 'id' );
        if ( !$item['target']['node_id'] && $object->mainNodeID() )
            $item['target']['node_id'] = (int) $object->mainNodeID();
        $item['target_name'] = (string) $object->attribute( 'name' );
        $item['class'] = (string) $object->attribute( 'class_identifier' );
        if ( !expAiChangeStager::objectInScope( $thread, $object ) )
            return $tr( 'The object lies outside the scope of this thread.' );
        foreach ( $item['languages'] as $language )
            if ( !$object->canEdit( false, false, false, $language ) )
                return $tr( 'You may not edit this object in %language.', array( '%language' => $language ) );
        return '';
    }

    /** @return string */
    protected static function targetName( array $item )
    {
        // below an object of this plan, or a layout: named by the check
        if ( $item['action'] === expAiLayoutPlan::ACTION || ( $item['action'] === 'create' && $item['parent_item'] !== null ) )
            return (string) $item['target_name'];
        if ( $item['action'] === 'create' )
        {
            $node = eZContentObjectTreeNode::fetch( (int) $item['target']['parent_node_id'] );
            return $node && $node->canRead() ? (string) $node->attribute( 'name' ) : '#' . (int) $item['target']['parent_node_id'];
        }
        $object = $item['target']['object_id'] ? expAiObjects::fetch( (int) $item['target']['object_id'] ) : null;
        return $object && $object->canRead() ? (string) $object->attribute( 'name' ) : '#' . (int) ( $item['target']['object_id'] ?: $item['target']['node_id'] );
    }

    /**
     * Stores a proposed plan (earlier proposed plans of the thread are superseded) with its estimate.
     * @return expAiPlan
     */
    public static function propose( expAiThread $thread, array $input, $model = '', ?expAiConfig $config = null )
    {
        $config = $config ?: expAiConfig::instance();
        list( $items, $meta ) = static::assemble( $thread, $input, $config );
        $list = function ( $key ) use ( $input )
        {
            return array_slice( array_values( array_filter( array_map( function ( $v ) { return expAiText::cut( expAiText::oneLine( (string) $v ), 400 ); },
                isset( $input[$key] ) && is_array( $input[$key] ) ? array_filter( $input[$key], 'is_scalar' ) : array() ), 'strlen' ) ), 0, 10 );
        };
        $db = eZDB::instance();
        $db->begin();
        try
        {
            foreach ( (array) eZPersistentObject::fetchObjectList( expAiPlan::definition(), null, array( 'thread_id' => (int) $thread->attribute( 'id' ), 'state' => 'proposed' ) ) as $old )
            {
                $old->setAttribute( 'state', 'superseded' );
                $old->setAttribute( 'modified', time() );
                $old->store();
            }
            $now = time();
            $plan = new expAiPlan( array( 'thread_id' => (int) $thread->attribute( 'id' ), 'state' => 'proposed', 'created' => $now, 'modified' => $now ) );
            $plan->setItems( $items );
            $estimate = ( new expAiPlanEstimate( $config ) )->estimate( $plan->runnableItems(), self::alias( $thread, $config ), (string) $thread->attribute( 'lane' ), $thread );
            $estimate['meta'] = array( 'assumptions' => $list( 'assumptions' ), 'questions' => $list( 'questions' ), 'risks' => $list( 'risks' ), 'model' => (string) $model ) + $meta;
            $plan->setEstimate( $estimate );
            $plan->store();
            $thread->addEvent( 'plan', array( 'plan_id' => (int) $plan->attribute( 'id' ), 'items' => count( $items ),
                                              'refused' => count( array_filter( $items, function ( $i ) { return $i['refused'] !== ''; } ) ),
                                              'expected_micros' => (int) $estimate['expected_micros'] ) );
            $thread->touch();
            $thread->store();
            $db->commit();
        }
        catch ( Throwable $e )
        {
            if ( $db->transactionCounter() > 0 )
                $db->rollback();
            throw $e;
        }
        return $plan;
    }

    /**
     * The items and plan-level fields of a tool input, checked; nothing is stored. A plan with a page leaves out the
     * languages the site does not have (an open point says so), and asks for the location when there is none.
     * @return array array( items, meta ) with meta: languages, dropped_languages, sources, open_points, acceptable
     * @throws expAiException a plan without items
     */
    protected static function assemble( expAiThread $thread, array $input, expAiConfig $config )
    {
        $tr = function ( $text, $args = array() ) { return ezpI18n::tr( 'extension/expai/vector', $text, null, $args ); };
        $raw = isset( $input['items'] ) && is_array( $input['items'] ) ? $input['items'] : array();
        $languages = array();
        $dropped = array();
        $points = array();
        $page = false;
        foreach ( $raw as $in )
            if ( is_array( $in ) && isset( $in['action'] ) && $in['action'] === expAiLayoutPlan::ACTION )
                $page = true;
        if ( $page )
        {
            $applied = expAiLayoutPlan::applyLanguages( $raw, isset( $input['languages'] ) ? $input['languages'] : array(), static::siteLanguages() );
            $raw = $applied['items'];
            $languages = $applied['languages'];
            $dropped = $applied['dropped'];
            foreach ( $dropped as $language )
                $points[] = $tr( 'The site has no content language %language; it is left out and no language is created.', array( '%language' => $language ) );
        }
        $items = static::validateItems( $thread, $raw, $config );
        if ( !$items )
            throw new expAiException( 'A plan needs at least one item.' );
        if ( expAiLayoutPlan::itemsWithoutLocation( $items ) )
            $points[] = $tr( 'Where does the page go? Name the node it is created under; the plan cannot be accepted until the location is set.' );
        return array( $items, expAiLayoutPlan::meta( $input, $items, $languages, $dropped, $points ) );
    }

    /** @return string the model of the thread (or the user's) */
    public static function alias( expAiThread $thread, ?expAiConfig $config = null )
    {
        $config = $config ?: expAiConfig::instance();
        return (string) $thread->attribute( 'model_alias' ) !== '' ? (string) $thread->attribute( 'model_alias' ) : $config->effectiveModel();
    }

    /**
     * The editor's changes to a proposed plan: items deselected, the instruction of an item rewritten. Returns the
     * plan with a new estimate (not stored).
     * @param array $selected item indexes that run (null: unchanged)
     * @param array $summaries index => new instruction
     */
    public static function edit( expAiPlan $plan, expAiThread $thread, $selected = null, array $summaries = array(), ?expAiConfig $config = null )
    {
        $items = $plan->items();
        foreach ( $items as $i => $item )
        {
            if ( is_array( $selected ) )
                $items[$i]['selected'] = in_array( (int) $item['index'], array_map( 'intval', $selected ), true );
            if ( isset( $summaries[$item['index']] ) && is_scalar( $summaries[$item['index']] ) )
                $items[$i]['summary'] = expAiText::cut( expAiText::oneLine( (string) $summaries[$item['index']] ), 500 );
        }
        $plan->setItems( $items );
        $estimate = $plan->estimate();
        $meta = isset( $estimate['meta'] ) ? $estimate['meta'] : array();
        $estimate = ( new expAiPlanEstimate( $config ) )->estimate( $plan->runnableItems(), self::alias( $thread, $config ), (string) $thread->attribute( 'lane' ), $thread );
        $estimate['meta'] = $meta;
        $plan->setEstimate( $estimate );
        return $plan;
    }

    /** @return string the message of one approved item for the model (English, as all instructions) */
    public static function itemMessage( array $item, $n, $total )
    {
        if ( $item['action'] === expAiLayoutPlan::ACTION )
            return 'Approved plan, item ' . $n . ' of ' . $total . ': the layout of the page' . ( $item['languages'] ? ', language(s) ' . implode( ', ', $item['languages'] ) : '' ) . '. '
                 . ( $item['summary'] !== '' ? 'Instruction: ' . $item['summary'] . ' ' : '' )
                 . 'Page plan: ' . expAiText::cut( (string) json_encode( $item['page'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 20000 ) . ' '
                 . 'Do this item now and only this item: stage the layout with create_layout_draft once the objects it lists exist. Then answer in one sentence.';
        $target = $item['action'] === 'create' && isset( $item['parent_item'] ) && $item['parent_item'] !== null
            ? 'a new ' . ( $item['class'] !== '' ? $item['class'] : 'object' ) . ' below the object of item ' . ( (int) $item['parent_item'] + 1 )
            : ( $item['action'] === 'create'
            ? 'a new ' . ( $item['class'] !== '' ? $item['class'] : 'object' ) . ' under node ' . (int) $item['target']['parent_node_id'] . ' ("' . $item['target_name'] . '")'
            : 'object ' . (int) $item['target']['object_id'] . ' ("' . $item['target_name'] . '")' );
        return 'Approved plan, item ' . $n . ' of ' . $total . ': ' . $item['action'] . ' ' . $target
             . ( $item['languages'] ? ', language(s) ' . implode( ', ', $item['languages'] ) : '' )
             . ( $item['fields'] ? ', fields ' . implode( ', ', $item['fields'] ) : '' ) . '. '
             . ( $item['summary'] !== '' ? 'Instruction: ' . $item['summary'] . ' ' : '' )
             . 'Do this item now and only this item: read what you need, then stage the change with '
             . ( $item['action'] === 'create' ? 'create_draft' : 'update_draft' ) . ' (once per language). Then answer in one sentence.';
    }

    /**
     * Approves a proposed plan: limits and budgets are checked against the expected cost, the plan becomes the
     * thread's plan, the thread goes to write mode with staged review, and the items run.
     * @return array mode (background | foreground), job (uuid), reserved (micros), items (count)
     * @throws expAiException
     */
    public static function approve( expAiThread $thread, expAiPlan $plan, $selected = null, array $summaries = array(), ?expAiConfig $config = null )
    {
        $config = $config ?: expAiConfig::instance();
        if ( $plan->attribute( 'state' ) !== 'proposed' || (int) $plan->attribute( 'thread_id' ) !== (int) $thread->attribute( 'id' ) )
            throw new expAiException( 'This plan can no longer be approved.' );
        $alias = self::alias( $thread, $config );
        if ( !expAiVector::mayUseModel( (string) $thread->attribute( 'model_alias' ), $config ) )
            throw new expAiException( 'The model of this thread is no longer available to you. Choose another model.' );
        // the targets again: permissions or content may have changed since the plan was proposed
        $items = self::validateItems( $thread, array_map( function ( $i )
        {
            return array( 'action' => $i['action'], 'node_id' => $i['target']['node_id'], 'object_id' => $i['target']['object_id'],
                          'parent_node_id' => $i['target']['parent_node_id'], 'class' => $i['class'], 'languages' => $i['languages'],
                          'fields' => $i['fields'], 'summary' => $i['summary'],
                          'parent' => isset( $i['parent_item'] ) && $i['parent_item'] !== null ? 'item:' . ( (int) $i['parent_item'] + 1 ) : null,
                          'page' => isset( $i['page'] ) ? $i['page'] : null,
                          'depends_on' => isset( $i['depends_on'] ) ? $i['depends_on'] : array(), 'depends_stored' => true );
        }, $plan->items() ), $config );
        if ( expAiLayoutPlan::itemsWithoutLocation( $items ) )
            throw new expAiException( 'Set the location of the page before approving the plan.' );
        $old = $plan->items();
        foreach ( $items as $i => $item )
            $items[$i]['selected'] = isset( $old[$i]['selected'] ) ? (bool) $old[$i]['selected'] : true;
        $plan->setItems( $items );
        self::edit( $plan, $thread, $selected, $summaries, $config );
        $run = $plan->runnableItems();
        if ( !$run )
            throw new expAiException( 'Choose at least one item that can run.' );
        $estimate = $plan->estimate();
        $limits = ( new expAiPlanEstimate( $config ) )->limits( (int) $estimate['expected_micros'], (int) $thread->attribute( 'user_id' ) );
        if ( !$limits['ok'] )
            throw ( new expAiException( $limits['message'] ) )->translated();
        $now = time();
        $estimate['start_micros'] = (int) $thread->attribute( 'cost_micros' );
        $plan->setEstimate( $estimate );
        $plan->setAttribute( 'state', 'running' );
        $plan->setAttribute( 'approved_by', (int) eZUser::currentUserID() );
        $plan->setAttribute( 'approved', $now );
        $plan->setAttribute( 'modified', $now );
        $plan->store();
        $budget = new expAiBudget( $config );
        $reserve = (int) round( (int) $estimate['expected_micros'] * $budget->reserveFactor() );
        $thread->setAttribute( 'plan_id', (int) $plan->attribute( 'id' ) );
        $thread->setAttribute( 'run_mode', 'write' );
        $thread->setAttribute( 'review_policy', 'staged' );
        $thread->setAttribute( 'reserved_micros', min( 2147483647, $reserve ) );
        $thread->addEvent( 'plan', array( 'plan_id' => (int) $plan->attribute( 'id' ), 'state' => 'approved', 'items' => count( $run ), 'reserved_micros' => $reserve ) );
        $thread->touch();
        $thread->store();
        $messages = array();
        foreach ( $run as $n => $item )
            $messages[] = self::itemMessage( $item, $n + 1, count( $run ) );
        $scope = $thread->scope();
        $nodeID = $scope['nodes'] ? $scope['nodes'][0] : ( $scope['subtrees'] ? $scope['subtrees'][0] : 0 );
        // the thread's lane is a batch lane: one provider batch request per item, staged when the batch returns
        if ( $nodeID && expAiPlanBatch::applies( $thread, $config ) )
            return expAiPlanBatch::start( $thread, $plan, $run, $config );
        // one child run per item, side by side in the queue (doc/parallel-runs.md)
        if ( $nodeID && expAiThreadFanout::enabled( $config ) )
            return expAiThreadFanout::start( $thread, $plan, $run, $reserve, $config );
        if ( expAiThreadRunner::queueAvailable() && $nodeID )
        {
            $job = expAiThreadRunner::enqueue( $thread, $nodeID, '', self::runOptions( $thread ) + array( 'messages' => $messages, 'plan_id' => (int) $plan->attribute( 'id' ) ) );
            $budget->reserve( $job, $reserve );
            return array( 'mode' => 'background', 'job' => (string) $job->attribute( 'uuid' ), 'reserved' => $reserve, 'items' => count( $run ) );
        }
        // no queue: the items wait as follow-ups the browser sends one after the other
        $position = 1;
        foreach ( $messages as $message )
        {
            $followup = new expAiFollowup( array( 'thread_id' => (int) $thread->attribute( 'id' ), 'body' => $message, 'position' => $position++,
                                                  'delivery' => 'queue', 'state' => 'waiting', 'created' => $now, 'modified' => $now ) );
            $followup->store();
        }
        return array( 'mode' => 'foreground', 'job' => '', 'reserved' => $reserve, 'items' => count( $run ) );
    }

    /** @return array the turn options of a thread's run in write mode with staged review */
    public static function runOptions( expAiThread $thread )
    {
        return array( 'alias' => (string) $thread->attribute( 'model_alias' ), 'read_only' => false, 'mode' => 'write', 'staged' => true,
                      'scope_note' => expAiThreadPrompts::scopeNote( $thread->scope() ), 'action' => 'vector' );
    }

    /** Rejects a proposed plan: the thread is idle again, in plan mode */
    public static function reject( expAiThread $thread, expAiPlan $plan )
    {
        if ( $plan->attribute( 'state' ) !== 'proposed' )
            throw new expAiException( 'This plan can no longer be rejected.' );
        $plan->setAttribute( 'state', 'rejected' );
        $plan->setAttribute( 'modified', time() );
        $plan->store();
        $thread->addEvent( 'plan', array( 'plan_id' => (int) $plan->attribute( 'id' ), 'state' => 'rejected' ) );
        if ( $thread->attribute( 'state' ) === 'review' && !expAiChange::counts( (int) $thread->attribute( 'id' ) )['open'] )
            $thread->setState( 'idle' );
        $thread->touch();
        $thread->store();
    }

    /**
     * The run of the thread's plan ended (all items, a stop or a failure): the plan is done, its actual cost recorded
     * for the calibration, the reservation released.
     */
    public static function complete( expAiThread $thread )
    {
        $plan = expAiPlan::fetchByID( (int) $thread->attribute( 'plan_id' ) );
        if ( !$plan || $plan->attribute( 'state' ) !== 'running' )
            return;
        $thread->refreshCost();
        $estimate = $plan->estimate();
        $estimate['actual_micros'] = max( 0, (int) $thread->attribute( 'cost_micros' ) - ( isset( $estimate['start_micros'] ) ? (int) $estimate['start_micros'] : 0 ) );
        // per item (child runs, doc/parallel-runs.md): the actual cost of each item, for the calibration per action and class
        $items = expAiThreadFanout::itemActuals( $thread, $plan );
        if ( $items )
            $estimate['actual_items'] = $items;
        $plan->setEstimate( $estimate );
        $plan->setAttribute( 'state', 'done' );
        $plan->setAttribute( 'modified', time() );
        $plan->store();
        $thread->setAttribute( 'reserved_micros', 0 );
        $thread->addEvent( 'plan', array( 'plan_id' => (int) $plan->attribute( 'id' ), 'state' => 'done', 'actual_micros' => (int) $estimate['actual_micros'] ) );
        $thread->store();
    }
}
