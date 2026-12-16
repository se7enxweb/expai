<?php
/**
 * File containing the expAiLayoutTool class.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * Base of the layout tools (get_layout_options, create_layout_draft, update_layout_draft). They call the services of
 * the layouts domain of explayouts in process, as the current user, never over HTTP, and are offered only where
 * explayouts is active. A write needs the policies expai/write and explayouts/edit; a missing one is reported to the
 * model with the roles that have it, and the content tools keep working.
 */
abstract class expAiLayoutTool extends expAiTool
{
    /** The service class of the layouts domain. */
    const SERVICES = 'expLayoutsServices';

    /**
     * @param string[]|null $active the active extensions (null: this siteaccess)
     * @return bool explayouts is active and its service class is defined (it needs expservices)
     */
    public static function layoutsActive( ?array $active = null )
    {
        return expAiConfig::extensionActive( 'explayouts', $active )
            && class_exists( self::SERVICES ) && class_exists( 'expServiceBase' ) && is_subclass_of( self::SERVICES, 'expServiceBase' );
    }

    /** @return bool the registry offers the tool only where explayouts is active */
    public function available( expAiConfig $config )
    {
        return self::layoutsActive( $this->activeExtensions() );
    }

    /** @return string[]|null the active extensions the availability is decided on (null: this siteaccess) */
    protected function activeExtensions()
    {
        return null;
    }

    /**
     * @return int[] the layout drafts create_layout_draft wrote in this conversation: in this step, and in the
     * successful results of earlier calls kept in the conversation's messages
     */
    protected function ownDrafts( expAiToolContext $context )
    {
        $ids = $context->layoutDrafts;
        if ( $context->conversation )
            $ids = array_merge( $ids, self::createdLayoutIDs( $context->conversation->messages() ) );
        return array_values( array_unique( array_map( 'intval', $ids ) ) );
    }

    /** @return int[] the layout_id of every successful create_layout_draft result in the messages */
    public static function createdLayoutIDs( array $messages )
    {
        $uses = array();
        $ids = array();
        foreach ( $messages as $message )
        {
            $role = isset( $message['role'] ) ? $message['role'] : '';
            $content = $role === 'assistant' && isset( $message['content_json'] ) ? json_decode( (string) $message['content_json'], true )
                     : ( isset( $message['content'] ) ? $message['content'] : array() );
            // a result answers only a call of the assistant message directly before it
            if ( $role === 'assistant' )
                $uses = array();
            foreach ( is_array( $content ) ? $content : array() as $block )
            {
                if ( !is_array( $block ) || !isset( $block['type'] ) )
                    continue;
                if ( $role === 'assistant' && $block['type'] === 'tool_use' && isset( $block['name'], $block['id'] ) && $block['name'] === 'create_layout_draft' )
                    $uses[(string) $block['id']] = true;
                elseif ( $role !== 'assistant' && $block['type'] === 'tool_result' && isset( $block['tool_use_id'], $uses[(string) $block['tool_use_id']] ) && empty( $block['is_error'] ) )
                {
                    $data = json_decode( isset( $block['content'] ) && is_string( $block['content'] ) ? $block['content'] : '', true );
                    if ( isset( $data['layout_id'] ) && (int) $data['layout_id'] > 0 )
                        $ids[] = (int) $data['layout_id'];
                }
            }
            if ( $role !== 'assistant' )
                $uses = array();
        }
        return $ids;
    }

    /**
     * @param bool $write the tool writes a layout draft
     * @return string[] the policies ("module/function") the current user lacks for this tool
     */
    protected function missingRights( expAiToolContext $context, $write )
    {
        $needed = $write ? array( array( 'expai', 'write' ), array( 'explayouts', 'edit' ) ) : array( array( 'explayouts', 'read' ) );
        $missing = array();
        foreach ( $needed as $policy )
            if ( !$this->userHas( $context, $policy[0], $policy[1] ) )
                $missing[] = $policy[0] . '/' . $policy[1];
        return $missing;
    }

