<?php
/**
 * File containing the expAiTranslationReview class.
 *
 * @copyright Copyright (C) CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * The review state of a translation draft the assistant wrote (table expai_translation_review): one row per object,
 * version and language, written when the draft is, so a reviewer can accept or reject it before it is published.
 * Drafts written before the table existed, and drafts of people, packages or the thread view, have no row.
 *
 * state: review (waiting for a decision), accepted (published, as the draft itself or as a new version made from
 *        it), rejected (refused, removed, or never published)
 *
 * A decision is final: accepted and rejected rows stay as the record and never change again (transition()).
 *
 * The kernel reuses the number of a version that was discarded, so a row older than the version's "created" belongs
 * to the removed version and is ignored, the way expAiDraftLog does it.
 */
class expAiTranslationReview extends eZPersistentObject
{
    const STATE_REVIEW = 'review';
    const STATE_ACCEPTED = 'accepted';
    const STATE_REJECTED = 'rejected';

    /** the content of the table that decide() may set, besides the state */
    const DECIDED_FIELDS = array( 'reason', 'reviewer_id', 'result_version', 'source_version', 'draft_log_id' );

    /** seconds after which a claim of a run that did not finish may be taken over */
    const CLAIM_TTL = 900;

    /** @var bool|null whether the table exists (checked once per request) */
    protected static $TableExists = null;

    public static function definition()
    {
        $int = function ( $name ) { return array( 'name' => $name, 'datatype' => 'integer', 'default' => 0, 'required' => true ); };
        $str = function ( $name, $default = '' ) { return array( 'name' => $name, 'datatype' => 'string', 'default' => $default, 'required' => true ); };
        return array(
            'fields' => array(
                'id' => $int( 'ID' ),
                'contentobject_id' => $int( 'ContentObjectID' ),
                'version' => $int( 'Version' ),
                'language_code' => $str( 'LanguageCode' ),
                'source_version' => $int( 'SourceVersion' ),
                'draft_log_id' => $int( 'DraftLogID' ),
                'state' => $str( 'State', self::STATE_REVIEW ),
                'result_version' => $int( 'ResultVersion' ),
                'reviewer_id' => $int( 'ReviewerID' ),
                'reason' => $str( 'Reason' ),
                'parts_json' => array( 'name' => 'PartsJSON', 'datatype' => 'text', 'default' => '', 'required' => false ),
                'created' => $int( 'Created' ),
                'modified' => $int( 'Modified' ),
            ),
            'keys' => array( 'id' ),
            'increment_key' => 'id',
            'class_name' => 'expAiTranslationReview',
            'sort' => array( 'id' => 'asc' ),
            'name' => 'expai_translation_review',
        );
    }

    /**
     * The state after an event. Pure, no database.
     *
     * Events: accept_done (published at once), accept_held (a workflow holds the new version), workflow_published,
     * reject, removed (the draft vanished), refused (the workflow refused it).
     *
     * @return string|null the new state, null when the event does not apply (a decision is final, or an unknown event)
     */
    public static function transition( $state, $event )
    {
        if ( $state !== self::STATE_REVIEW )
            return null;
        $table = array(
            'accept_done' => self::STATE_ACCEPTED,
            'accept_held' => self::STATE_REVIEW,
            'workflow_published' => self::STATE_ACCEPTED,
            'reject' => self::STATE_REJECTED,
            'removed' => self::STATE_REJECTED,
            'refused' => self::STATE_REJECTED,
        );
        return isset( $table[$event] ) ? $table[$event] : null;
    }

