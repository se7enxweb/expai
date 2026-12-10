<?php
/**
 * File containing the expAiLayoutChange class.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * The staged change kind "layout": create_layout_draft and update_layout_draft in a thread
 * with staged review store one expai_change per layout instead of writing it. The row carries
 *
 *   datatype, attribute_identifier   "layout"
 *   new_key                          a key of 16 hex characters for a proposed new layout, "layout-<id>" for a change
 *                                    of an existing layout draft (a second proposal replaces the open one)
 *   parent_node_id                   the page the layout is (or will be) attached to, 0 for none
 *   language_code                    the main language of the layout
 *   base_version                     the id of the layout draft a patch changes (0 for a new layout)
 *   base_hash                        sha256 of baseValue(): the patched blocks as they were when proposed
 *   proposed                         the payload (encode()): action create with plan, refs, node_id and an optional
 *                                    page tree (written hidden first, expAiPageTree), or action update with layout_id
 *                                    and patch, exactly as the layout services take them
 *   hunks_json                       one part for the whole layout (hunks()), with the preview: zone, block,
 *                                    parameter, translations per language, and for a patch the value before
 *   applied_version                  the id of the layout draft the accepted change was written into
 *
 * The editor accepts or rejects the layout as a whole; writing it is one call of the layout services as the editor.
 */
class expAiLayoutChange
{
    /** The datatype and attribute identifier of a layout change. */
    const KIND = 'layout';

    /** @return bool the change is a layout change */
    public static function isLayout( expAiChange $change )
    {
        return (string) $change->attribute( 'datatype' ) === self::KIND;
    }

    /** @return string the key of a change of an existing layout draft */
    public static function updateKey( $layoutID )
    {
        return 'layout-' . (int) $layoutID;
    }

    /** @return bool the key names a proposed new layout */
    public static function isCreateKey( $key )
    {
        return (bool) preg_match( '/^[a-f0-9]{16}$/', (string) $key );
    }

    /**
     * @param array $tree the page tree written hidden before the layout (expAiPageTree), empty for none; its refs
     *                    resolve the plan's "item:<n>" and its page becomes the node the layout is attached to
     * @param array $sources the web pages the plan used (url, title, used_for); noted on every draft written for the page tree
     * @return array the payload of a new layout
     */
    public static function createPayload( array $plan, array $refs, $nodeID, array $tree = array(), array $sources = array() )
    {
        $payload = array( 'action' => 'create', 'plan' => $plan, 'refs' => $refs, 'node_id' => (int) $nodeID );
        if ( $tree )
            $payload['tree'] = $tree;
        if ( $sources = expAiLayoutPlan::sources( $sources ) )
            $payload['sources'] = $sources;
        return $payload;
    }

    /** @return array the payload of a change of a layout draft */
    public static function updatePayload( $layoutID, array $patch )
    {
        return array( 'action' => 'update', 'layout_id' => (int) $layoutID, 'patch' => $patch );
    }

    /** @return string the payload as stored */
    public static function encode( array $payload )
    {
        return (string) json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    }

    /**
     * @return array the payload of a layout change
     * @throws expAiException when it is not one this class wrote
     */
    public static function payload( expAiChange $change )
    {
        $payload = json_decode( (string) $change->attribute( 'proposed' ), true );
        $action = is_array( $payload ) && isset( $payload['action'] ) ? $payload['action'] : '';
        if ( $action === 'create' && isset( $payload['plan'] ) && is_array( $payload['plan'] ) )
            return self::createPayload( $payload['plan'], isset( $payload['refs'] ) && is_array( $payload['refs'] ) ? $payload['refs'] : array(),
                                        isset( $payload['node_id'] ) ? (int) $payload['node_id'] : 0,
                                        isset( $payload['tree'] ) && is_array( $payload['tree'] ) ? $payload['tree'] : array(),
                                        isset( $payload['sources'] ) && is_array( $payload['sources'] ) ? $payload['sources'] : array() );
        if ( $action === 'update' && !empty( $payload['layout_id'] ) && isset( $payload['patch'] ) && is_array( $payload['patch'] ) )
            return self::updatePayload( (int) $payload['layout_id'], $payload['patch'] );
        throw new expAiException( 'This layout change cannot be read; reject it and ask for a new proposal.' );
    }

