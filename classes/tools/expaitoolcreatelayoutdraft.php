<?php
/**
 * File containing the expAiToolCreateLayoutDraft class.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * create_layout_draft: a layout draft from a page plan (service createDraftFromPlan), attached to a node by a rule that
 * waits until the layout is published (service attachToNode). Never publishes; counts as a draft of the conversation.
 * In a thread with staged review the layout is proposed as a change of kind "layout" instead (expAiLayoutChange).
 */
class expAiToolCreateLayoutDraft extends expAiLayoutTool
{
    public function writes()
    {
        return true;
    }

    public function description()
    {
        return 'Creates a NEW layout as an unpublished draft from a page plan (format and block definitions: get_layout_options). '
             . 'The whole plan is checked first: an invalid plan writes nothing and the answer lists every problem. With node_id the draft '
             . 'is attached to that page by a rule that stays inactive until the layout is published together with the page; nothing is '
             . 'published here. Without staged review only a hidden page you prepared can be given as node_id. refs maps "item:<n>" of the plan to the object ids of the drafts you created. Call it once per page. '
             . 'In a thread with staged review the layout is proposed to the editor instead (nothing is written before the editor accepts '
             . 'it); to revise that proposal call the tool again with the layout_key of the answer.';
    }

    public function inputSchema()
    {
        return array( 'type' => 'object', 'properties' => array(
            'plan' => array( 'type' => 'object', 'description' => 'The page plan (see get_layout_options)' ),
            'refs' => array( 'type' => 'object', 'description' => 'Optional: "item:<n>" => object id',
                             'additionalProperties' => array( 'type' => 'integer' ) ),
            'node_id' => array( 'type' => 'integer', 'description' => 'Optional: the page (node) the layout belongs to' ),
            'layout_key' => array( 'type' => 'string', 'description' => 'Staged review only: the layout_key of an earlier proposal of this layout, to revise it' ),
        ), 'required' => array( 'plan' ), 'additionalProperties' => false );
    }

    /** @var bool the last call proposed the layout for review (staged review) */
    protected $staged = false;

    public function execute( array $input, expAiToolContext $context )
    {
        $this->staged = false;
        $stager = $this->stagerFor( $context );
        $this->requireRights( $context, true );
        if ( !isset( $input['plan'] ) || !is_array( $input['plan'] ) || !$input['plan'] )
            throw new expAiException( 'Give the page plan as an object (see get_layout_options).' );
        $refs = !empty( $input['refs'] ) && is_array( $input['refs'] ) ? $input['refs'] : array();
        $nodeID = isset( $input['node_id'] ) ? (int) $input['node_id'] : 0;
        if ( $stager )
            return $this->stage( $stager, $input['plan'], $refs, $nodeID, isset( $input['layout_key'] ) ? (string) $input['layout_key'] : '' );
        $context->checkDraftLimit();

        $draft = $this->data( $this->callService( 'createDraftFromPlan', array(), self::planPost( $input['plan'], $refs ) ), 'createDraftFromPlan' );
        $context->countDraft();
        $layoutID = isset( $draft['id'] ) ? (int) $draft['id'] : 0;
        if ( $layoutID > 0 )
            $context->layoutDrafts[] = $layoutID;

        // the draft stays when the attach fails: the answer says so, the editor can attach it in the layout editor
        $attached = null;
        if ( $nodeID > 0 && $layoutID > 0 )
        {
            $why = $this->directAttachRefusal( $nodeID );
            $attached = $why === '' ? $this->attach( $layoutID, $nodeID ) : array( 'node_id' => $nodeID, 'attach_error' => $why );
        }

        return array( 'status' => 'layout draft created (not published)', 'layout_id' => $layoutID,
                      'identifier' => isset( $draft['identifier'] ) ? (string) $draft['identifier'] : '',
                      'preview' => isset( $draft['preview'] ) ? (string) $draft['preview'] : '',
                      'blocks' => isset( $draft['blocks'] ) ? (int) $draft['blocks'] : 0,
                      'attached' => $attached,
                      'note' => 'The layout goes live only when it is published together with its page; the editor reviews the draft in the preview.' );
    }

    /**
     * Without staged review nobody looks at the layout before the waiting rule goes live with the node's next
     * publication, so the rule is written only for a node in the tree of a hidden page the assistant prepared (shown
     * only through its release). Any other page, the home page included, gets the draft without the rule.
     * @return string why the layout is not attached to the node, '' when it may be
     */
    protected function directAttachRefusal( $nodeID )
    {
        $node = eZContentObjectTreeNode::fetch( (int) $nodeID );
        if ( $node instanceof eZContentObjectTreeNode && expAiPageTree::inHiddenPageTree( $node ) )
            return '';
        return 'Without staged review a layout is attached only to a hidden page prepared by the assistant; node ' . (int) $nodeID
             . ' is not one. The draft was written; the editor can attach it in the layout editor.';
    }

    /**
     * Staged review: the plan is checked as the service would check it (every problem), with the editor's layout
     * rights for its languages and the edit right on the page, and proposed as one change. Nothing is written into
     * the layouts; a proposal is not a draft of the conversation.
     * @return array the tool result
     */
    protected function stage( $stager, array $plan, array $refs, $nodeID, $layoutKey )
    {
        $this->refuseProblems( $this->planProblems( $plan, $refs ), 'createDraftFromPlan' );
        $payload = expAiLayoutChange::createPayload( $plan, $refs, $nodeID );
        $main = isset( $plan['main_language'] ) ? (string) $plan['main_language'] : '';
        $this->refuseLanguages( expAiLayoutChange::languages( $payload, $main ) );
        if ( $nodeID > 0 && ( $why = $this->nodeRefusal( $nodeID ) ) !== '' )
            throw new expAiException( 'The layout cannot be attached to node %id: %why. Leave node_id out, or tell the editor.', 'node right', 403,
                                      array( '%id' => (int) $nodeID, '%why' => $why ) );
        $preview = expAiLayoutChange::createPreview( $plan, $nodeID );
        $result = $stager->stageLayout( $payload, $preview, $main, $nodeID, 0, '', $layoutKey );
        $this->staged = true;
        return $result + array( 'name' => $preview['name'],
                                'note' => 'Nothing is written until the editor accepts the layout in the Changes tab; accepting writes a layout draft, '
                                        . 'it is never published here. To revise this proposal, call create_layout_draft again with this layout_key.' );
    }

    public function stepText( array $input )
    {
        return $this->staged ? 'Proposed the layout "%name" for review' : 'Created the layout draft "%name"';
    }

    public function stepArguments( array $input, $result )
    {
        if ( $this->staged )
            return array( '%name' => isset( $result['name'] ) ? $result['name'] : '' );
        return array( '%name' => isset( $result['identifier'] ) ? $result['identifier'] : '' );
    }
}