    /**
     * What to store for a row that no longer matches the world. Pure, no database.
     *
     * A row in review whose draft is gone, and that made no new version, was removed without a decision; a row a
     * workflow held (parts_json "held") whose version is neither waiting nor published any more was let go. A held
     * row that made a new version (result_version) is judged by that version, its own draft is gone by then.
     *
     * @param array $row state, result_version, parts_json (a JSON string or an array)
     * @param bool $draftExists whether the version still exists
     * @param string $draftStatus the status of the version's draft log entry (expAiDraftLog::STATUS_*), '' when none
     * @param int|null $copyStatus for a held row with result_version: the status of that version
     *                 (eZContentObjectVersion::STATUS_*), -1 when it is gone; null when not looked up
     * @return array the changes to store, array() for none
     */
    public static function reconcile( array $row, $draftExists, $draftStatus, $copyStatus = null )
    {
        if ( ( isset( $row['state'] ) ? $row['state'] : '' ) !== self::STATE_REVIEW )
            return array();
        $parts = self::decodeParts( isset( $row['parts_json'] ) ? $row['parts_json'] : '' );
        $resultVersion = isset( $row['result_version'] ) ? (int) $row['result_version'] : 0;
        if ( $resultVersion > 0 )
        {
            if ( empty( $parts['held'] ) || $copyStatus === null )
                return array();
            if ( (int) $copyStatus === -1 )
                return array( 'state' => self::STATE_REJECTED, 'reason' => 'removed' );
            if ( in_array( (int) $copyStatus, array( eZContentObjectVersion::STATUS_PUBLISHED, eZContentObjectVersion::STATUS_ARCHIVED ), true ) )
                return array( 'state' => self::STATE_ACCEPTED );
            if ( in_array( (int) $copyStatus, array( eZContentObjectVersion::STATUS_PENDING, eZContentObjectVersion::STATUS_QUEUED, eZContentObjectVersion::STATUS_REPEAT ), true ) )
                return array();
            // the approver refused it: the copy is back to a draft (or rejected)
            return array( 'state' => self::STATE_REJECTED, 'reason' => 'not published' );
        }
        if ( !$draftExists )
            return array( 'state' => self::STATE_REJECTED, 'reason' => 'removed' );
        if ( !empty( $parts['held'] ) && !in_array( $draftStatus, array( expAiDraftLog::STATUS_PENDING, expAiDraftLog::STATUS_PUBLISHED ), true ) )
            return array( 'state' => self::STATE_REJECTED, 'reason' => 'not published' );
        return array();
    }

    /** @return array the content of a parts_json value ('' or a damaged value: empty) */
    protected static function decodeParts( $json )
    {
        if ( is_array( $json ) )
            return $json;
        $parts = json_decode( (string) $json, true );
        return is_array( $parts ) ? $parts : array();
    }

    /** @return array the parts_json of this row */
    public function parts()
    {
        return self::decodeParts( $this->attribute( 'parts_json' ) );
    }

    /** Whether the table exists, checked once per request; without it a warning is written once and nothing is recorded. */
    public static function tableExists()
    {
        if ( self::$TableExists === null )
        {
            self::$TableExists = in_array( 'expai_translation_review', expAiSchema::databaseTables(), true );
            if ( !self::$TableExists )
                eZDebug::writeWarning( 'Table expai_translation_review is missing, translation drafts have no review state: run expaischema.php --install', __METHOD__ );
        }
        return self::$TableExists;
    }

    /** @var array "objectID:versions" => version => state, the lookups of this request (one per page of the version list) */
    protected static $VersionStates = array();

