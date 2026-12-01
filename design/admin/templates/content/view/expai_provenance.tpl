{* The mark of a field written by AI in the full view of the admin design, added through content.ini
   [AdminPreviewSettings] AttributeTemplates[] (node/view/admin_preview.tpl of admin4, with $attribute and $node).
   The badge is shown to everyone who sees the page; the "Checked" button only to users who can edit the node.
   Plain markup with data-* attributes; expai_provenance.js attaches to them. *}
{if and( is_set( $attribute ), is_set( $node ) )}
{def $exp_ai_states = fetch( 'expai', 'field_states', hash( 'object_id', $node.contentobject_id, 'version', $attribute.version, 'language', $attribute.language_code ) )}
{if and( is_array( $exp_ai_states ), is_set( $exp_ai_states[$attribute.contentclassattribute_id] ) )}
{if eq( $exp_ai_states[$attribute.contentclassattribute_id], 'ai' )}
{if $node.can_edit}{ezscript_require( array( 'expai_provenance.js' ) )}{/if}
<div class="exp-ai-provenance" data-exp-ai-provenance="{$attribute.contentclassattribute_id}" data-exp-ai-object="{$node.contentobject_id}" data-exp-ai-version="{$attribute.version}" data-exp-ai-language="{$attribute.language_code|wash}" data-exp-ai-done="{'Marked as checked'|i18n( 'extension/expai/provenance' )|wash}" data-exp-ai-error="{'Could not mark the field as checked. Please try again.'|i18n( 'extension/expai/provenance' )|wash}"><span class="exp-ai-provenance-badge" title="{'Written by AI. Please check this field.'|i18n( 'extension/expai/provenance' )|wash}">{'AI — check'|i18n( 'extension/expai/provenance' )|wash}</span>{if $node.can_edit} <button type="button" class="exp-ai-provenance-checked" data-action="checked">{'Checked'|i18n( 'extension/expai/provenance' )|wash}</button>{/if}</div>
{/if}
{/if}
{undef $exp_ai_states}
{/if}
