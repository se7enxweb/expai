<?php
/**
 * File containing the expAiPageTree class.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * Writes the object tree of a page plan hidden, level by level, as the current user: the page object is published
 * into a hidden location (its node assignment carries is_hidden, so the kernel sets the node hidden and invisible
 * in the same publish), then its containers below it, then their entries; all of them are invisible with the page.
 * Translations are further versions of these objects, published while the page is hidden. Nothing becomes visible
 * here; showing the page node releases the tree.
 *
 * A draft has no node and cannot have children, so each level is published before the next one is created. An
 * object whose publication waits (an approval workflow) stops the writing below it; the result says so, and writing
 * the same tree again continues where it stopped: the objects are found again by their remote ids
 * (PAGE_PREFIX . key for the page, ITEM_PREFIX . key . path below it). With the page's remote id a site data row
 * PREPARED_MARK . object id holding that remote id is written: the row, not the prefix, marks a page in preparation,
 * since a remote id can be set through other interfaces and a site data row cannot.
 *
 * The tree:
 *   key             8 to 32 hex characters, unique for the page (the remote ids are made of it)
 *   parent_node_id  the location of the page
 *   language        the main language of every object (default: the site's)
 *   and for the page and each object below it:
 *   class           a class identifier
 *   fields          identifier => value, as the assistant's write tools take them
 *   translations    language => fields
 *   ref             optional "item:<n>" of the plan; refs of the result map it to the object id
 *   children        the objects below it, in the same form
 */
class expAiPageTree
{
    /** The remote id prefix of a page object in preparation. */
    const PAGE_PREFIX = 'expai-page-';

    /** Name prefix of the site data row that proves a page in preparation; its value is the page's remote id. */
    const PREPARED_MARK = 'expai-page-prepared-';

    /** The remote id prefix of the objects below it. */
    const ITEM_PREFIX = 'expai-item-';

    /** Objects in one tree, levels below the page. */
    const MAX_OBJECTS = 100;
    const MAX_DEPTH = 4;

    /** @var expAiContentWriter */
    protected $writer;

    /** @var array the fields of every expAiDraftLog row (thread_id, change_id, model, provider, prompt_summary, sources) */
    protected $log;

    public function __construct( ?expAiContentWriter $writer = null, array $log = array() )
    {
        $this->writer = $writer ?: new expAiContentWriter();
        $this->log = $log;
    }

    /**
     * @return array state (written: every object is published; waiting: an object waits for approval and nothing is
     *               written below it), page (object_id, node_id, version), objects (list of path, ref, object_id,
     *               node_id, version, status, translations: language => status), refs ("item:<n>" => object id of a
     *               published object), waiting (list of path, object_id, version, language)
     * @throws expAiException 422 with every problem of an invalid tree (nothing written), or the refusal of a write
     *                        (the objects written before it stay hidden; writing the tree again continues)
     */
    public function write( array $tree )
    {
        $problems = self::problems( $tree );
        if ( $problems )
            throw new expAiException( 'The page tree is not valid: %problems', 'page tree', 422, array( '%problems' => implode( ' | ', $problems ) ) );
        $parent = eZContentObjectTreeNode::fetch( (int) $tree['parent_node_id'] );
        if ( !$parent instanceof eZContentObjectTreeNode || !$parent->canRead() )
            throw new expAiException( 'Node %id does not exist or you may not read it.', '', 0, array( '%id' => (int) $tree['parent_node_id'] ) );
        $language = $this->writer->defaultLanguage( isset( $tree['language'] ) ? (string) $tree['language'] : '' );
        $key = (string) $tree['key'];

        $result = array( 'state' => 'written', 'page' => null, 'objects' => array(), 'refs' => array(), 'waiting' => array() );
        // one level at a time: list of array( item, path, parent node )
        $level = array( array( $tree, '', $parent ) );
        while ( $level )
        {
            $next = array();
            foreach ( $level as $entry )
            {
                list( $item, $path, $parentNode ) = $entry;
                $remoteID = $path === '' ? self::PAGE_PREFIX . $key : self::ITEM_PREFIX . $key . '-' . $path;
                $row = $this->writeObject( $item, $path, $remoteID, $parentNode, $language, $path === '' );
                if ( $row['status'] === 'published' )
                    $row['translations'] = $this->writeTranslations( $item, $row, $result );
                else
                    $result['waiting'][] = array( 'path' => $path, 'object_id' => $row['object_id'], 'version' => $row['version'], 'language' => $language );
                $result['objects'][] = $row;
                if ( $path === '' )
                    $result['page'] = array( 'object_id' => $row['object_id'], 'node_id' => $row['node_id'], 'version' => $row['version'] );
                if ( $row['status'] === 'published' && !empty( $item['ref'] ) )
                    $result['refs'][(string) $item['ref']] = $row['object_id'];
                if ( $row['status'] !== 'published' )
                    continue;
                // nothing is written below an object that is not published
                $node = eZContentObjectTreeNode::fetch( $row['node_id'] );
                foreach ( isset( $item['children'] ) ? array_values( $item['children'] ) : array() as $index => $child )
                    $next[] = array( $child, ( $path === '' ? '' : $path . '-' ) . ( $index + 1 ), $node );
            }
            $level = $next;
        }
        if ( $result['waiting'] )
            $result['state'] = 'waiting';
        return $result;
    }

