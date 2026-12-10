<?php
/**
 * File containing the expAiToolUpdateLayoutDraft class.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * update_layout_draft: changes blocks of a layout draft (service updateDraft): parameters, translations, position,
 * collection. A published layout is never changed. In a thread with staged review the change is proposed as a change of
 * kind "layout" instead (expAiLayoutChange).
 */
class expAiToolUpdateLayoutDraft extends expAiLayoutTool
{
    public function writes()
    {
        return true;
    }

    public function description()
    {
        return 'Changes blocks of an unpublished layout draft. patch is {"blocks": {"<block id>": {"parameters"?, "translations"?, "position"?, '
             . '"collection"?}}, "refs"?: {"item:<n>": <object id>}}, block ids as the layout service reports them. The whole patch is checked '
             . 'first: an invalid one changes nothing and the answer lists every problem. A published layout is not changed. In a thread with '
             . 'staged review the change is proposed to the editor instead; calling the tool again for the same layout replaces that proposal.';
    }

    public function inputSchema()
    {
        return array( 'type' => 'object', 'properties' => array(
            'layout_id' => array( 'type' => 'integer', 'description' => 'The id of the layout draft' ),
            'patch' => array( 'type' => 'object', 'description' => 'The changes, by block id' ),
        ), 'required' => array( 'layout_id', 'patch' ), 'additionalProperties' => false );
    }

    /** @var bool the last call proposed the change for review (staged review) */
    protected $staged = false;

    public function execute( array $input, expAiToolContext $context )
    {
        $this->staged = false;
        $stager = $this->stagerFor( $context );
        $this->requireRights( $context, true );
        $id = isset( $input['layout_id'] ) ? (int) $input['layout_id'] : 0;
        if ( !isset( $input['patch'] ) || !is_array( $input['patch'] ) || !$input['patch'] )
            throw new expAiException( 'Give the changes as a patch object with blocks.' );
        // only the drafts this conversation created (in staged review: the ones its accepted proposals wrote), not
        // another editor's draft, not one outside its scope
        $own = $this->ownDrafts( $context );
        if ( $stager )
            $own = array_merge( $own, array_map( 'intval', $stager->appliedLayoutIDs() ) );
        if ( !in_array( $id, $own, true ) )
            throw new expAiException( 'Only layout drafts created in this conversation are changed; the layout %id was not. Tell the editor what to change in the layout editor instead.',
                                      'layout not created in this conversation', 403, array( '%id' => $id ) );
        if ( $stager )
            return $this->stage( $stager, $id, $input['patch'] );
        $answer = $this->callService( 'updateDraft', array( $id ), array( 'patch' => self::json( $input['patch'] ) ) );
        if ( is_array( $answer ) && empty( $answer['ok'] ) && isset( $answer['error']['code'] ) && (int) $answer['error']['code'] === 409 )
            throw new expAiException( 'The layout %id is published; only layout drafts are changed. Tell the editor to make a draft of it in the layout editor first.',
                                      'layout published', 409, array( '%id' => $id ) );
        $data = $this->data( $answer, 'updateDraft' );
        return array( 'status' => 'layout draft changed (not published)', 'layout_id' => isset( $data['id'] ) ? (int) $data['id'] : $id,
                      'changed' => isset( $data['changed'] ) ? (int) $data['changed'] : 0 );
    }

    /**
     * Staged review: the patch is checked as the service would check it and compared with the draft as it is now,
     * value by value; the differences are proposed as one change. Nothing is written into the layout.
     * @return array the tool result
     */
    protected function stage( $stager, $id, array $patch )
    {
        $layout = $this->currentDraft( $id );
        $this->refuseProblems( $this->patchProblems( $id, $patch ), 'updateDraft' );
        $payload = expAiLayoutChange::updatePayload( $id, $patch );
        $main = isset( $layout['main_language'] ) ? (string) $layout['main_language'] : '';
        $this->refuseLanguages( expAiLayoutChange::languages( $payload, $main ) );
        $preview = expAiLayoutChange::updatePreview( $layout, $patch );
        if ( !expAiLayoutChange::blockCount( $preview ) )
            return array( 'status' => 'nothing to stage: the values equal the layout draft', 'layout_id' => (int) $id );
        $result = $stager->stageLayout( $payload, $preview, $main, (int) $preview['node_id'], (int) $id,
                                        expAiLayoutChange::baseValue( $layout, $patch ), expAiLayoutChange::updateKey( $id ) );
        $this->staged = true;
        return $result + array( 'layout_id' => (int) $id,
                                'note' => 'Nothing is written until the editor accepts the change in the Changes tab; it is written into the layout draft, never published.' );
    }

    public function stepText( array $input )
    {
        return $this->staged ? 'Proposed changes to the layout draft %id for review' : 'Changed the layout draft %id';
    }

    public function stepArguments( array $input, $result )
    {
        return array( '%id' => isset( $input['layout_id'] ) ? (int) $input['layout_id'] : 0 );
    }
}