    /**
     * The review state each version of a page of the version list shows: review or rejected for a machine draft, accepted
     * for the version a draft was accepted into. One query for all versions of the page, kept for the request (the list
     * includes the badge once per row).
     *
     * @param int[] $versions the version numbers shown on the page
     * @return array version => review|accepted|rejected
     */
    public static function forVersionList( $objectID, array $versions )
    {
        $versions = array_values( array_unique( array_filter( array_map( 'intval', $versions ) ) ) );
        sort( $versions );
        $key = (int) $objectID . ':' . implode( ',', $versions );
        if ( isset( self::$VersionStates[$key] ) )
            return self::$VersionStates[$key];
        if ( !$versions || !self::tableExists() )
            return self::$VersionStates[$key] = array();
        $list = implode( ',', $versions );
        $db = eZDB::instance();
        $rows = $db->arrayQuery( 'SELECT id, version, state, result_version, created FROM expai_translation_review WHERE contentobject_id = ' . (int) $objectID
                                 . " AND ( version IN ( $list ) OR result_version IN ( $list ) ) ORDER BY id ASC" );
        $created = array();
        foreach ( (array) $db->arrayQuery( 'SELECT version, created FROM ezcontentobject_version WHERE contentobject_id = ' . (int) $objectID . " AND version IN ( $list )" ) as $version )
            $created[(int) $version['version']] = (int) $version['created'];
        return self::$VersionStates[$key] = self::versionStates( is_array( $rows ) ? $rows : array(), $versions, $created );
    }

    /**
     * Pure: the state per version from review rows (oldest first). A draft's row marks its version (review, rejected); an
     * accepted row marks the version the draft was accepted into. A newer row of the same version wins.
     *
     * The number of a removed draft is given again to a later version: a draft's row labels a version only when that
     * version is not younger than the row (created at or before it).
     *
     * @param array[] $rows id, version, state, result_version, created
     * @param int[] $versions the versions on the page
     * @param array $created version => created of the versions on the page (unknown versions are not checked)
     * @return array version => review|accepted|rejected
     */
    public static function versionStates( array $rows, array $versions, array $created = array() )
    {
        $on = array_flip( array_map( 'intval', $versions ) );
        $out = array();
        foreach ( $rows as $row )
        {
            $row = array_change_key_case( $row, CASE_LOWER );
            $state = (string) $row['state'];
            $version = $state === self::STATE_ACCEPTED ? (int) $row['result_version'] : (int) $row['version'];
            if ( !isset( $on[$version] ) || !in_array( $state, array( self::STATE_ACCEPTED, self::STATE_REVIEW, self::STATE_REJECTED ), true ) )
                continue;
            // a draft's row (review, rejected) belongs to a version no younger than itself; the accepted copy is made after
            // the row and is published, so its number is not given again
            if ( $state !== self::STATE_ACCEPTED && isset( $created[$version], $row['created'] ) && (int) $created[$version] > (int) $row['created'] )
                continue;
            $out[$version] = $state;
        }
        ksort( $out );
        return $out;
    }

    /** @return int the id of the newest rejected row of a translation, 0 when none (or without the table) */
    public static function lastRejectedID( $objectID, $language )
    {
        if ( !self::tableExists() )
            return 0;
        $list = eZPersistentObject::fetchObjectList( self::definition(), array( 'id' ),
            array( 'contentobject_id' => (int) $objectID, 'language_code' => (string) $language, 'state' => self::STATE_REJECTED ),
            array( 'id' => 'desc' ), array( 'offset' => 0, 'length' => 1 ), false );
        return $list ? (int) $list[0]['id'] : 0;
    }

    /** Asks again whether the table exists (after it was made or dropped). */
    public static function forgetTable()
    {
        self::$TableExists = null;
        self::$VersionStates = array();
    }

    /**
     * @param int[] $objectIDs
     * @return array "objectID:version" => created of the versions of the objects (a version that no longer exists is absent)
     */
    protected static function versionCreated( array $objectIDs )
    {
        $rows = eZPersistentObject::fetchObjectList( eZContentObjectVersion::definition(), array( 'contentobject_id', 'version', 'created' ),
            array( 'contentobject_id' => array( array_values( array_unique( array_map( 'intval', $objectIDs ) ) ) ) ), null, null, false );
        $out = array();
        foreach ( (array) $rows as $row )
            $out[(int) $row['contentobject_id'] . ':' . (int) $row['version']] = (int) $row['created'];
        return $out;
    }