    /** @return bool the object is a page written by this class: the remote id prefix and the site data row holding it */
    public static function isPreparedObject( eZContentObject $object )
    {
        $remoteID = (string) $object->attribute( 'remote_id' );
        if ( strpos( $remoteID, self::PAGE_PREFIX ) !== 0 )
            return false;
        $mark = eZSiteData::fetchByName( self::PREPARED_MARK . (int) $object->attribute( 'id' ) );
        return $mark instanceof eZSiteData && (string) $mark->attribute( 'value' ) === $remoteID;
    }

    /**
     * @return bool the node lies in the tree of a page in preparation that is still hidden: the node itself or a node
     *              above it is hidden and its object is a page written by this class
     */
    public static function inHiddenPageTree( eZContentObjectTreeNode $node )
    {
        $ids = array_filter( array_map( 'intval', explode( '/', trim( (string) $node->attribute( 'path_string' ), '/' ) ) ) );
        if ( !$ids )
            return false;
        $db = eZDB::instance();
        $rows = $db->arrayQuery( 'SELECT contentobject_id FROM ezcontentobject_tree WHERE is_hidden = 1 AND '
            . $db->generateSQLINStatement( array_values( $ids ), 'node_id', false, true, 'int' ) );
        foreach ( (array) $rows as $row )
        {
            $object = eZContentObject::fetch( (int) $row['contentobject_id'] );
            if ( $object instanceof eZContentObject && self::isPreparedObject( $object ) )
                return true;
        }
        return false;
    }

    /**
     * @return string[] every problem of the tree's form, its classes and field identifiers, its refs and its size
     *                  (path: problem), empty when it can be written
     */
    public static function problems( array $tree )
    {
        $problems = array();
        if ( !isset( $tree['key'] ) || !preg_match( '/^[a-f0-9]{8,32}$/', (string) $tree['key'] ) )
            $problems[] = 'key: 8 to 32 hex characters';
        if ( empty( $tree['parent_node_id'] ) || !is_numeric( $tree['parent_node_id'] ) || (int) $tree['parent_node_id'] < 1 )
            $problems[] = 'parent_node_id: the node id of the page\'s location';
        $refs = array();
        $count = 0;
        self::itemProblems( $tree, '', 0, $refs, $count, $problems );
        if ( $count > self::MAX_OBJECTS )
            $problems[] = 'children: at most ' . self::MAX_OBJECTS . ' objects in a page tree, ' . $count . ' given';
        return $problems;
    }

