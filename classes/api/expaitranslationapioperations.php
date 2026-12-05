<?php
/**
 * The feature set translation (doc/translation-api.md) of the Exponential API contract: the machine translation of a
 * page's translations by the translation sync (doc/translation-sync.md), for headless editors and dashboards. It is
 * what the "Translations" section of the Intelligence tab does, over REST and GraphQL:
 *
 *   GET  /api/content/v1/translation/nodes/{nodeId}          translationStatus   the translations of the node's object, their
 *                                                                                state, decision, service and job (expai/write)
 *   POST /api/content/v1/translation/nodes/{nodeId}/request  translationRequest  queue the machine translation of one
 *                                                                                language into a draft; answers the job id
 *                                                                                (expai/translation_sync and expai/write)
 *   POST /api/content/v1/translation/nodes/{nodeId}/skip     translationSkip     mark one language as up to date
 *
 * The request goes through the same code as the edit form's button (expAiTranslationSync::approve()): the data policy,
 * the gate and switch, the budgets, the lanes and the usage log apply unchanged, the translation is written into a
 * draft (never published), and the job is followed with the set jobs (jobs.get) of expqueue. The answer never carries
 * a field value, a prompt, a key or a provider setting: only states, language codes, numbers and the job id.
 *
 * Events: translation.requested (a translation was queued) and translation.ready (its draft was written), bound to the
 * object, so only who may read it hears them (webhooks, subscriptions, events.feed).
 *
 * Only on an Exponential kernel with the operation catalogue (the interface expApiOperationProvider); elsewhere this
 * file defines nothing. Off until a siteaccess sets rest.ini [ApiOperationSettings] EnabledSetList[]=translation.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

if ( interface_exists( 'expApiOperationProvider' ) )
{

if ( interface_exists( 'expApiOperationEventProvider' ) )
{
    abstract class expAiTranslationApiOperationsBase implements expApiOperationEventProvider
    {
    }
}
else
{
    abstract class expAiTranslationApiOperationsBase implements expApiOperationProvider
    {
    }
}

class expAiTranslationApiOperations extends expAiTranslationApiOperationsBase
{
    const REQUESTED = 'translation.requested';
    const READY = 'translation.ready';

    /** The states a translation can be in (expAiTranslationSync). */
    const STATES = array( 'unchecked', 'up_to_date', 'waiting', 'would_queue', 'queued', 'held', 'running', 'draft', 'failed', 'skipped', 'blocked', 'no_provider' );

    public function set()
    {
        return 'translation';
    }

    public function description()
    {
        return 'Machine translation of a page\'s translations into drafts by the translation sync of Exponential Intelligence.';
    }

    public function version()
    {
        return '1';
    }

    public function isAvailable()
    {
        return class_exists( 'expAiTranslationSync' ) && class_exists( 'expAiConfig' );
    }

    public function eventKinds()
    {
        $fields = array( 'language' => 'string', 'source' => 'string', 'mode' => 'string', 'jobId' => 'string', 'state' => 'string', 'draftVersion' => 'int' );
        return array(
            self::REQUESTED => array( 'description' => 'A machine translation of a translation was queued.', 'object' => true,
                                      'policy' => array( 'expai', 'write' ), 'fields' => $fields ),
            self::READY => array( 'description' => 'A machine translation was written into a draft of the translation.', 'object' => true,
                                  'policy' => array( 'expai', 'write' ), 'fields' => $fields ),
        );
    }

    public function schemas()
    {
        $string = array( 'type' => 'string' );
        $int = array( 'type' => 'integer' );
        $nullableString = array( 'type' => array( 'string', 'null' ) );
        $nullableInt = array( 'type' => array( 'integer', 'null' ) );
        return array(
            'TranslationLanguage' => array( 'type' => 'object',
                'required' => array( 'language', 'name', 'state', 'decision', 'mode', 'reason', 'stale', 'changeRatio', 'units', 'estimate',
                                     'provider', 'providerKind', 'fromVersion', 'toVersion', 'jobId', 'jobState', 'draftVersion', 'error', 'canEdit' ),
                'properties' => array(
                    'language' => array( 'type' => 'string', 'description' => 'The language code of the translation (ger-DE).' ),
                    'name' => $string,
                    'state' => array( 'type' => 'string', 'enum' => self::STATES ),
                    'decision' => array( 'type' => 'string', 'description' => 'What the sync decided: noop, patch, full, review, or empty when unchecked.' ),
                    'mode' => array( 'type' => 'string', 'description' => 'patch or full, of the queued translation; empty when none.' ),
                    'reason' => $string,
                    'stale' => array( 'type' => 'boolean', 'description' => 'The source changed after the decision.' ),
                    'changeRatio' => $nullableInt + array( 'description' => 'Percent of the source that changed; null when unchecked.' ),
                    'units' => $int,
                    'estimate' => array( 'type' => 'string', 'description' => 'The estimated cost, formatted; empty when none.' ),
                    'provider' => array( 'type' => 'string', 'description' => 'The translation service id (llm, deepl, libretranslate ...).' ),
                    'providerKind' => array( 'type' => 'string', 'description' => 'llm or mt; empty when none.' ),
                    'fromVersion' => $int, 'toVersion' => $int,
                    'jobId' => $nullableString + array( 'description' => 'The expqueue job (jobs.get); null when none.' ),
                    'jobState' => $string,
                    'draftVersion' => $nullableInt + array( 'description' => 'The draft the translation was written into, while it is a draft.' ),
                    'error' => $string,
                    'canEdit' => array( 'type' => 'boolean', 'description' => 'The requester may edit the object in this language (request, skip).' ),
                ) ),
            'TranslationStatus' => array( 'type' => 'object', 'required' => array( 'nodeId', 'objectId', 'source', 'sourceName', 'currentVersion', 'canAct', 'languages' ),
                'properties' => array(
                    'nodeId' => $int, 'objectId' => $int,
                    'source' => array( 'type' => 'string', 'description' => 'The source language the translations follow.' ),
                    'sourceName' => $string, 'currentVersion' => $int,
                    'canAct' => array( 'type' => 'boolean', 'description' => 'The requester has expai/translation_sync (request, skip).' ),
                    'languages' => array( 'type' => 'array', 'items' => array( '$ref' => '#/components/schemas/TranslationLanguage' ) ),
                ) ),
        );
    }

    public function operations()
    {
        $node = array( 'type' => 'integer', 'minimum' => 1 );
        $language = array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 20, 'description' => 'A language code of a translation of the object (ger-DE).' );
        $writer = function ( $user ) { return expAiTranslationApiOperations::userHas( $user, 'write' ); };
        return array(
            array( 'id' => 'translation.status', 'http' => array( 'GET', '/nodes/{nodeId}' ),
                   'summary' => 'The translations of a node\'s object: state, decision, translation service and job.',
                   'input' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'nodeId' ), 'properties' => array( 'nodeId' => $node ) ),
                   'output' => array( '$ref' => '#/components/schemas/TranslationStatus' ), 'policy' => array( 'expai', 'write' ),
                   'internal' => true, 'handler' => array( __CLASS__, 'status' ) ),
            array( 'id' => 'translation.request', 'kind' => 'mutation', 'http' => array( 'POST', '/nodes/{nodeId}/request' ),
                   'summary' => 'Queue the machine translation of one language into a draft; answers the job (follow it with jobs.get).',
                   'input' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'nodeId', 'language' ),
                                     'properties' => array( 'nodeId' => $node, 'language' => $language,
                                                            'mode' => array( 'type' => 'string', 'enum' => array( 'decision', 'patch', 'full' ), 'default' => 'decision',
                                                                             'description' => 'decision: what the sync decides; patch: only the changed blocks; full: all again.' ) ) ),
                   'output' => array( '$ref' => '#/components/schemas/TranslationLanguage' ), 'policy' => array( 'expai', 'translation_sync' ), 'access' => $writer,
                   'scope' => 'edit', 'internal' => true, 'events' => array( self::REQUESTED, self::READY ), 'handler' => array( __CLASS__, 'request' ) ),
            array( 'id' => 'translation.skip', 'kind' => 'mutation', 'http' => array( 'POST', '/nodes/{nodeId}/skip' ),
                   'summary' => 'Mark one translation as up to date with the current source (a queued translation is cancelled).',
                   'input' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'nodeId', 'language' ),
                                     'properties' => array( 'nodeId' => $node, 'language' => $language ) ),
                   'output' => array( '$ref' => '#/components/schemas/TranslationLanguage' ), 'policy' => array( 'expai', 'translation_sync' ), 'access' => $writer,
                   'scope' => 'edit', 'internal' => true, 'handler' => array( __CLASS__, 'skip' ) ),
        );
    }

    // ------------------------------------------------------------------ pure

    /**
     * One language of expAiTranslationSync::status() as the answer (pure): states, codes and numbers, never a text.
     *
     * @param string $code
     * @param array $row the status row
     * @param bool $canEdit
     * @return array
     */
    public static function languageAnswer( $code, array $row, $canEdit )
    {
        $state = (string)( $row['state'] ?? 'unchecked' );
        $job = (string)( $row['job_uuid'] ?? '' );
        $cut = function ( $text ) { $text = (string)$text; return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 300 ) : substr( $text, 0, 300 ); };
        return array(
            'language' => (string)$code,
            'name' => (string)( $row['name'] ?? $code ),
            'state' => in_array( $state, self::STATES, true ) ? $state : 'unchecked',
            'decision' => (string)( $row['decision'] ?? '' ),
            'mode' => (string)( $row['mode'] ?? '' ),
            'reason' => $cut( $row['reason'] ?? '' ),
            'stale' => !empty( $row['stale'] ),
            'changeRatio' => isset( $row['change_ratio'] ) ? (int)round( 100 * (float)$row['change_ratio'] ) : null,
            'units' => (int)( $row['units'] ?? 0 ),
            'estimate' => (string)( $row['estimate'] ?? '' ),
            'provider' => (string)( $row['provider'] ?? '' ),
            'providerKind' => (string)( $row['provider_kind'] ?? '' ),
            'fromVersion' => (int)( $row['from_version'] ?? 0 ),
            'toVersion' => (int)( $row['to_version'] ?? 0 ),
            'jobId' => $job !== '' ? $job : null,
            'jobState' => (string)( $row['job_state'] ?? '' ),
            'draftVersion' => $state === 'draft' && !empty( $row['draft_version'] ) ? (int)$row['draft_version'] : null,
            'error' => $cut( $row['error'] ?? '' ),
            'canEdit' => (bool)$canEdit,
        );
    }

    /**
     * The fields of an event of the set (pure).
     * @return array
     */
    public static function eventFields( $language, $source, $mode, $jobId, $state, $draftVersion = 0 )
    {
        return array( 'language' => (string)$language, 'source' => (string)$source, 'mode' => (string)$mode, 'jobId' => (string)$jobId,
                      'state' => (string)$state, 'draftVersion' => (int)$draftVersion );
    }

    /**
     * @param eZUser|mixed $user
     * @param string $function a function of the module expai
     * @return bool the user has it (with or without a limitation)
     */
    public static function userHas( $user, $function )
    {
        if ( !is_object( $user ) || !method_exists( $user, 'hasAccessTo' ) )
            return false;
        $access = $user->hasAccessTo( 'expai', $function );
        return isset( $access['accessWord'] ) && $access['accessWord'] !== 'no';
    }

    // ------------------------------------------------------------------ handlers

    /**
     * The node's object, readable by the requester, and the sync switched on.
     * @return array( eZContentObjectTreeNode, eZContentObject, expAiTranslationSync )
     */
    protected static function target( array $input )
    {
        $sync = new expAiTranslationSync();
        if ( !$sync->enabled() )
            throw new expApiProblem( 409, 'The translation sync is switched off on this site.', 'translation_sync_off' );
        $node = eZContentObjectTreeNode::fetch( (int)$input['nodeId'] );
        if ( !$node instanceof eZContentObjectTreeNode || !$node->canRead() )
            throw new expApiProblem( 404, 'There is no node ' . (int)$input['nodeId'] . ' you may read.' );
        $object = $node->attribute( 'object' );
        if ( !$object instanceof eZContentObject )
            throw new expApiProblem( 404, 'There is no node ' . (int)$input['nodeId'] . ' you may read.' );
        return array( $node, $object, $sync );
    }

    /** @return string the language, a translation of the object other than the source */
    protected static function language( eZContentObject $object, expAiTranslationSync $sync, $language )
    {
        $language = (string)$language;
        $source = $sync->sourceLanguage( $object );
        if ( !in_array( $language, $sync->targetLanguages( $object, $source ), true ) )
            throw new expApiProblem( 422, 'The language ' . $language . ' is not a translation of this object that follows ' . $source . '.', 'unknown_language' );
        return $language;
    }

    /** @return array the answer of one language after a change */
    protected static function after( eZContentObject $object, expAiTranslationSync $sync, $language )
    {
        $status = $sync->status( $object );
        $row = isset( $status['languages'][$language] ) ? $status['languages'][$language] : array( 'state' => 'unchecked' );
        return self::languageAnswer( $language, $row, $object->canEdit( false, false, false, $language ) );
    }

    public static function status( array $input, expApiOperationCall $call )
    {
        list( $node, $object, $sync ) = self::target( $input );
        $status = $sync->status( $object );
        $languages = array();
        foreach ( $status['languages'] as $code => $row )
            $languages[] = self::languageAnswer( $code, $row, $object->canEdit( false, false, false, $code ) );
        return array( 'nodeId' => (int)$node->attribute( 'node_id' ), 'objectId' => (int)$object->attribute( 'id' ),
                      'source' => (string)$status['source'], 'sourceName' => (string)$status['source_name'],
                      'currentVersion' => (int)$status['current_version'], 'canAct' => self::userHas( $call->user, 'translation_sync' ),
                      'languages' => $languages );
    }

    public static function request( array $input, expApiOperationCall $call )
    {
        list( $node, $object, $sync ) = self::target( $input );
        $language = self::language( $object, $sync, $input['language'] );
        if ( !$object->canEdit( false, false, false, $language ) )
            throw new expApiProblem( 403, 'You may not edit this object in ' . $language . '.' );
        $mode = isset( $input['mode'] ) && in_array( $input['mode'], array( 'patch', 'full' ), true ) ? (string)$input['mode'] : '';
        try
        {
            $sync->approve( $object, $language, $mode, array( 'user_id' => (int)$call->user->attribute( 'contentobject_id' ) ) );
        }
        catch ( expAiException $e )
        {
            throw new expApiProblem( 409, $e->getMessage(), 'translation_refused' );
        }
        $answer = self::after( $object, $sync, $language );
        if ( in_array( $answer['state'], array( 'queued', 'held' ), true ) && class_exists( 'expGraphQLEventListener' ) )
            expGraphQLEventListener::packageEvent( self::REQUESTED, self::eventFields( $language, $sync->sourceLanguage( $object ), $answer['mode'],
                                                                                        (string)$answer['jobId'], $answer['state'] ), (int)$object->attribute( 'id' ) );
        return $answer;
    }

    public static function skip( array $input, expApiOperationCall $call )
    {
        list( $node, $object, $sync ) = self::target( $input );
        $language = self::language( $object, $sync, $input['language'] );
        if ( !$object->canEdit( false, false, false, $language ) )
            throw new expApiProblem( 403, 'You may not edit this object in ' . $language . '.' );
        try
        {
            $sync->skip( $object, $language );
        }
        catch ( expAiException $e )
        {
            throw new expApiProblem( 409, $e->getMessage(), 'translation_refused' );
        }
        return self::after( $object, $sync, $language );
    }

    /**
     * After the applier wrote a translation into a draft (expAiTranslationSync::applyAnswer()): the event
     * translation.ready, where the set is served. Never fails the job.
     */
    public static function noteReady( $objectID, $language, $source, $mode, $jobId, $draftVersion )
    {
        if ( !class_exists( 'expGraphQLEventListener' ) || !method_exists( 'expGraphQLEventListener', 'packageEvent' ) )
            return false;
        try
        {
            return expGraphQLEventListener::packageEvent( self::READY, self::eventFields( $language, $source, $mode, $jobId, 'draft', $draftVersion ), (int)$objectID );
        }
        catch ( Throwable $e )
        {
            return false;
        }
    }
}

}

?>