    /**
     * @param string $mainLanguage the main language of the layout (of the plan for a new one)
     * @return string[] the languages the payload writes in: the main language for parameters, positions and
     *                  collections, each language of a translation
     */
    public static function languages( array $payload, $mainLanguage )
    {
        $languages = array();
        $blocks = array();
        if ( $payload['action'] === 'create' )
        {
            $languages[] = (string) $mainLanguage;
            foreach ( isset( $payload['plan']['zones'] ) && is_array( $payload['plan']['zones'] ) ? $payload['plan']['zones'] : array() as $list )
                foreach ( is_array( $list ) ? $list : array() as $block )
                    $blocks[] = $block;
        }
        else
        {
            foreach ( isset( $payload['patch']['blocks'] ) && is_array( $payload['patch']['blocks'] ) ? $payload['patch']['blocks'] : array() as $block )
            {
                if ( is_array( $block ) && array_intersect_key( $block, array( 'parameters' => true, 'position' => true, 'collection' => true ) ) )
                    $languages[] = (string) $mainLanguage;
                $blocks[] = $block;
            }
        }
        foreach ( $blocks as $block )
            if ( is_array( $block ) && isset( $block['translations'] ) && is_array( $block['translations'] ) )
                $languages = array_merge( $languages, array_map( 'strval', array_keys( $block['translations'] ) ) );
        return array_values( array_unique( $languages ) );
    }

    /* -------------------------------------------------------------- preview */

    /** @return array the preview of a new layout: every block of every zone with every value */
    public static function createPreview( array $plan, $nodeID )
    {
        $zones = array();
        foreach ( isset( $plan['zones'] ) && is_array( $plan['zones'] ) ? $plan['zones'] : array() as $zone => $list )
        {
            $blocks = array();
            foreach ( is_array( $list ) ? array_values( $list ) : array() as $index => $block )
            {
                $block = is_array( $block ) ? $block : array();
                $parameters = array();
                foreach ( isset( $block['parameters'] ) && is_array( $block['parameters'] ) ? $block['parameters'] : array() as $name => $value )
                    $parameters[] = array( 'name' => (string) $name, 'base' => null, 'prop' => self::text( $value ) );
                $translations = array();
                foreach ( isset( $block['translations'] ) && is_array( $block['translations'] ) ? $block['translations'] : array() as $language => $values )
                    foreach ( is_array( $values ) ? $values : array() as $name => $value )
                        $translations[] = array( 'language' => (string) $language, 'name' => (string) $name, 'base' => null, 'prop' => self::text( $value ) );
                $blocks[] = array( 'path' => 'zones.' . $zone . '.' . $index, 'id' => 0,
                                   'definition' => isset( $block['definition'] ) ? (string) $block['definition'] : '',
                                   'view_type' => isset( $block['view_type'] ) && is_string( $block['view_type'] ) ? $block['view_type'] : 'default',
                                   'op' => 'insert', 'number' => $index + 1, 'parameters' => $parameters, 'translations' => $translations, 'position' => null,
                                   'collection' => isset( $block['collection'] ) ? array( 'base' => null, 'prop' => self::collectionText( $block['collection'] ) ) : null );
            }
            $zones[] = array( 'zone' => (string) $zone, 'blocks' => $blocks );
        }
        return array( 'action' => 'create', 'layout_id' => 0, 'node_id' => (int) $nodeID,
                      'name' => isset( $plan['name'] ) ? (string) $plan['name'] : '', 'layout_type' => isset( $plan['layout_type'] ) ? (string) $plan['layout_type'] : '',
                      'main_language' => isset( $plan['main_language'] ) ? (string) $plan['main_language'] : '', 'zones' => $zones );
    }

