<?php
/**
 * File containing the expAiLayoutsServerFunctions class.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * The ezjscore functions of the layout prompt panel (ezjscore.ini [ezjscServer_expailayouts]; the caller needs
 * ezjscore/call with the function list "expai"):
 *
 *   POST <root>/ezjscore/call  ezjscServer_function_arguments=expailayouts::generate, ezxform_token, layout (id), prompt
 *   -> { proposal, layout { identifier, name, type }, lines[], diff, changed, warnings[], counts, note, model, attempts }
 *      or { error, errors[] } when the proposal did not pass the checks
 *
 *   POST ... expailayouts::apply, ezxform_token, proposal (the id generate gave)
 *   -> { applied, unchanged, layout, draft_id, revision, history_id } or { error, conflict }
 *
 * Every function checks POST, the form token, the master switch and a provider (generate only), [LayoutSettings]
 * Enabled, the policies expai/layouts and explayouts_ui_api/edit, and, for generate, the panel's rate limit per user.
 * The layout spec service (explayouts_core, channel "expai") checks the layout policies again, validates every spec,
 * and writes drafts only, in one transaction, with history and audit. Publishing stays in the editor.
 */
class expAiLayoutsServerFunctions extends expAiServerFunctions
{
    /** @var object|null the layout spec service (tests; default a new expLayoutsCoreSpecService for the current user) */
    public static $service = null;

    /** @var callable|null the sender of the generator (tests) */
    public static $sender = null;

    /** @return object the layout spec service, channel expai */
    protected static function service()
    {
        if ( self::$service !== null )
            return self::$service;
        if ( !expAiLayoutsPanel::serviceReady() )
            throw new expAiException( 'The layout service is not installed completely. Please tell the administrator.', 'explayouts_core spec service missing' );
        return new expLayoutsCoreSpecService( array( 'channel' => 'expai' ) );
    }

    /**
     * The checks of both functions after guard(): [LayoutSettings] Enabled and the two policies.
     * @return eZUser
     */
    protected static function layoutsGuard( expAiConfig $config )
    {
        if ( !expAiLayoutsGenerator::enabled( $config ) )
            throw ( new expAiException( 'Layout proposals are switched off.' ) )->translated();
        $user = eZUser::currentUser();
        if ( !self::hasPolicy( 'layouts' ) )
            throw ( new expAiException( 'You do not have access to layout proposals.' ) )->translated();
        if ( !expAiLayoutsPanel::userHas( $user, 'explayouts_ui_api', 'edit' ) )
            throw ( new expAiException( 'You may not change this layout.' ) )->translated();
        return $user;
    }

    /** generate: a proposal from the editor's description, checked as a dry run; nothing is written */
    public static function generate( $args )
    {
        $config = self::guard( false, true );
        $user = self::layoutsGuard( $config );
        try
        {
            $layout = self::post( 'layout' );
            if ( !preg_match( '/^[1-9][0-9]{0,9}$/', $layout ) )
                throw new expAiException( 'Open a layout to describe its page.' );
            expAiLayoutsRateLimit::check( $config, (int) $user->attribute( 'contentobject_id' ) );
            if ( function_exists( 'set_time_limit' ) )
                @set_time_limit( 2 * self::timeout( $config ) + 30 );
            $generator = new expAiLayoutsGenerator( $config, self::service(), self::$sender );
            try
            {
                $result = $generator->generate( (int) $layout, self::post( 'prompt' ) );
            }
            catch ( expAiLayoutsRefusedException $e )
            {
                return array( 'error' => $e->translatedMessage(), 'errors' => $e->errors );
            }
            $id = expAiLayoutsProposals::put( array( 'user_id' => (int) $user->attribute( 'contentobject_id' ), 'layout' => $result['layout']['identifier'],
                                                     'spec' => $result['spec'], 'fingerprint' => $result['fingerprint'], 'usage_ids' => $result['usage_ids'] ) );
            return array( 'proposal' => $id, 'layout' => $result['layout'], 'lines' => array_slice( $result['lines'], 0, 300 ), 'diff' => $result['diff'],
                          'changed' => $result['changed'], 'warnings' => expAiLayoutsGenerator::publicErrors( $result['warnings'] ), 'counts' => $result['counts'],
                          'note' => $result['note'], 'model' => $result['model'], 'attempts' => $result['attempts'] );
        }
        catch ( expAiException $e )
        {
            throw $e->translated();
        }
    }

