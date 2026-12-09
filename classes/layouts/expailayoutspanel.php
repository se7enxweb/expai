<?php
/**
 * File containing the expAiLayoutsPanel class.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * The prompt panel as an add-on of the layout editor (explayouts_ui_api 1.3.45 or later, [App] AddOns[] in
 * settings/explayouts_ui_api.ini.append.php). The editor page asks editorAddOn() once per view; the panel is on the
 * page only when everything it needs is there, so in every other case the editor loads no file of expai and sends no
 * request to it:
 *
 *  - the layout spec service of explayouts_core with its history table,
 *  - Exponential Intelligence switched on for this siteaccess and a provider that can be called ([AISettings]),
 *  - [LayoutSettings] Enabled,
 *  - the user: expai/layouts, explayouts_ui_api/edit, and ezjscore/call for the function list "expai".
 *
 * The server functions (expAiLayoutsServerFunctions) check all of it again on every request.
 */
class expAiLayoutsPanel
{
    /** @var eZUser|null the user to decide for (tests; default the current user) */
    public static $user = null;

    /** @return eZUser|null */
    protected static function user()
    {
        return self::$user ?: eZUser::currentUser();
    }

    /** @return bool the user has module/function (any limitation counts) */
    public static function userHas( $user, $module, $function )
    {
        if ( !$user || !( $user instanceof eZUser ) || !$user->isRegistered() )
            return false;
        $access = $user->hasAccessTo( $module, $function );
        return isset( $access['accessWord'] ) && $access['accessWord'] !== 'no';
    }

    /** @return bool the user may call ezjscore functions of the function list "expai" */
    public static function userCanCall( $user )
    {
        if ( !$user || !( $user instanceof eZUser ) || !$user->isRegistered() )
            return false;
        $access = $user->hasAccessTo( 'ezjscore', 'call' );
        $word = isset( $access['accessWord'] ) ? $access['accessWord'] : 'no';
        if ( $word === 'yes' )
            return true;
        if ( $word !== 'limited' )
            return false;
        foreach ( isset( $access['policies'] ) ? (array) $access['policies'] : array() as $limitation )
        {
            $lists = isset( $limitation['FunctionList'] ) ? (array) $limitation['FunctionList'] : array();
            if ( !$lists || in_array( 'expai', $lists, true ) )
                return true;
        }
        return false;
    }

    /** @return bool the layout spec service of explayouts_core is installed (with its history table) */
    public static function serviceReady()
    {
        if ( !class_exists( 'expLayoutsCoreSpecService' ) || !method_exists( 'expLayoutsCoreSpecService', 'applySpec' ) )
            return false;
        return !class_exists( 'expLayoutsCoreSpecTables' ) || expLayoutsCoreSpecTables::exists() === true;
    }

    /**
     * Why the panel is not offered to the user, or '' when it is.
     * @return string service | switched_off | not_configured | disabled | policy | edit | call
     */
    public static function unavailable( ?expAiConfig $config = null, $user = null )
    {
        $config = $config ?: expAiConfig::instance();
        $user = $user ?: self::user();
        if ( !self::serviceReady() )
            return 'service';
        if ( !$config->isEnabled() )
            return 'switched_off';
        if ( !$config->isConfigured() )
            return 'not_configured';
        if ( !expAiLayoutsGenerator::enabled( $config ) )
            return 'disabled';
        if ( !self::userHas( $user, 'expai', 'layouts' ) )
            return 'policy';
        if ( !self::userHas( $user, 'explayouts_ui_api', 'edit' ) )
            return 'edit';
        if ( !self::userCanCall( $user ) )
            return 'call';
        return '';
    }

    /**
     * The add-on of the layout editor page (expLayoutsUIEditorAddOns): null when the panel is not for this user.
     * @return array|null
     */
    public static function editorAddOn()
    {
        try
        {
            $config = expAiConfig::instance();
            if ( self::unavailable( $config ) !== '' )
                return null;
            $call = '/ezjscore/call';
            eZURI::transformURI( $call, false, 'relative', false );
            return array(
                'name' => 'expai-layouts',
                'stylesheets' => array( 'stylesheets/expai_layouts.css' ),
                'javascripts' => array( 'javascript/expai_layouts.js' ),
                'data' => array( 'call' => $call, 'max_prompt' => expAiLayoutsGenerator::maxPromptLength( $config ), 'texts' => self::texts() ),
            );
        }
        catch ( Throwable $e )
        {
            eZDebug::writeError( 'expai: the layout prompt panel is left out: ' . $e->getMessage(), __METHOD__ );
            return null;
        }
    }

    /** @return array the texts of the panel in the interface language */
    public static function texts()
    {
        $t = function ( $text ) { return ezpI18n::tr( 'extension/expai/layouts', $text ); };
        return array(
            'open' => $t( 'Describe the page' ),
            'open_title' => $t( 'Describe the page and let Exponential Intelligence propose its blocks' ),
            'title' => $t( 'Describe the page' ),
            'close' => $t( 'Close' ),
            'label' => $t( 'What should this layout hold?' ),
            'hint' => $t( 'For example: a landing page with a hero, three features and a contact form. The proposal changes only the draft; you review and publish it in the editor.' ),
            'generate' => $t( 'Create proposal' ),
            'generating' => $t( 'Creating the proposal ...' ),
            'apply' => $t( 'Apply as draft' ),
            'applying' => $t( 'Applying ...' ),
            'discard' => $t( 'Discard' ),
            'changes' => $t( 'Changes to the draft' ),
            'no_changes' => $t( 'The proposal changes nothing.' ),
            'summary' => $t( '%added added, %removed removed, %changed changed' ),
            'warnings' => $t( 'Notes of the checks' ),
            'errors' => $t( 'Problems found' ),
            'applied' => $t( 'The proposal is in the draft. The editor reloads the layout now; review it and publish it as usual.' ),
            'no_layout' => $t( 'Open a layout to describe its page.' ),
            'failed' => $t( 'The request failed. Please try again.' ),
            'too_long' => $t( 'The description is too long.' ),
            'model' => $t( 'Model: %model' ),
            'optional' => $t( 'Optional: the editor works the same without it.' ),
            'op_add' => $t( 'Added:' ),
            'op_remove' => $t( 'Removed:' ),
            'op_change' => $t( 'Changed:' ),
            'op_keep' => $t( 'Kept:' ),
        );
    }
}