    protected static function itemProblems( $item, $path, $depth, array &$refs, &$count, array &$problems )
    {
        $at = function ( $key ) use ( $path ) { return ( $path === '' ? '' : $path . '.' ) . $key; };
        $count++;
        if ( !is_array( $item ) )
        {
            $problems[] = ( $path === '' ? 'tree' : $path ) . ': an object with class and fields';
            return;
        }
        $class = isset( $item['class'] ) && is_string( $item['class'] ) ? eZContentClass::fetchByIdentifier( $item['class'] ) : null;
        if ( !$class instanceof eZContentClass )
            $problems[] = $at( 'class' ) . ': not a content class';
        if ( !isset( $item['fields'] ) || !is_array( $item['fields'] ) || !$item['fields'] )
            $problems[] = $at( 'fields' ) . ': a map of field identifier to value';
        $valid = $class instanceof eZContentClass ? array_keys( (array) $class->dataMap() ) : null;
        $fieldSets = array( 'fields' => isset( $item['fields'] ) && is_array( $item['fields'] ) ? $item['fields'] : array() );
        if ( isset( $item['translations'] ) && !is_array( $item['translations'] ) )
            $problems[] = $at( 'translations' ) . ': a map of language to fields';
        foreach ( isset( $item['translations'] ) && is_array( $item['translations'] ) ? $item['translations'] : array() as $language => $fields )
        {
            if ( !in_array( (string) $language, eZContentLanguage::fetchLocaleList(), true ) )
                $problems[] = $at( 'translations.' . $language ) . ': not a language of this installation';
            if ( !is_array( $fields ) )
                $problems[] = $at( 'translations.' . $language ) . ': a map of field identifier to value';
            else
                $fieldSets['translations.' . $language] = $fields;
        }
        if ( $valid !== null )
            foreach ( $fieldSets as $where => $fields )
                foreach ( array_diff( array_keys( $fields ), $valid ) as $unknown )
                    $problems[] = $at( $where . '.' . $unknown ) . ': not a field of the class ' . $item['class'];
        if ( isset( $item['ref'] ) && $item['ref'] !== '' )
        {
            if ( !is_string( $item['ref'] ) || !preg_match( '/^item:[1-9]\d*$/', $item['ref'] ) )
                $problems[] = $at( 'ref' ) . ': "item:<n>"';
            elseif ( isset( $refs[$item['ref']] ) )
                $problems[] = $at( 'ref' ) . ': ' . $item['ref'] . ' is used twice';
            else
                $refs[$item['ref']] = true;
        }
        if ( !isset( $item['children'] ) )
            return;
        if ( !is_array( $item['children'] ) )
        {
            $problems[] = $at( 'children' ) . ': a list of objects';
            return;
        }
        if ( $item['children'] && $depth >= self::MAX_DEPTH )
        {
            $problems[] = $at( 'children' ) . ': at most ' . self::MAX_DEPTH . ' levels below the page';
            return;
        }
        foreach ( array_values( $item['children'] ) as $index => $child )
            self::itemProblems( $child, $at( 'children.' . $index ), $depth + 1, $refs, $count, $problems );
    }