    /** @return bool the user of the context has the policy (any limitation counts as yes) */
    protected function userHas( expAiToolContext $context, $module, $function )
    {
        $user = $context->user instanceof eZUser ? $context->user : eZUser::currentUser();
        if ( !$user instanceof eZUser || !$user->isRegistered() )
            return false;
        $access = $user->hasAccessTo( $module, $function );
        return isset( $access['accessWord'] ) && $access['accessWord'] !== 'no';
    }

    /** Refuses the call when a policy is missing, naming it and who could do the work instead. */
    protected function requireRights( expAiToolContext $context, $write )
    {
        $missing = $this->missingRights( $context, $write );
        if ( !$missing )
            return;
        $roles = null;
        foreach ( $missing as $policy )
        {
            list( $module, $function ) = explode( '/', $policy );
            $have = $this->rolesWith( $module, $function );
            $roles = $roles === null ? $have : array_values( array_intersect( $roles, $have ) );
        }
        $who = $roles ? 'Roles that may hold it: ' . implode( ', ', array_slice( $roles, 0, 10 ) ) . '; an editor with one of them can do it, or an administrator can grant it.'
                      : 'Ask an administrator to grant it.';
        throw new expAiException( 'You may not use %tool: the policy %missing is missing. %who The content drafts and the other tools are not affected; tell the editor what is missing.',
                                  'missing ' . implode( ', ', $missing ), 403,
                                  array( '%tool' => $this->name, '%missing' => implode( ', ', $missing ), '%who' => $who ) );
    }

    /**
     * @return string[] the names of the roles with a policy for the function (or for all of the module or of every
     * module), without limitations considered
     */
    protected function rolesWith( $module, $function )
    {
        try
        {
            $db = eZDB::instance();
            $rows = $db->arrayQuery( "SELECT DISTINCT r.name FROM ezrole r, ezpolicy p WHERE p.role_id = r.id AND r.version = 0"
                                   . " AND p.module_name IN ( '" . $db->escapeString( (string) $module ) . "', '*' )"
                                   . " AND p.function_name IN ( '" . $db->escapeString( (string) $function ) . "', '*' ) ORDER BY r.name" );
        }
        catch ( Throwable $e )
        {
            return array();
        }
        return is_array( $rows ) ? array_values( array_map( 'strval', array_column( $rows, 'name' ) ) ) : array();
    }

    /* ------------------------------------------------------- staged review */

    /**
     * The stager of a thread with staged review; a staged context without a thread is
     * refused, as there is nowhere to propose the layout.
     * @return expAiChangeStager|null null outside staged review
     * @throws expAiException
     */
    protected function stagerFor( expAiToolContext $context )
    {
        if ( empty( $context->staged ) )
            return null;
        $stager = $this->layoutStager( $context );
        if ( !$stager )
            throw new expAiException( 'This thread reviews changes before they are written, but has no staged review to propose the layout in. Describe the layout to the editor instead.', 'staged review without a thread' );
        return $stager;
    }

    /** @return expAiChangeStager|null the stager of the context's thread */
    protected function layoutStager( expAiToolContext $context )
    {
        return expAiChangeStager::forContext( $context );
    }

    /** @return array[] the problems of a plan, as createDraftFromPlan would report them */
    protected function planProblems( array $plan, $refs )
    {
        return expLayoutsPlanValidator::checkPlan( $plan, $refs );
    }

    /** @return array[] the problems of a patch of a layout draft, as updateDraft would report them */
    protected function patchProblems( $layoutID, array $patch )
    {
        $layout = expLayoutsLayout::fetch( (int) $layoutID );
        if ( !$layout instanceof expLayoutsLayout )
            return array( array( 'path' => '', 'message' => 'No layout with the id ' . (int) $layoutID ) );
        return expLayoutsPlanValidator::checkPatch( $layout, $patch );
    }

    /** @return string[] the languages of the list the current user may not write layouts in */
    protected function languagesNotEditable( array $languages )
    {
        $denied = array();
        foreach ( $languages as $language )
            if ( !expLayoutsLanguageAccess::canEdit( 'explayouts', (string) $language ) )
                $denied[] = (string) $language;
        return $denied;
    }

