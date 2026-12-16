<?php
/**
 * File containing the expAiFieldProvenance class.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * Which fields of a version the assistant wrote (table expai_field_provenance): one row per object, version,
 * language and class attribute. The mark is evaluated when it is shown, from the stored fingerprint of the value,
 * so an edit by a person and a new version with the same value need no hook (states()).
 *
 * state: proposed (suggested in the edit form, not known to be stored), ai (written by the assistant),
 *        checked (a person confirmed the text)
 * shown state (states()): ai, checked, human, empty
 */
class expAiFieldProvenance extends eZPersistentObject
{
    const STATE_PROPOSED = 'proposed';
    const STATE_AI = 'ai';
    const STATE_CHECKED = 'checked';
    const STATE_HUMAN = 'human';
    const STATE_EMPTY = 'empty';

    const ACTION_NONE = 'none';
    const ACTION_REWRITE = 'rewrite';
    const ACTION_DELETE = 'delete';

    /** @var array "objectID:version:language" => array( class attribute id => shown state ) */
    protected static $Memo = array();

    /** @var bool|null whether the table exists (checked once per request) */
    protected static $TableExists = null;

    public static function definition()
    {
        $int = function ( $name ) { return array( 'name' => $name, 'datatype' => 'integer', 'default' => 0, 'required' => true ); };
        $str = function ( $name, $default = '' ) { return array( 'name' => $name, 'datatype' => 'string', 'default' => $default, 'required' => true ); };
        return array(
            'fields' => array(
                'id' => $int( 'ID' ),
                'draft_log_id' => $int( 'DraftLogID' ),
                'contentobject_id' => $int( 'ContentObjectID' ),
                'version' => $int( 'Version' ),
                'language_code' => $str( 'LanguageCode' ),
                'contentclassattribute_id' => $int( 'ContentClassAttributeID' ),
                'state' => $str( 'State', self::STATE_AI ),
                'proposed_hash' => $str( 'ProposedHash' ),
                'value_hash' => $str( 'ValueHash' ),
                'source' => $str( 'Source' ),
                'user_id' => $int( 'UserID' ),
                'created' => $int( 'Created' ),
                'modified' => $int( 'Modified' ),
            ),
            'keys' => array( 'id' ),
            'increment_key' => 'id',
            'class_name' => 'expAiFieldProvenance',
            'sort' => array( 'id' => 'asc' ),
            'name' => 'expai_field_provenance',
        );
    }

    /**
     * @return string fingerprint of the stored value: sha1 of the data type string, a line feed and toString()
     */
    public static function fingerprint( eZContentObjectAttribute $attribute )
    {
        return sha1( $attribute->attribute( 'data_type_string' ) . "\n" . $attribute->toString() );
    }