    /**
     * One object of the tree: found again by its remote id, else created as a draft below its parent; the page's
     * draft gets the hidden node assignment. Then published as the current user.
     * @return array path, ref, object_id, node_id, version, status (published, pending), translations
     * @throws expAiException
     */
    protected function writeObject( array $item, $path, $remoteID, eZContentObjectTreeNode $parentNode, $language, $isPage )
    {
        $row = array( 'path' => $path, 'ref' => isset( $item['ref'] ) ? (string) $item['ref'] : '', 'object_id' => 0, 'node_id' => 0, 'version' => 0,
                      'status' => '', 'translations' => array() );
        $object = eZContentObject::fetchByRemoteID( $remoteID );
        if ( $object instanceof eZContentObject && (int) $object->attribute( 'status' ) === eZContentObject::STATUS_PUBLISHED )
        {
            if ( !$object->canRead() )
                throw new expAiException( 'Object %id does not exist or you may not read it.', '', 0, array( '%id' => (int) $object->attribute( 'id' ) ) );
            if ( $isPage && !self::isPreparedObject( $object ) )
                throw new expAiException( 'Object %id carries the remote id of this page but was not written as a page in preparation; it is left as it is.',
                                          '', 0, array( '%id' => (int) $object->attribute( 'id' ) ) );
            return array( 'object_id' => (int) $object->attribute( 'id' ), 'node_id' => (int) $object->attribute( 'main_node_id' ),
                          'version' => (int) $object->attribute( 'current_version' ), 'status' => 'published' ) + $row;
        }
        $version = null;
        if ( $object instanceof eZContentObject )
        {
            $version = $object->currentVersion();
            $status = $version ? (int) $version->attribute( 'status' ) : -1;
            if ( $status === eZContentObjectVersion::STATUS_PENDING )
                return array( 'object_id' => (int) $object->attribute( 'id' ), 'version' => (int) $version->attribute( 'version' ), 'status' => 'pending' ) + $row;
            if ( $status !== eZContentObjectVersion::STATUS_DRAFT || (int) $version->attribute( 'creator_id' ) !== (int) eZUser::currentUserID() )
                throw new expAiException( 'Object %id of this page was not published (its version is no longer a draft of yours); it is left as it is.',
                                          '', 0, array( '%id' => (int) $object->attribute( 'id' ) ) );
            // a draft left by an earlier, interrupted write: written again and published
            self::checkWritten( $object, $this->writer->writeFields( $object, $version, $language, $item['fields'] ) );
            $this->writer->updateName( $object, $version, $language );
        }
        else
        {
            list( $object, $version, $written ) = $this->writer->createDraft( $parentNode, (string) $item['class'], $item['fields'], $language );
            self::checkWritten( $object, $written );
            $db = eZDB::instance();
            $db->begin();
            try
            {
                $object->setAttribute( 'remote_id', $remoteID );
                $object->store();
                if ( $isPage )
                {
                    if ( !eZSiteData::fetchByName( self::PREPARED_MARK . (int) $object->attribute( 'id' ) ) )
                        eZSiteData::createNew( self::PREPARED_MARK . (int) $object->attribute( 'id' ), $remoteID );
                    // the kernel sets the new node hidden and invisible in the same publish: never a visible moment
                    foreach ( eZNodeAssignment::fetchForObject( (int) $object->attribute( 'id' ), (int) $version->attribute( 'version' ) ) as $assignment )
                    {
                        $assignment->setAttribute( 'is_hidden', 1 );
                        $assignment->store();
                    }
                }
                $db->commit();
            }
            catch ( Throwable $e )
            {
                if ( $db->transactionCounter() > 0 )
                    $db->rollback();
                throw $e;
            }
        }
        $row['object_id'] = (int) $object->attribute( 'id' );
        $row['version'] = (int) $version->attribute( 'version' );
        $row['status'] = $this->publish( $object, $version, $language, 'create', (int) $parentNode->attribute( 'node_id' ) );
        if ( $row['status'] === 'published' )
        {
            eZContentObject::clearCache( array( $row['object_id'] ) );
            $row['node_id'] = (int) eZContentObject::fetch( $row['object_id'] )->attribute( 'main_node_id' );
        }
        return $row;
    }

    /**
     * The translations of a published object, each a new version published while the page is hidden; a language
     * the object has already is left out.
     * @return array language => status (published, pending, existing)
     */
    protected function writeTranslations( array $item, array $row, array &$result )
    {
        $statuses = array();
        foreach ( isset( $item['translations'] ) ? $item['translations'] : array() as $language => $fields )
        {
            $language = (string) $language;
            eZContentObject::clearCache( array( $row['object_id'] ) );
            $object = eZContentObject::fetch( $row['object_id'] );
            if ( in_array( $language, array_keys( $object->allLanguages() ), true ) )
            {
                $statuses[$language] = 'existing';
                continue;
            }
            $pending = self::pendingVersion( $object, $language );
            if ( $pending )
            {
                $statuses[$language] = 'pending';
                $result['waiting'][] = array( 'path' => $row['path'], 'object_id' => $row['object_id'], 'version' => $pending, 'language' => $language );
                continue;
            }
            list( $version ) = $this->writer->draftFor( $object, $language );
            self::checkWritten( $object, $this->writer->writeFields( $object, $version, $language, $fields ) );
            $this->writer->updateName( $object, $version, $language );
            $statuses[$language] = $this->publish( $object, $version, $language, 'update', 0 );
            if ( $statuses[$language] !== 'published' )
                $result['waiting'][] = array( 'path' => $row['path'], 'object_id' => $row['object_id'], 'version' => (int) $version->attribute( 'version' ),
                                              'language' => $language );
        }
        return $statuses;
    }