    /**
     * @param array $layout the answer of the service "layout" for the draft
     * @return array the preview of a patch: the blocks it changes, in the order of the layout, with each value that
     *               differs from the draft (before and after); a block without a difference is left out
     */
    public static function updatePreview( array $layout, array $patch )
    {
        $changes = isset( $patch['blocks'] ) && is_array( $patch['blocks'] ) ? $patch['blocks'] : array();
        $zones = array();
        foreach ( isset( $layout['zones'] ) && is_array( $layout['zones'] ) ? $layout['zones'] : array() as $zone )
        {
            $blocks = array();
            foreach ( isset( $zone['blocks'] ) && is_array( $zone['blocks'] ) ? array_values( $zone['blocks'] ) : array() as $index => $block )
            {
                $id = isset( $block['id'] ) ? (int) $block['id'] : 0;
                if ( !isset( $changes[(string) $id] ) || !is_array( $changes[(string) $id] ) )
                    continue;
                $data = $changes[(string) $id];
                $parameters = array();
                foreach ( isset( $data['parameters'] ) && is_array( $data['parameters'] ) ? $data['parameters'] : array() as $name => $value )
                {
                    $base = isset( $block['parameters'][$name] ) ? self::text( $block['parameters'][$name] ) : null;
                    if ( $base !== self::text( $value ) )
                        $parameters[] = array( 'name' => (string) $name, 'base' => $base, 'prop' => self::text( $value ) );
                }
                $translations = array();
                foreach ( isset( $data['translations'] ) && is_array( $data['translations'] ) ? $data['translations'] : array() as $language => $values )
                    foreach ( is_array( $values ) ? $values : array() as $name => $value )
                    {
                        $base = isset( $block['translations'][$language][$name] ) ? self::text( $block['translations'][$language][$name] ) : null;
                        if ( $base !== self::text( $value ) )
                            $translations[] = array( 'language' => (string) $language, 'name' => (string) $name, 'base' => $base, 'prop' => self::text( $value ) );
                    }
                $position = null;
                if ( isset( $data['position'] ) && (int) $data['position'] !== ( isset( $block['position'] ) ? (int) $block['position'] : 0 ) )
                    $position = array( 'base' => isset( $block['position'] ) ? (int) $block['position'] : 0, 'prop' => (int) $data['position'] );
                $collection = null;
                if ( isset( $data['collection'] ) )
                {
                    $base = isset( $block['collection'] ) && is_array( $block['collection'] ) ? self::storedCollectionText( $block['collection'] ) : null;
                    $prop = self::collectionText( $data['collection'] );
                    if ( $base !== $prop )
                        $collection = array( 'base' => $base, 'prop' => $prop );
                }
                if ( !$parameters && !$translations && !$position && !$collection )
                    continue;
                $blocks[] = array( 'path' => 'block ' . $id, 'id' => $id, 'definition' => isset( $block['definition'] ) ? (string) $block['definition'] : '',
                                   'view_type' => isset( $block['view_type'] ) ? (string) $block['view_type'] : 'default', 'op' => 'change', 'number' => $index + 1,
                                   'parameters' => $parameters, 'translations' => $translations, 'position' => $position, 'collection' => $collection );
            }
            if ( $blocks )
                $zones[] = array( 'zone' => isset( $zone['identifier'] ) ? (string) $zone['identifier'] : '', 'blocks' => $blocks );
        }
        return array( 'action' => 'update', 'layout_id' => isset( $layout['id'] ) ? (int) $layout['id'] : 0, 'node_id' => self::nodeOf( $layout ),
                      'name' => isset( $layout['name'] ) ? (string) $layout['name'] : '', 'layout_type' => isset( $layout['layout_type'] ) ? (string) $layout['layout_type'] : '',
                      'main_language' => isset( $layout['main_language'] ) ? (string) $layout['main_language'] : '', 'zones' => $zones );
    }