    /** @return string why the current user may not attach a layout to the node ('' when they may: edit right on it) */
    protected function nodeRefusal( $nodeID )
    {
        $node = eZContentObjectTreeNode::fetch( (int) $nodeID );
        if ( !$node instanceof eZContentObjectTreeNode )
            return 'Node ' . (int) $nodeID . ' does not exist';
        return $node->canEdit() ? '' : 'No edit access to node ' . (int) $nodeID;
    }

    /**
     * Refuses a plan or patch with problems, worded as the layout service words its 422 answer.
     * @throws expAiException
     */
    protected function refuseProblems( array $problems, $method )
    {
        if ( !$problems )
            return;
        $lines = array();
        foreach ( $problems as $problem )
            $lines[] = ( isset( $problem['path'] ) && $problem['path'] !== '' ? $problem['path'] . ': ' : '' ) . ( isset( $problem['message'] ) ? $problem['message'] : '' );
        throw new expAiException( 'The layout service %service refused the call: %error', 'service layouts::' . $method . ' HTTP 422', 422,
                                  array( '%service' => 'layouts::' . $method, '%error' => expAiText::cut( 'The request is not valid: ' . implode( ' | ', $lines ), 3000 ) ) );
    }

    /**
     * Refuses languages the current user may not write layouts in.
     * @throws expAiException
     */
    protected function refuseLanguages( array $languages )
    {
        $denied = $this->languagesNotEditable( $languages );
        if ( $denied )
            throw new expAiException( 'You may not write layouts in %languages. Leave those languages out, or tell the editor who may write them.',
                                      'layout languages', 403, array( '%languages' => implode( ', ', $denied ) ) );
    }

    /**
     * Writes an accepted layout change as the current user (the editor who accepts it): the whole layout in one call
     * of the layout services, a new layout then attached to its page by a rule that waits until the layout is
     * published. The rights are checked now, for this user; the staged proposal grants nothing. A change of a layout
     * draft that changed since it was proposed is not written ("conflict").
     * @param array|null $payload the change's payload with resolved refs and node (a written page tree), null: as staged
     * @return array action, layout_id, and identifier, preview, blocks, attached (a new layout), changed (a patch), or
     *               conflict
     * @throws expAiException a missing right, a published layout, a refusal of the service
     */
    public function applyStaged( expAiChange $change, expAiToolContext $context, ?array $payload = null )
    {
        $this->requireRights( $context, true );
        $payload = $payload ?: expAiLayoutChange::payload( $change );
        if ( $payload['action'] === 'create' )
        {
            $draft = $this->data( $this->callService( 'createDraftFromPlan', array(), self::planPost( $payload['plan'], $payload['refs'] ) ), 'createDraftFromPlan' );
            $layoutID = isset( $draft['id'] ) ? (int) $draft['id'] : 0;
            return array( 'action' => 'create', 'layout_id' => $layoutID, 'identifier' => isset( $draft['identifier'] ) ? (string) $draft['identifier'] : '',
                          'preview' => isset( $draft['preview'] ) ? (string) $draft['preview'] : '', 'blocks' => isset( $draft['blocks'] ) ? (int) $draft['blocks'] : 0,
                          'attached' => $payload['node_id'] > 0 && $layoutID > 0 ? $this->attach( $layoutID, $payload['node_id'] ) : null );
        }
        $id = (int) $payload['layout_id'];
        $layout = $this->currentDraft( $id );
        if ( expAiChange::hash( expAiLayoutChange::baseValue( $layout, $payload['patch'] ) ) !== (string) $change->attribute( 'base_hash' ) )
            return array( 'action' => 'update', 'layout_id' => $id, 'conflict' => true );
        $data = $this->data( $this->callService( 'updateDraft', array( $id ), array( 'patch' => self::json( $payload['patch'] ) ) ), 'updateDraft' );
        return array( 'action' => 'update', 'layout_id' => $id, 'changed' => isset( $data['changed'] ) ? (int) $data['changed'] : 0,
                      'preview' => 'explayouts/layout_preview/' . $id . '/1' );
    }