    /**
     * The newest row of a version, as it is now: a row of a removed version with the same number is ignored, and a
     * row that no longer matches the world is settled (reconcile()) before it is returned.
     *
     * @param string $language only this language, any when empty
     * @return expAiTranslationReview|null
     */
    public static function fetchByVersion( $objectID, $version, $language = '' )
    {
        if ( !self::tableExists() )
            return null;
        $conds = array( 'contentobject_id' => (int) $objectID, 'version' => (int) $version );
        if ( (string) $language !== '' )
            $conds['language_code'] = (string) $language;
        $list = eZPersistentObject::fetchObjectList( self::definition(), null, $conds, array( 'id' => 'desc' ), array( 'offset' => 0, 'length' => 1 ) );
        if ( !$list )
            return null;
        $found = self::current( array( $list[0] ), array( (int) $objectID ) );
        return $found ? reset( $found ) : null;
    }

    /**
     * The rows of several versions of one object, in one query.
     *
     * @param int $objectID
     * @param int[] $versions
     * @param string $language only this language, any when empty. A version holds one language in the sync; with
     *               several rows for a version the newest is returned.
     * @return array "objectID:version" => expAiTranslationReview
     */
    public static function fetchForVersions( $objectID, array $versions, $language = '' )
    {
        $versions = array_values( array_unique( array_map( 'intval', $versions ) ) );
        if ( !$versions || !self::tableExists() )
            return array();
        $conds = array( 'contentobject_id' => (int) $objectID, 'version' => array( $versions ) );
        if ( (string) $language !== '' )
            $conds['language_code'] = (string) $language;
        $list = eZPersistentObject::fetchObjectList( self::definition(), null, $conds, array( 'id' => 'asc' ) );
        return $list ? self::current( $list, array( (int) $objectID ) ) : array();
    }

    /** @see fetchForVersions() */
    public static function fetchForObject( $objectID, array $versions, $language = '' )
    {
        return self::fetchForVersions( $objectID, $versions, $language );
    }

    /**
     * @param expAiTranslationReview[] $list oldest first
     * @param int[] $objectIDs
     * @return array "objectID:version" => the newest row of each that belongs to its version, settled
     */
    protected static function current( array $list, array $objectIDs )
    {
        $created = self::versionCreated( $objectIDs );
        $result = array();
        $logs = null;
        foreach ( $list as $row )
        {
            $key = $row->attribute( 'contentobject_id' ) . ':' . $row->attribute( 'version' );
            $versionCreated = isset( $created[$key] ) ? $created[$key] : 0;
            if ( !expAiDraftLog::belongsToVersion( (int) $row->attribute( 'created' ), $versionCreated ) )
                continue;
            if ( $row->attribute( 'state' ) === self::STATE_REVIEW )
            {
                $status = '';
                $copyStatus = null;
                if ( !empty( $row->parts()['held'] ) )
                {
                    if ( (int) $row->attribute( 'result_version' ) > 0 )
                        $copyStatus = self::copyStatus( $row );
                    else
                    {
                        $log = expAiDraftLog::fetchByVersion( (int) $row->attribute( 'contentobject_id' ), (int) $row->attribute( 'version' ) );
                        $status = $log ? (string) $log->attribute( 'status' ) : '';
                    }
                }
                $changes = self::reconcile( $row->toArray(), isset( $created[$key] ), $status, $copyStatus );
                if ( $changes )
                {
                    foreach ( $changes as $name => $value )
                        $row->setAttribute( $name, $value );
                    $row->setAttribute( 'modified', time() );
                    $row->store();
                }
            }
            // the rows are read oldest first: the newest of a version wins
            $result[$key] = $row;
        }
        return $result;
    }

