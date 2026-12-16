{* The review state of a machine translation draft in a row of the version list (content.ini [HistorySettings]
   VersionRowTemplates[], content/history.tpl of admin4). Input: $row, $object, $versions (the versions of the page,
   looked up at once). A draft for review that a workflow holds says so: its workflow's reviewers decide there. *}
{if and( is_set( $row ), is_set( $object ), is_set( $versions ) )}
{def $exp_ai_reviews = fetch( 'expai', 'version_reviews', hash( 'object_id', $object.id, 'versions', $versions ) )}
{if is_set( $exp_ai_reviews[$row.version] )}
{switch match=$exp_ai_reviews[$row.version]}
{case match='review'}{if eq( $row.status_name, 'pending' )}<li class="a4-badge is-warn exp-ai-review-badge">{'For review - in workflow'|i18n( 'extension/expai/translation' )|wash}</li>{else}<li class="a4-badge is-warn exp-ai-review-badge">{'For review'|i18n( 'extension/expai/translation' )|wash}</li>{/if}{/case}
{case match='accepted'}<li class="a4-badge is-ok exp-ai-review-badge">{'Accepted'|i18n( 'extension/expai/translation' )|wash}</li>{/case}
{case match='rejected'}<li class="a4-badge is-bad exp-ai-review-badge">{'Rejected'|i18n( 'extension/expai/translation' )|wash}</li>{/case}
{case}{/case}
{/switch}
{/if}
{undef $exp_ai_reviews}
{/if}