    /**
     * @return array the layout draft as the service "layout" reads it
     * @throws expAiException 409 for a published layout, or the service's refusal
     */
    protected function currentDraft( $id )
    {
        $layout = $this->data( $this->callService( 'layout', array( (int) $id ) ), 'layout' );
        if ( !is_array( $layout ) || !isset( $layout['status'] ) || (int) $layout['status'] !== 1 )
            throw new expAiException( 'The layout %id is published; only layout drafts are changed. Tell the editor to make a draft of it in the layout editor first.',
                                      'layout published', 409, array( '%id' => (int) $id ) );
        return $layout;
    }

    /**
     * Attaches a layout draft to a node; a refusal is reported with the draft, which stays.
     * @return array node_id with rule_id, active, existing_rule, or with attach_error
     */
    protected function attach( $layoutID, $nodeID )
    {
        $answer = $this->callService( 'attachToNode', array( (int) $layoutID, (int) $nodeID ) );
        $error = self::errorOf( $answer );
        if ( $error !== '' )
            return array( 'node_id' => (int) $nodeID, 'attach_error' => expAiText::cut( $error, 500 ) );
        return array( 'node_id' => (int) $nodeID, 'rule_id' => isset( $answer['data']['rule_id'] ) ? (int) $answer['data']['rule_id'] : 0,
                      'active' => !empty( $answer['data']['enabled'] ),
                      'existing_rule' => isset( $answer['data']['existing_rule'] ) ? $answer['data']['existing_rule'] : null );
    }

    /** @return array the POST fields of createDraftFromPlan */
    protected static function planPost( array $plan, array $refs )
    {
        $post = array( 'plan' => self::json( $plan ) );
        if ( $refs )
            $post['refs'] = self::json( $refs );
        return $post;
    }

    /** @return string a plan, refs or patch as the services read it */
    protected static function json( $value )
    {
        return (string) json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    }

    /**
     * Calls a service of the layouts domain in process as the current user; the editor's own request was already
     * checked by expai, so the POST and form token checks of an HTTP call are passed for this call only.
     *
     * @param array $args positional arguments
     * @param array|null $post the POST fields of a write
     * @return array the service envelope
     */
    protected function callService( $method, array $args = array(), ?array $post = null )
    {
        $class = self::SERVICES;
        $write = !empty( $class::$services[$method]['write'] );
        $trust = expServiceBase::$trustRequest;
        $postData = expServiceBase::$postData;
        // a write reads only the fields given here, never the POST of the editor's own request
        if ( $write )
        {
            expServiceBase::$trustRequest = true;
            expServiceBase::$postData = $post !== null ? $post : array();
        }
        try
        {
            return expServiceBase::invoke( self::SERVICES, (string) $method, array_map( 'strval', $args ) );
        }
        finally
        {
            expServiceBase::$trustRequest = $trust;
            expServiceBase::$postData = $postData;
        }
    }

    /**
     * @return mixed the data of a successful answer
     * @throws expAiException with the service's code and message (a 422 lists every problem of the plan or patch)
     */
    protected function data( $envelope, $method )
    {
        if ( is_array( $envelope ) && !empty( $envelope['ok'] ) )
            return array_key_exists( 'data', $envelope ) ? $envelope['data'] : null;
        $error = is_array( $envelope ) && isset( $envelope['error'] ) && is_array( $envelope['error'] ) ? $envelope['error'] : array();
        $code = isset( $error['code'] ) ? (int) $error['code'] : 0;
        $message = isset( $error['message'] ) ? expAiText::cut( (string) $error['message'], $code >= 500 ? 200 : 3000 ) : 'no answer';
        throw new expAiException( 'The layout service %service refused the call: %error', 'service layouts::' . $method . ' HTTP ' . $code, $code,
                                  array( '%service' => 'layouts::' . $method, '%error' => $message ) );
    }

    /** @return string the error message of a failed answer, '' for a successful one */
    protected static function errorOf( $envelope )
    {
        if ( is_array( $envelope ) && !empty( $envelope['ok'] ) )
            return '';
        if ( !is_array( $envelope ) || !isset( $envelope['error']['message'] ) )
            return 'no answer';
        $code = isset( $envelope['error']['code'] ) ? (int) $envelope['error']['code'] : 0;
        return expAiText::cut( (string) $envelope['error']['message'], $code >= 500 ? 200 : 500 );
    }
}