    /**
     * The status of the version an acceptance made from the row's draft (result_version), -1 when it is gone. A
     * version made after the row was last changed reuses the number of a removed one and counts as gone.
     */
    protected static function copyStatus( expAiTranslationReview $row )
    {
        $copy = eZContentObjectVersion::fetchVersion( (int) $row->attribute( 'result_version' ), (int) $row->attribute( 'contentobject_id' ) );
        if ( !$copy instanceof eZContentObjectVersion || (int) $copy->attribute( 'created' ) > (int) $row->attribute( 'modified' ) )
            return -1;
        return (int) $copy->attribute( 'status' );
    }

    /**
     * Claims a row in review for one acceptance, so a parallel one is refused: result_version holds a negative
     * token until the acceptance stores the new version (the publish listener only matches real version numbers).
     * A claim older than CLAIM_TTL seconds is taken over (a run that died).
     *
     * @return int the token, 0 when the row is not in review, already accepted or claimed by another run
     */
    public static function claim( $id )
    {
        $db = eZDB::instance();
        $id = (int) $id;
        $token = random_int( 1, 2147483647 );
        $now = time();
        $stale = $now - self::CLAIM_TTL;
        $db->query( "UPDATE expai_translation_review SET result_version = -$token, modified = $now WHERE id = $id AND state = '" . self::STATE_REVIEW
                  . "' AND ( result_version = 0 OR ( result_version < 0 AND modified < $stale ) )" );
        $rows = $db->arrayQuery( "SELECT result_version FROM expai_translation_review WHERE id = $id" );
        return $rows && (int) $rows[0]['result_version'] === -$token ? $token : 0;
    }

    /**
     * Stores the new version of an acceptance in a claimed row, only while the claim is still this run's: a run that
     * outlived CLAIM_TTL and was taken over must not overwrite the other run's claim.
     *
     * @return bool false when the claim is gone (taken over, released or the row decided)
     */
    public static function bindClaim( $id, $token, $versionNumber, $reviewerID )
    {
        $id = (int) $id;
        $token = (int) $token;
        $version = (int) $versionNumber;
        if ( $token <= 0 || $version <= 0 )
            return false;
        $db = eZDB::instance();
        $now = time();
        $db->query( "UPDATE expai_translation_review SET result_version = $version, reviewer_id = " . (int) $reviewerID . ", modified = $now"
                  . " WHERE id = $id AND state = '" . self::STATE_REVIEW . "' AND result_version = -$token" );
        $rows = $db->arrayQuery( "SELECT result_version FROM expai_translation_review WHERE id = $id" );
        return $rows && (int) $rows[0]['result_version'] === $version;
    }

    /** Releases a claim that is still held (claim()); a row that has moved on is left alone. */
    public static function release( $id, $token )
    {
        $id = (int) $id;
        $token = (int) $token;
        if ( $token > 0 )
            eZDB::instance()->query( "UPDATE expai_translation_review SET result_version = 0 WHERE id = $id AND result_version = -$token" );
    }

    /** @return array the fields of this row by column name */
    public function toArray()
    {
        $out = array();
        foreach ( array_keys( self::definition()['fields'] ) as $name )
            $out[$name] = $this->attribute( $name );
        return $out;
    }

