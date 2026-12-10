{* expai/translation_review: the review of a translation draft the assistant wrote (doc/translation-review.md).
   Variables: object, version, language, language_name, row (the review row, or false), attributes (per field: name,
   datatype, fallback, changed, unchanged, pairs of index, source, draft, changed, mergeable), source_changed,
   denied ("" or the first missing right), in_workflow, can_decide, reviewer_name. The buttons are drawn disabled
   and taken on by expai_review.js, which sends the decision through expaitranslation::accept|reject. *}
{ezcss_require( array( 'expai_review.css' ) )}
<div class="exp-ai exp-ai-rv-page" data-node="{$object.main_node_id}" data-language="{$language|wash}" data-version="{$version}">
    <header class="exp-ai-head">
        <span class="exp-ai-mark" aria-hidden="true"></span>
        <div>
            <h1 class="context-title">{'Review of a translation'|i18n( 'extension/expai/translation_review' )}</h1>
            <p class="exp-ai-sub">{'%name, %language, draft version %version'|i18n( 'extension/expai/translation_review',, hash( '%name', $object.name, '%language', $language_name, '%version', $version ) )|wash}
                {if $object.main_node_id} <a href={concat( 'content/view/full/', $object.main_node_id )|ezurl}><span class="a4-icon a4-bi-arrow-left" aria-hidden="true"></span> {'Back to the content'|i18n( 'extension/expai/translation_review' )}</a>{/if}</p>
        </div>
    </header>

{if $row|not}
    <p class="exp-ai-notice" role="status">{'There is no draft to review here. It may have been decided or removed.'|i18n( 'extension/expai/translation_review' )}</p>
{else}
{if eq( $row.state, 'accepted' )}
    <p class="exp-ai-notice exp-ai-rv-state exp-ai-rv-accepted" role="status"><span class="a4-icon a4-bi-check-lg" aria-hidden="true"></span> {'Accepted and published.'|i18n( 'extension/expai/translation_review' )}{if $reviewer_name} {'Reviewer: %name'|i18n( 'extension/expai/translation_review',, hash( '%name', $reviewer_name ) )|wash}{/if}</p>
{elseif eq( $row.state, 'rejected' )}
    <p class="exp-ai-notice exp-ai-rv-state exp-ai-rv-rejected" role="status"><span class="a4-icon a4-bi-x-lg" aria-hidden="true"></span> {'Rejected.'|i18n( 'extension/expai/translation_review' )}{if $reviewer_name} {'Reviewer: %name'|i18n( 'extension/expai/translation_review',, hash( '%name', $reviewer_name ) )|wash}{/if}{if $row.reason} {'Reason: %reason'|i18n( 'extension/expai/translation_review',, hash( '%reason', $row.reason ) )|wash}{/if}</p>
{elseif $in_workflow}
    <p class="exp-ai-notice exp-ai-rv-state exp-ai-rv-waiting" role="status"><span class="a4-icon a4-bi-hourglass-split" aria-hidden="true"></span> {'For review - in workflow. A workflow holds this version; its reviewers decide it.'|i18n( 'extension/expai/translation_review' )}</p>
{elseif $denied}
    <p class="exp-ai-notice exp-ai-rv-state" role="status"><span class="a4-icon a4-bi-exclamation-triangle" aria-hidden="true"></span> {'You can read this draft but not decide it: you lack the right to review, or to edit or publish in this language.'|i18n( 'extension/expai/translation_review' )}</p>
{/if}
{if $source_changed.changed}
    <p class="exp-ai-notice exp-ai-rv-state exp-ai-rv-warn" role="status"><span class="a4-icon a4-bi-exclamation-triangle" aria-hidden="true"></span> {'The source was published again after the draft was made (version %from, now %to). The draft may be out of date.'|i18n( 'extension/expai/translation_review',, hash( '%from', $source_changed.from, '%to', $source_changed.to ) )|wash}
        {if $object.main_node_id}<a class="exp-ai-rv-check-link" href={concat( 'content/view/full/', $object.main_node_id )|ezurl}>{'Check the translations of this content again'|i18n( 'extension/expai/translation_review' )}</a>{/if}</p>
{/if}

    <p class="exp-ai-act-note exp-ai-rv-note" aria-live="polite" role="status"></p>