    /**
     * @param array $written the result of expAiContentWriter::writeFields()
     * @throws expAiException when a field could not be written (the draft is left; writing the tree again retries it)
     */
    protected static function checkWritten( eZContentObject $object, array $written )
    {
        if ( !empty( $written['errors'] ) )
            throw new expAiException( 'Fields of object %id could not be written: %errors', '', 0, array( '%id' => (int) $object->attribute( 'id' ),
                '%errors' => implode( '; ', array_map( function ( $k, $v ) { return "$k: $v"; }, array_keys( $written['errors'] ), $written['errors'] ) ) ) );
    }

    /** @return int the version of the object in the language that waits for approval (0: none) */
    public static function pendingVersion( eZContentObject $object, $language )
    {
        foreach ( (array) $object->versions() as $version )
            if ( (int) $version->attribute( 'status' ) === eZContentObjectVersion::STATUS_PENDING && $version->initialLanguageCode() === $language )
                return (int) $version->attribute( 'version' );
        return 0;
    }

    /**
     * Publishes a version written to an object of the page (a text changed after the tree was written, e.g. its meta
     * fields) as the current user, while the page is still hidden.
     * @return string published or pending
     * @throws expAiException
     */
    public function publishVersion( eZContentObject $object, eZContentObjectVersion $version, $language )
    {
        return $this->publish( $object, $version, $language, 'update', 0 );
    }

    /**
     * @return string published or pending
     * @throws expAiException for empty required fields, a missing right, or a publication that did not happen
     */
    protected function publish( eZContentObject $object, eZContentObjectVersion $version, $language, $action, $parentNodeID )
    {
        $missing = $this->writer->missingRequired( $object, $version );
        if ( $missing )
            throw new expAiException( 'Required fields of object %id are empty: %fields.', '', 0,
                                      array( '%id' => (int) $object->attribute( 'id' ), '%fields' => implode( ', ', $missing ) ) );
        if ( !expAiPublisher::canAct( $object, $version ) )
            throw new expAiException( 'You may not publish object %id.', '', 0, array( '%id' => (int) $object->attribute( 'id' ) ) );
        $status = expAiPublisher::runPublish( (int) $object->attribute( 'id' ), (int) $version->attribute( 'version' ) );
        if ( $status === eZContentObjectVersion::STATUS_PUBLISHED )
            $result = 'published';
        elseif ( $status === eZContentObjectVersion::STATUS_PENDING )
            $result = 'pending';
        else
            throw new expAiException( 'Object %id was not published (a workflow stopped it); it is left as a draft.', '', 0, array( '%id' => (int) $object->attribute( 'id' ) ) );
        if ( class_exists( 'expAiDraftLog' ) )
            expAiDraftLog::record( array( 'contentobject_id' => (int) $object->attribute( 'id' ), 'version' => (int) $version->attribute( 'version' ),
                                          'user_id' => (int) eZUser::currentUserID(), 'parent_node_id' => (int) $parentNodeID,
                                          'language_code' => (string) $language, 'action' => $action, 'source' => 'vector',
                                          'status' => $result === 'published' ? expAiDraftLog::STATUS_PUBLISHED : expAiDraftLog::STATUS_PENDING ) + $this->log );
        return $result;
    }
}