    /**
     * Opens the review of a draft that was just written (state review). A rerun for the same version finds the row
     * and changes nothing; a row of a removed version with the same number is replaced.
     *
     * @param array $row contentobject_id, version, language_code, source_version, draft_log_id and optionally
     *              sync_before (the sync state the draft replaced, kept in parts_json for the record)
     * @return expAiTranslationReview|null null when the table does not exist
     */
    public static function open( array $row )
    {
        if ( !self::tableExists() )
            return null;
        $key = array( 'contentobject_id' => (int) $row['contentobject_id'], 'version' => (int) $row['version'],
                      'language_code' => (string) $row['language_code'] );
        $existing = eZPersistentObject::fetchObject( self::definition(), null, $key );
        if ( $existing )
        {
            $created = self::versionCreated( array( $key['contentobject_id'] ) );
            $k = $key['contentobject_id'] . ':' . $key['version'];
            if ( expAiDraftLog::belongsToVersion( (int) $existing->attribute( 'created' ), isset( $created[$k] ) ? $created[$k] : 0 ) )
                return $existing;
            $existing->remove();
        }
        $now = time();
        $new = new self( $key + array(
            'source_version' => (int) ( isset( $row['source_version'] ) ? $row['source_version'] : 0 ),
            'draft_log_id' => (int) ( isset( $row['draft_log_id'] ) ? $row['draft_log_id'] : 0 ),
            'state' => self::STATE_REVIEW,
            'parts_json' => !empty( $row['sync_before'] ) ? json_encode( array( 'sync_before' => $row['sync_before'] ) ) : '',
            'created' => $now,
            'modified' => $now ) );
        try
        {
            $new->store();
        }
        catch ( Throwable $e )
        {
            // a parallel run of the same job opened the row first (unique key): that row counts
            $raced = eZPersistentObject::fetchObject( self::definition(), null, $key );
            if ( !$raced )
                throw $e;
            return $raced;
        }
        return $new;
    }

    /**
     * Applies an event to a row and stores the result.
     *
     * @param string $event see transition()
     * @param array $changes columns to set with it (DECIDED_FIELDS), and parts_json as an array, merged into the stored one
     * @throws expAiException when the event does not apply to the state of the row (a decision is final)
     * @return expAiTranslationReview
     */
    public function decide( $event, array $changes = array() )
    {
        $state = self::transition( (string) $this->attribute( 'state' ), $event );
        if ( $state === null )
            throw new expAiException( 'The review of this translation draft cannot change any more.', 'state ' . $this->attribute( 'state' ) . ', event ' . $event );
        $this->setAttribute( 'state', $state );
        foreach ( self::DECIDED_FIELDS as $name )
            if ( array_key_exists( $name, $changes ) )
                $this->setAttribute( $name, $changes[$name] );
        if ( isset( $changes['parts_json'] ) )
            $this->setAttribute( 'parts_json', json_encode( array_merge( $this->parts(), (array) $changes['parts_json'] ) ) );
        $this->setAttribute( 'modified', time() );
        $this->store();
        return $this;
    }

    /**
     * Settles the rows in review of a version that was published: the version of the row itself, or the version an
     * acceptance made from it. One indexed query for every other publish.
     *
     * @return int the rows settled
     */
    public static function settleOnPublish( $objectID, $versionNumber )
    {
        if ( !self::tableExists() )
            return 0;
        $db = eZDB::instance();
        $objectID = (int) $objectID;
        $version = (int) $versionNumber;
        $ids = $db->arrayQuery( "SELECT id FROM expai_translation_review WHERE contentobject_id = $objectID AND state = '" . self::STATE_REVIEW
                              . "' AND ( version = $version OR result_version = $version )" );
        $settled = 0;
        foreach ( (array) $ids as $id )
        {
            $row = eZPersistentObject::fetchObject( self::definition(), null, array( 'id' => (int) $id['id'] ) );
            if ( !$row || $row->attribute( 'state' ) !== self::STATE_REVIEW )
                continue;
            // a number the kernel reused: the published version is not the one this row was for
            $created = self::versionCreated( array( $objectID ) );
            $own = (int) $row->attribute( 'version' ) === $version;
            $key = $objectID . ':' . $version;
            $versionCreated = isset( $created[$key] ) ? $created[$key] : 0;
            $stale = $own
                ? !expAiDraftLog::belongsToVersion( (int) $row->attribute( 'created' ), $versionCreated )
                : $versionCreated > (int) $row->attribute( 'modified' );
            if ( $stale )
            {
                $row->decide( 'removed', array( 'reason' => 'removed' ) );
                continue;
            }
            $row->decide( 'workflow_published', array( 'result_version' => $version ) );
            ++$settled;
        }
        return $settled;
    }
}