{foreach $attributes as $identifier => $attribute}
    <section class="exp-ai-card exp-ai-rv-field" aria-labelledby="exp-ai-rv-{$identifier|wash}" data-field="{$identifier|wash}">
        <h2 id="exp-ai-rv-{$identifier|wash}"><span class="a4-icon a4-bi-translate" aria-hidden="true"></span> {$attribute.name|wash}
            <small class="exp-ai-muted">{'%changed of %count block(s) changed'|i18n( 'extension/expai/translation_review',, hash( '%changed', $attribute.changed, '%count', sum( $attribute.changed, $attribute.unchanged ) ) )|wash}</small></h2>
{if $attribute.fallback}
        <p class="exp-ai-hint">{'The structure of the draft differs from the source, so the whole field is shown as one block and can only be taken or left as a whole.'|i18n( 'extension/expai/translation_review' )}</p>
{/if}
{if $can_decide}
        <label class="exp-ai-rv-whole"><input type="checkbox" data-exp-ai-rv-field="{$identifier|wash}" /> {'Take the whole field'|i18n( 'extension/expai/translation_review' )}</label>
{/if}
        <div class="exp-ai-rv-grid exp-ai-rv-head" aria-hidden="true">
            <div>{'Source'|i18n( 'extension/expai/translation_review' )}</div>
            <div>{'Draft'|i18n( 'extension/expai/translation_review' )}</div>
        </div>
{foreach $attribute.pairs as $pair}
        <div class="exp-ai-rv-grid exp-ai-rv-pair{if $pair.changed} exp-ai-rv-changed{/if}">
            <div class="exp-ai-rv-source"><span class="exp-ai-sr">{'Source'|i18n( 'extension/expai/translation_review' )}</span>{$pair.source|wash}</div>
            <div class="exp-ai-rv-draft">
{if and( $pair.changed, $can_decide, $attribute.fallback|not, $pair.mergeable )}
                <label class="exp-ai-rv-pick"><input type="checkbox" data-exp-ai-rv-block="{$identifier|wash}" value="{$pair.index}" /> {'Take this block'|i18n( 'extension/expai/translation_review' )}</label>
{/if}
{if and( $can_decide, $attribute.fallback|not, $pair.mergeable )}
                <textarea class="box exp-ai-rv-edit" rows="3" data-exp-ai-rv-edit="{$identifier|wash}" data-index="{$pair.index}" aria-label="{'Edit the draft'|i18n( 'extension/expai/translation_review' )}">{$pair.coded|wash}</textarea>
{else}
                <span class="exp-ai-sr">{'Draft'|i18n( 'extension/expai/translation_review' )}</span>{$pair.draft|wash}
{/if}
            </div>
        </div>
{/foreach}
    </section>
{/foreach}

{if $can_decide}
    <section class="exp-ai-card exp-ai-rv-actions" aria-label="{'Decision'|i18n( 'extension/expai/translation_review' )}">
        <p class="exp-ai-hint">{'Accepting publishes the translation as a new version made in your name, through the publishing workflow of the content, if there is one. Edited blocks are taken with it. Rejecting removes the draft; nothing is translated again by itself.'|i18n( 'extension/expai/translation_review' )}</p>
        <div class="exp-ai-actions">
            <button type="button" class="defaultbutton exp-ai-btn" data-exp-ai-rv-act="accept" disabled="disabled"><span class="a4-icon a4-bi-check-lg" aria-hidden="true"></span> {'Accept and publish'|i18n( 'extension/expai/translation_review' )}</button>
            <button type="button" class="button exp-ai-btn" data-exp-ai-rv-act="accept_parts" disabled="disabled"><span class="a4-icon a4-bi-check-lg" aria-hidden="true"></span> {'Accept the chosen parts'|i18n( 'extension/expai/translation_review' )}</button>
        </div>
        <p>
            <label class="exp-ai-label">{'Reason for rejecting (optional)'|i18n( 'extension/expai/translation_review' )}
                <input type="text" class="box" maxlength="255" data-exp-ai-rv-reason="1" /></label>
            <button type="button" class="button exp-ai-btn" data-exp-ai-rv-act="reject" disabled="disabled"><span class="a4-icon a4-bi-x-lg" aria-hidden="true"></span> {'Reject the draft'|i18n( 'extension/expai/translation_review' )}</button>
        </p>
    </section>
{/if}
    <script type="application/json" class="exp-ai-rv-strings">{hash(
        'error', 'Something went wrong:'|i18n( 'extension/expai/panel' ),
        'accepted', 'Accepted and published.'|i18n( 'extension/expai/translation_review' ),
        'held', 'Accepted. A workflow holds the new version; it is published when the workflow ends.'|i18n( 'extension/expai/translation_review' ),
        'accepted_draft', 'Accepted. The new version is a draft that is not published yet.'|i18n( 'extension/expai/translation_review' ),
        'rejected', 'Rejected.'|i18n( 'extension/expai/translation_review' ),
        'reject_confirm', 'Reject the draft? It is removed.'|i18n( 'extension/expai/translation_review' ),
        'working', 'Working...'|i18n( 'extension/expai/translation_review' ),
        'edits_with_parts', 'Edited blocks are only taken by "Accept and publish". Reset the edits or use that button.'|i18n( 'extension/expai/translation_review' ),
        'nothing', 'Nothing was chosen. Choose a part, or reject the draft.'|i18n( 'extension/expai/translation_review' ),
        'refused', 'Refused:'|i18n( 'extension/expai/translation_review' )
    )|expai_json}</script>
{ezscript( array( 'expai_review.js' ) )}
{/if}
</div>