    /**
     * @param string $text a value or suggestion, with or without markup
     * @return string sha1 of the plain text: tags stripped, entities decoded, whitespace collapsed, trimmed
     */
    public static function plainHash( $text )
    {
        $plain = html_entity_decode( strip_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $plain = trim( preg_replace( '/[\s\x{00A0}]+/u', ' ', $plain ) );
        return sha1( $plain );
    }

    /**
     * The mark of a field, from the row that counts and the current value. Pure, no database.
     *
     * @param array|null $row the row (state, value_hash, proposed_hash), null when there is none
     * @param string $fingerprint fingerprint of the stored value now
     * @param string $plainHash plainHash() of the stored value now
     * @param bool $hasContent whether the attribute has content
     * @return array array( 'state' => ai|checked|human|empty, 'action' => none|rewrite|delete ): the caller sets the
     *               row to ai with value_hash = the fingerprint on "rewrite" and removes it on "delete"; a deleted
     *               proposal is evaluated like a field without a row
     */
    public static function decide( $row, $fingerprint, $plainHash, $hasContent )
    {
        $state = is_array( $row ) ? (string) $row['state'] : '';
        if ( $state === self::STATE_PROPOSED )
        {
            if ( $hasContent && (string) $row['proposed_hash'] === (string) $plainHash )
                return array( 'state' => self::STATE_AI, 'action' => self::ACTION_REWRITE );
            return array( 'state' => $hasContent ? self::STATE_HUMAN : self::STATE_EMPTY, 'action' => self::ACTION_DELETE );
        }
        if ( $state === self::STATE_AI || $state === self::STATE_CHECKED )
        {
            if ( (string) $row['value_hash'] === (string) $fingerprint )
                return array( 'state' => $state, 'action' => self::ACTION_NONE );
            // a suggestion made over a marked field and then taken
            if ( $hasContent && (string) $row['proposed_hash'] !== '' && (string) $row['proposed_hash'] === (string) $plainHash )
                return array( 'state' => self::STATE_AI, 'action' => self::ACTION_REWRITE );
            return array( 'state' => self::STATE_HUMAN, 'action' => self::ACTION_NONE );
        }
        return array( 'state' => $hasContent ? self::STATE_HUMAN : self::STATE_EMPTY, 'action' => self::ACTION_NONE );
    }

    /**
     * Records a value the assistant stored (state ai).
     * @param string $fingerprint fingerprint() of the attribute as stored
     */
    public static function recordWritten( $objectID, $version, $language, $attributeID, $fingerprint, $draftLogID = 0, $userID = 0, $source = '' )
    {
        return self::store_( $objectID, $version, $language, $attributeID, array(
            'state' => self::STATE_AI, 'value_hash' => $fingerprint, 'proposed_hash' => '',
            'draft_log_id' => (int) $draftLogID, 'user_id' => (int) $userID, 'source' => (string) $source ) );
    }

    /**
     * Records a suggestion that is not known to be stored yet (state proposed).
     * @param string $proposedHash plainHash() of the suggested text
     */
    public static function recordProposed( $objectID, $version, $language, $attributeID, $proposedHash, $draftLogID = 0, $userID = 0, $source = '' )
    {
        // a field marked ai or checked, in this or an older version, keeps its mark: a rejected suggestion must not erase it
        $counting = null;
        if ( self::tableExists() )
        {
            $rows = (array) eZPersistentObject::fetchObjectList( self::definition(), null,
                array( 'contentobject_id' => (int) $objectID, 'language_code' => (string) $language,
                       'contentclassattribute_id' => (int) $attributeID, 'version' => array( '<=', (int) $version ) ),
                array( 'version' => 'desc' ) );
            foreach ( $rows as $row )
                if ( (int) $row->attribute( 'version' ) === (int) $version || $row->attribute( 'state' ) !== self::STATE_PROPOSED )
                {
                    $counting = $row;
                    break;
                }
        }
        if ( $counting && in_array( $counting->attribute( 'state' ), array( self::STATE_AI, self::STATE_CHECKED ), true ) )
            return self::store_( $objectID, $version, $language, $attributeID, array(
                'state' => $counting->attribute( 'state' ), 'value_hash' => $counting->attribute( 'value_hash' ),
                'proposed_hash' => $proposedHash, 'draft_log_id' => (int) $counting->attribute( 'draft_log_id' ),
                'user_id' => (int) $counting->attribute( 'user_id' ), 'source' => (string) $counting->attribute( 'source' ) ) );
        return self::store_( $objectID, $version, $language, $attributeID, array(
            'state' => self::STATE_PROPOSED, 'value_hash' => '', 'proposed_hash' => $proposedHash,
            'draft_log_id' => (int) $draftLogID, 'user_id' => (int) $userID, 'source' => (string) $source ) );
    }

    /**
     * A person confirmed the text: state checked for the current value.
     * @param string $fingerprint fingerprint() of the attribute now
     */
    public static function setChecked( $objectID, $version, $language, $attributeID, $fingerprint, $userID = 0 )
    {
        return self::store_( $objectID, $version, $language, $attributeID, array(
            'state' => self::STATE_CHECKED, 'value_hash' => $fingerprint, 'proposed_hash' => '', 'user_id' => (int) $userID ) );
    }

    /**
     * A field was restored from an earlier version: its row in the version becomes the row that counted there, or
     * goes away when that version carried no mark (a suggestion never counts).
     * @param int $fromVersion the version the value was restored from (0: none, the field is emptied)
     */
    public static function restoreFrom( $objectID, $version, $fromVersion, $language, $attributeID )
    {
        if ( !self::tableExists() )
            return;
        $key = array( 'contentobject_id' => (int) $objectID, 'version' => (int) $version,
                      'language_code' => (string) $language, 'contentclassattribute_id' => (int) $attributeID );
        $own = eZPersistentObject::fetchObject( self::definition(), null, $key );
        if ( $own )
            $own->remove();
        $source = null;
        if ( (int) $fromVersion > 0 )
        {
            $rows = (array) eZPersistentObject::fetchObjectList( self::definition(), null,
                array( 'contentobject_id' => (int) $objectID, 'language_code' => (string) $language,
                       'contentclassattribute_id' => (int) $attributeID, 'version' => array( '<=', (int) $fromVersion ) ),
                array( 'version' => 'desc' ) );
            foreach ( $rows as $row )
                if ( $row->attribute( 'state' ) !== self::STATE_PROPOSED )
                {
                    $source = $row;
                    break;
                }
        }
        if ( $source )
            self::store_( $objectID, $version, $language, $attributeID, array(
                'state' => $source->attribute( 'state' ), 'value_hash' => $source->attribute( 'value_hash' ), 'proposed_hash' => '',
                'draft_log_id' => (int) $source->attribute( 'draft_log_id' ), 'user_id' => (int) $source->attribute( 'user_id' ),
                'source' => (string) $source->attribute( 'source' ) ) );
        self::$Memo = array();
    }

    /** Removes the rows of a version (a draft that is removed): they must not count for the versions after it. */
    public static function forgetVersion( $objectID, $version )
    {
        if ( !self::tableExists() )
            return;
        eZPersistentObject::removeObject( self::definition(), array( 'contentobject_id' => (int) $objectID, 'version' => (int) $version ) );
        self::$Memo = array();
    }

    /**
     * One row per field and version: updates the row of the unique key or creates it.
     * @return expAiFieldProvenance|null null without the table
     */
    protected static function store_( $objectID, $version, $language, $attributeID, array $values )
    {
        if ( !self::tableExists() )
            return null;
        $key = array( 'contentobject_id' => (int) $objectID, 'version' => (int) $version,
                      'language_code' => (string) $language, 'contentclassattribute_id' => (int) $attributeID );
        $row = eZPersistentObject::fetchObject( self::definition(), null, $key );
        $now = time();
        if ( !$row )
            $row = new self( $key + array( 'created' => $now ) );
        foreach ( $values as $name => $value )
            $row->setAttribute( $name, $value );
        $row->setAttribute( 'modified', $now );
        $row->store();
        self::$Memo = array();
        return $row;
    }

    /**
     * The mark of every field of a version, one query per call, kept for the request.
     *
     * @param eZContentObject $object
     * @param int $version
     * @param string $language
     * @return array class attribute id => ai|checked|human|empty; no marks (empty array) without the table
     */
    public static function states( eZContentObject $object, $version, $language )
    {
        $objectID = (int) $object->attribute( 'id' );
        $version = (int) $version;
        $memoKey = $objectID . ':' . $version . ':' . $language;
        if ( isset( self::$Memo[$memoKey] ) )
            return self::$Memo[$memoKey];
        if ( !self::tableExists() )
            return array();

        $rows = (array) eZPersistentObject::fetchObjectList( self::definition(), null,
            array( 'contentobject_id' => $objectID, 'language_code' => (string) $language, 'version' => array( '<=', $version ) ),
            array( 'version' => 'desc' ) );
        $versions = array();
        foreach ( $rows as $row )
            $versions[(int) $row->attribute( 'version' )] = true;
        $created = $versions ? self::versionCreated( $objectID ) : array();
        $status = $versions ? self::versionStatus( $objectID ) : array();

        // the highest version that counts, per attribute (the rows come newest first)
        $counting = array();
        foreach ( $rows as $row )
        {
            $attributeID = (int) $row->attribute( 'contentclassattribute_id' );
            if ( isset( $counting[$attributeID] ) )
                continue;
            $rowVersion = (int) $row->attribute( 'version' );
            if ( !expAiDraftLog::belongsToVersion( (int) $row->attribute( 'created' ), isset( $created[$rowVersion] ) ? $created[$rowVersion] : 0 ) )
                continue;
            // a suggestion counts only in the version it was made for; it must not hide an older ai/checked row
            if ( $row->attribute( 'state' ) === self::STATE_PROPOSED && $rowVersion !== $version )
                continue;
            // an open draft of another branch (the translation sync's, a colleague's) is not where this version came from
            if ( $rowVersion !== $version && !self::inLine( isset( $status[$rowVersion] ) ? $status[$rowVersion] : null ) )
                continue;
            $counting[$attributeID] = $row;
        }

        $result = array();
        $versionObject = $object->version( $version );
        $attributes = $versionObject ? $versionObject->contentObjectAttributes( $language ) : array();
        foreach ( (array) $attributes as $attribute )
        {
            $attributeID = (int) $attribute->attribute( 'contentclassattribute_id' );
            $row = isset( $counting[$attributeID] ) ? $counting[$attributeID] : null;
            $hasContent = (bool) $attribute->hasContent();
            $decision = self::decide( $row ? array(
                    'state' => $row->attribute( 'state' ), 'value_hash' => $row->attribute( 'value_hash' ),
                    'proposed_hash' => $row->attribute( 'proposed_hash' ) ) : null,
                $row ? self::fingerprint( $attribute ) : '', $row ? self::plainHash( $attribute->toString() ) : '', $hasContent );
            if ( $row && $decision['action'] === self::ACTION_REWRITE )
            {
                $row->setAttribute( 'state', self::STATE_AI );
                $row->setAttribute( 'proposed_hash', '' );
                $row->setAttribute( 'value_hash', self::fingerprint( $attribute ) );
                $row->setAttribute( 'modified', time() );
                $row->store();
            }
            elseif ( $row && $decision['action'] === self::ACTION_DELETE )
                $row->remove();
            $result[$attributeID] = $decision['state'];
        }
        return self::$Memo[$memoKey] = $result;
    }

    /**
     * Deletes the rows of content objects that no longer exist (removed or purged from the trash).
     *
     * @return int number of rows deleted
     */
    public static function pruneRemovedObjects()
    {
        if ( !self::tableExists() )
            return 0;
        $db = eZDB::instance();
        $from = ' FROM expai_field_provenance WHERE contentobject_id NOT IN ( SELECT id FROM ezcontentobject )';
        $count = (int) $db->arrayQuery( 'SELECT COUNT(*) AS c' . $from )[0]['c'];
        if ( $count > 0 )
            $db->query( 'DELETE' . $from );
        return $count;
    }

    /** @return array version => created of every version of the object */
    /**
     * Whether a row of an older version can carry over to a newer one: that version was published (it is published or
     * archived), or it is gone (its rows were kept, as before). An open draft, a draft waiting in a workflow or a
     * rejected one is another branch. Pure.
     *
     * @param int|null $status the version's status, null when the version no longer exists
     */
    public static function inLine( $status )
    {
        return $status === null || in_array( (int) $status, array( eZContentObjectVersion::STATUS_PUBLISHED, eZContentObjectVersion::STATUS_ARCHIVED ), true );
    }

    /** @return array version => status of every version of the object */
    protected static function versionStatus( $objectID )
    {
        $rows = (array) eZPersistentObject::fetchObjectList( eZContentObjectVersion::definition(), array( 'version', 'status' ),
            array( 'contentobject_id' => (int) $objectID ), null, null, false );
        $out = array();
        foreach ( $rows as $row )
            $out[(int) $row['version']] = (int) $row['status'];
        return $out;
    }

    protected static function versionCreated( $objectID )
    {
        $rows = (array) eZPersistentObject::fetchObjectList( eZContentObjectVersion::definition(), array( 'version', 'created' ),
            array( 'contentobject_id' => (int) $objectID ), null, null, false );
        $out = array();
        foreach ( $rows as $row )
            $out[(int) $row['version']] = (int) $row['created'];
        return $out;
    }

    /** Whether the table exists, checked once per request; without it a warning is written once and no marks show. */
    protected static function tableExists()
    {
        if ( self::$TableExists === null )
        {
            self::$TableExists = in_array( 'expai_field_provenance', expAiSchema::databaseTables(), true );
            if ( !self::$TableExists )
                eZDebug::writeWarning( 'Table expai_field_provenance is missing, no marks are shown: run expaischema.php --install', __METHOD__ );
        }
        return self::$TableExists;
    }
}