    /** @return int the first node a rule of the layout points to (or waits to point to), 0 for none */
    public static function nodeOf( array $layout )
    {
        foreach ( isset( $layout['rules'] ) && is_array( $layout['rules'] ) ? $layout['rules'] : array() as $rule )
            foreach ( isset( $rule['targets'] ) && is_array( $rule['targets'] ) ? $rule['targets'] : array() as $target )
                if ( isset( $target['type'], $target['value'] ) && $target['type'] === 'node' && (int) $target['value'] > 0 )
                    return (int) $target['value'];
        return 0;
    }

    /** @return int the blocks of a preview */
    public static function blockCount( array $preview )
    {
        $n = 0;
        foreach ( isset( $preview['zones'] ) ? $preview['zones'] : array() as $zone )
            $n += count( $zone['blocks'] );
        return $n;
    }

    /**
     * @param array $layout the answer of the service "layout"
     * @return string what a patch is checked against when it is written: the blocks it names as they are (parameters,
     *                translations, position, collection); a change of another block does not count
     */
    public static function baseValue( array $layout, array $patch )
    {
        $ids = array_map( 'strval', array_keys( isset( $patch['blocks'] ) && is_array( $patch['blocks'] ) ? $patch['blocks'] : array() ) );
        $state = array();
        foreach ( isset( $layout['zones'] ) && is_array( $layout['zones'] ) ? $layout['zones'] : array() as $zone )
            foreach ( isset( $zone['blocks'] ) && is_array( $zone['blocks'] ) ? $zone['blocks'] : array() as $block )
                if ( isset( $block['id'] ) && in_array( (string) $block['id'], $ids, true ) )
                    $state[(string) $block['id']] = array( 'parameters' => self::sorted( isset( $block['parameters'] ) ? $block['parameters'] : array() ),
                                                           'translations' => self::sorted( isset( $block['translations'] ) ? $block['translations'] : array() ),
                                                           'position' => isset( $block['position'] ) ? (int) $block['position'] : 0,
                                                           'collection' => isset( $block['collection'] ) ? $block['collection'] : null );
        ksort( $state );
        return (string) json_encode( array( 'layout' => isset( $layout['id'] ) ? (int) $layout['id'] : 0, 'blocks' => $state ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    }

    /* ---------------------------------------------------------------- hunks */

    /**
     * The one part of a layout change: the whole layout is accepted or rejected. Its id follows the proposal and what
     * it was compared with, so a proposal staged again unchanged keeps the editor's decision, and a different one (or
     * the same against a layout draft that changed) is reviewed again.
     * @param array $previous the hunks of the open change this proposal replaces
     * @return array list with one hunk for hunks_json
     */
    public static function hunks( array $preview, $proposed, array $previous = array() )
    {
        $id = 'layout-' . substr( hash( 'sha256', (string) $proposed . "\n" . json_encode( $preview ) ), 0, 12 );
        $decision = 'pending';
        foreach ( $previous as $hunk )
            if ( isset( $hunk['id'], $hunk['decision'] ) && (string) $hunk['id'] === $id )
                $decision = (string) $hunk['decision'];
        list( $base, $prop ) = self::lines( $preview );
        return array( array( 'id' => $id, 'op' => $preview['action'] === 'create' ? 'insert' : 'replace', 'base' => array(), 'prop' => array(),
                             'base_text' => expAiText::cut( $base, 8000 ), 'prop_text' => expAiText::cut( $prop, 8000 ),
                             'context_before' => '', 'context_after' => '', 'mergeable' => true, 'chars' => mb_strlen( $prop, 'UTF-8' ),
                             'loses' => array(), 'decision' => $decision, 'edited' => false, 'layout' => $preview ) );
    }

    /** @return array( string before, string after ): the preview as text, one line per value ("zone · block n · name: value") */
    public static function lines( array $preview )
    {
        $base = array();
        $prop = array();
        foreach ( $preview['zones'] as $zone )
            foreach ( $zone['blocks'] as $block )
            {
                $head = $zone['zone'] . ' · ' . $block['definition'] . ' ' . (int) $block['number'] . ' · ';
                $rows = array();
                foreach ( $block['parameters'] as $p )
                    $rows[] = array( $p['name'], $p['base'], $p['prop'] );
                foreach ( $block['translations'] as $t )
                    $rows[] = array( $t['name'] . ' (' . $t['language'] . ')', $t['base'], $t['prop'] );
                if ( $block['position'] )
                    $rows[] = array( 'position', (string) $block['position']['base'], (string) $block['position']['prop'] );
                if ( $block['collection'] )
                    $rows[] = array( 'items', $block['collection']['base'], $block['collection']['prop'] );
                if ( !$rows )
                    $rows[] = array( 'block', null, (string) $block['view_type'] );
                foreach ( $rows as $row )
                {
                    if ( $preview['action'] !== 'create' )
                        $base[] = $head . $row[0] . ': ' . ( $row[1] === null ? '' : expAiText::oneLine( $row[1] ) );
                    $prop[] = $head . $row[0] . ': ' . expAiText::oneLine( (string) $row[2] );
                }
            }
        return array( implode( "\n", $base ), implode( "\n", $prop ) );
    }

    /* -------------------------------------------------------------- helpers */

    /** @return string a value as text (a list as JSON) */
    protected static function text( $value )
    {
        if ( is_bool( $value ) )
            return $value ? '1' : '0';
        if ( is_scalar( $value ) || $value === null )
            return (string) $value;
        return (string) json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    }

    /** @return string a collection of a plan or patch as text */
    protected static function collectionText( $collection )
    {
        if ( !is_array( $collection ) )
            return self::text( $collection );
        $type = isset( $collection['type'] ) ? (string) $collection['type'] : '';
        if ( $type === 'manual' )
        {
            $items = array();
            foreach ( isset( $collection['items'] ) && is_array( $collection['items'] ) ? $collection['items'] : array() as $item )
            {
                $object = is_array( $item ) && isset( $item['object'] ) ? $item['object'] : '';
                $items[] = is_string( $object ) && strncmp( $object, 'item:', 5 ) === 0 ? $object : 'object ' . self::text( $object );
            }
            return 'manual: ' . implode( ', ', $items );
        }
        if ( $type === 'query' )
        {
            $query = isset( $collection['query'] ) && is_array( $collection['query'] ) ? $collection['query'] : array();
            return self::queryText( isset( $query['type'] ) ? (string) $query['type'] : '', isset( $query['parameters'] ) && is_array( $query['parameters'] ) ? $query['parameters'] : array() );
        }
        return self::text( $collection );
    }

    /** @return string a collection as the service "layout" reports it, as text in the form of collectionText() */
    protected static function storedCollectionText( array $collection )
    {
        if ( isset( $collection['query'] ) && is_array( $collection['query'] ) )
            return self::queryText( isset( $collection['query']['type'] ) ? (string) $collection['query']['type'] : '',
                                    isset( $collection['query']['parameters'] ) && is_array( $collection['query']['parameters'] ) ? $collection['query']['parameters'] : array() );
        $items = array();
        foreach ( isset( $collection['items'] ) && is_array( $collection['items'] ) ? $collection['items'] : array() as $item )
            $items[] = 'object ' . ( isset( $item['value_id'] ) ? (int) $item['value_id'] : 0 );
        return 'manual: ' . implode( ', ', $items );
    }

    protected static function queryText( $type, array $parameters )
    {
        $pairs = array();
        foreach ( $parameters as $name => $value )
            $pairs[] = $name . '=' . self::text( $value );
        return 'query ' . $type . ( $pairs ? ' (' . implode( ', ', $pairs ) . ')' : '' );
    }

    /** @return mixed the value with its maps sorted by key, so equal content gives equal text */
    protected static function sorted( $value )
    {
        if ( !is_array( $value ) )
            return is_scalar( $value ) || $value === null ? self::text( $value ) : $value;
        ksort( $value );
        foreach ( $value as $key => $item )
            $value[$key] = self::sorted( $item );
        return $value;
    }
}
