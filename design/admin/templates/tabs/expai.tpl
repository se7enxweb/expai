{* The "Exponential Intelligence" panel of the content full view (admininterface.ini [AdditionalTab_expai]).
   The sections come from expai.ini [PanelSettings] Sections[]; the conversation and the drafts are loaded by
   expai.js through ezjscore (expai::load), so nothing personal is part of the cached view. *}
{if and( fetch( 'expai', 'switched_on' ),
         fetch( 'user', 'has_access_to', hash( 'module', 'expai', 'function', 'write' ) ),
         or( $node.can_edit, $node.can_create ) )}
<section class="exp-ai exp-ai-panel" id="exp-ai-panel" data-node-id="{$node.node_id}" aria-labelledby="exp-ai-panel-title">
    <header class="exp-ai-head">
        <span class="exp-ai-mark" aria-hidden="true"></span>
        <div>
            <h2 id="exp-ai-panel-title">{'Exponential Intelligence'|i18n( 'extension/expai/panel' )}</h2>
        </div>
        {include uri='design:expai/parts/help_link.tpl' page='full-view-panel' label='the Intelligence tab'|i18n( 'extension/expai/help' ) text='?'}
    </header>
{if $node.can_edit}
    <p class="exp-ai-intro">{'Ask for new content under "%name" or for changes to it. Everything is written as drafts that you own; nothing is published until you decide.'|i18n( 'extension/expai/panel',, hash( '%name', $node.name ) )|wash}</p>
{else}
    <p class="exp-ai-intro">{'Ask for new content under "%name". You may create content below it but not change it. Everything is written as drafts that you own; nothing is published until you decide.'|i18n( 'extension/expai/panel',, hash( '%name', $node.name ) )|wash}</p>
{/if}
{foreach ezini( 'PanelSettings', 'Sections', 'expai.ini' ) as $exp_ai_section}
    {def $exp_ai_section_group=concat( 'PanelSection_', $exp_ai_section )
         $exp_ai_needs_edit=false()}
    {if ezini_hasvariable( $exp_ai_section_group, 'RequiresEdit', 'expai.ini' )}
        {set $exp_ai_needs_edit=eq( ezini( $exp_ai_section_group, 'RequiresEdit', 'expai.ini' ), 'true' )}
    {/if}
    {if or( $node.can_edit, $exp_ai_needs_edit|not )}
    {include uri=concat( 'design:', ezini( concat( 'PanelSection_', $exp_ai_section ), 'Template', 'expai.ini' ) ) node=$node section=$exp_ai_section}
    {/if}
    {undef $exp_ai_section_group $exp_ai_needs_edit}
{/foreach}
    <script type="application/json" class="exp-ai-strings">{hash(
        'you', 'You'|i18n( 'extension/expai/panel' ),
        'assistant', 'Exponential Intelligence'|i18n( 'extension/expai/panel' ),
        'assistant_short', 'Exponential Intelligence'|i18n( 'extension/expai/panel' ),
        'lookups', '%count lookup(s)'|i18n( 'extension/expai/panel' ),
        'working', 'Exponential Intelligence is working...'|i18n( 'extension/expai/panel' ),
        'error', 'Something went wrong:'|i18n( 'extension/expai/panel' ),
        'timeout', 'The server did not answer in time. Please try again.'|i18n( 'extension/expai/panel' ),
        'session_expired', 'Your session has expired. Reload the page and sign in again.'|i18n( 'extension/expai/panel' ),
        'poll_lost', 'The connection to the run was lost. Reload the page to follow it.'|i18n( 'extension/expai/panel' ),
        'answer_ready', 'The answer is ready.'|i18n( 'extension/expai/panel' ),
        'draft_gone', 'This draft no longer exists.'|i18n( 'extension/expai/panel' ),
        'continue', 'Continue'|i18n( 'extension/expai/panel' ),
        'interrupted', 'The last answer was interrupted.'|i18n( 'extension/expai/panel' ),
        'reset_confirm', 'Start a new conversation? The drafts stay.'|i18n( 'extension/expai/panel' ),
        'no_drafts', 'No drafts yet.'|i18n( 'extension/expai/panel' ),
        'edit', 'Edit'|i18n( 'extension/expai/panel' ),
        'view', 'View version'|i18n( 'extension/expai/panel' ),
        'what_changed', 'What changed'|i18n( 'extension/expai/revert' ),
        'open', 'Open'|i18n( 'extension/expai/panel' ),
        'discard', 'Discard'|i18n( 'extension/expai/panel' ),
        'discard_confirm', 'Discard the draft "%name"? This cannot be undone.'|i18n( 'extension/expai/panel' ),
        'version', 'Version %version'|i18n( 'extension/expai/panel' ),
        'status_draft', 'Draft'|i18n( 'extension/expai/panel' ),
        'status_kept', 'Saved as draft'|i18n( 'extension/expai/panel' ),
        'status_pending', 'Waiting for approval'|i18n( 'extension/expai/panel' ),
        'status_published', 'Published'|i18n( 'extension/expai/panel' ),
        'approval_approval', 'Waits for approval when sent'|i18n( 'extension/expai/panel' ),
        'approval_possible', 'May wait for approval when sent'|i18n( 'extension/expai/panel' ),
        'approval_direct', 'Published at once when sent (no approval applies)'|i18n( 'extension/expai/panel' ),
        'select_some', 'Select at least one draft.'|i18n( 'extension/expai/panel' ),
        'summary_approval', '%count will wait for approval'|i18n( 'extension/expai/panel' ),
        'summary_possible', '%count may wait for approval'|i18n( 'extension/expai/panel' ),
        'summary_direct', '%count will be published at once (no approval applies)'|i18n( 'extension/expai/panel' ),
        'send_confirm', 'Send %count draft(s)? %summary.'|i18n( 'extension/expai/panel' ),
        'kept', 'Kept as drafts. You find them under My drafts.'|i18n( 'extension/expai/panel' ),
        'sent_published', '"%name" was published.'|i18n( 'extension/expai/panel' ),
        'sent_pending', '"%name" is waiting for approval.'|i18n( 'extension/expai/panel' ),
        'sent_draft', '"%name" was not published: the publishing workflow stopped it. It is still a draft.'|i18n( 'extension/expai/panel' ),
        'label', 'Exponential Intelligence'|i18n( 'extension/expai/label' ),
        'label_full', 'Exponential Intelligence'|i18n( 'extension/expai/label' )
    )|expai_json}</script>
</section>
{/if}