    /** apply: writes a proposal of this session to the layout's draft through the layout spec service */
    public static function apply( $args )
    {
        // the model is not asked again: applying works while the provider is down, but not with the switch off
        $config = self::guard( false, false );
        if ( !$config->isEnabled() )
            throw ( new expAiException( 'Exponential Intelligence is switched off.' ) )->translated();
        $user = self::layoutsGuard( $config );
        try
        {
            $id = self::post( 'proposal' );
            $proposal = expAiLayoutsProposals::get( $id, (int) $user->attribute( 'contentobject_id' ) );
            if ( !$proposal )
                throw new expAiException( 'This proposal is no longer available. Please create it again.' );
            if ( is_array( $proposal['applied'] ) )
                return $proposal['applied'];
            $result = self::service()->applySpec( $proposal['layout'], $proposal['spec'], array(
                'base_fingerprint' => $proposal['fingerprint'], 'idempotency_key' => 'expai:' . $id ) );
            if ( empty( $result['ok'] ) )
            {
                $code = isset( $result['error']['code'] ) ? (string) $result['error']['code'] : '';
                if ( $code === 'conflict' )
                    return array( 'error' => ezpI18n::tr( 'extension/expai/error', 'The layout was changed in the meantime. Please create the proposal again.' ), 'conflict' => true );
                if ( $code === 'invalid_spec' )
                    return array( 'error' => ezpI18n::tr( 'extension/expai/error', 'The proposal of Exponential Intelligence did not pass the checks of the layout. Please rephrase the description and try again.' ),
                                  'errors' => expAiLayoutsGenerator::publicErrors( isset( $result['errors'] ) ? (array) $result['errors'] : array() ) );
                throw expAiLayoutsGenerator::serviceFailure( $result );
            }
            $answer = array( 'applied' => true, 'unchanged' => !empty( $result['unchanged'] ), 'layout' => $proposal['layout'],
                             'draft_id' => isset( $result['draft_id'] ) ? (int) $result['draft_id'] : 0,
                             'revision' => isset( $result['revision'] ) ? (int) $result['revision'] : 0,
                             'history_id' => isset( $result['history_id'] ) ? (int) $result['history_id'] : 0 );
            expAiLayoutsProposals::markApplied( $id, $answer );
            self::noteApplied( $config, $proposal, $answer );
            return $answer;
        }
        catch ( expAiException $e )
        {
            throw $e->translated();
        }
    }

    /** Adds the applied draft (revision, history id) to the logged outcome of the proposal's last usage row */
    protected static function noteApplied( expAiConfig $config, array $proposal, array $answer )
    {
        if ( !$config->flag( 'LayoutSettings', 'LogPrompts', true ) || empty( $proposal['usage_ids'] ) || self::$service !== null )
            return;
        try
        {
            $row = eZPersistentObject::fetchObject( expAiUsageLog::definition(), null, array( 'id' => (int) end( $proposal['usage_ids'] ) ) );
            if ( !$row )
                return;
            $record = json_decode( (string) $row->attribute( 'request_debug' ), true );
            if ( !is_array( $record ) || !isset( $record['layouts'] ) )
                return;
            $record['layouts']['applied'] = array( 'revision' => $answer['revision'], 'history_id' => $answer['history_id'], 'draft_id' => $answer['draft_id'], 'time' => time() );
            $row->setAttribute( 'request_debug', expAiText::cut( (string) json_encode( $record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ), 200000 ) );
            $row->store();
        }
        catch ( Throwable $e )
        {
            eZDebug::writeWarning( 'expai: the applied layout proposal was not noted in the usage log: ' . $e->getMessage(), __METHOD__ );
        }
    }
}
