{* The mark of a field written by AI, added through content.ini [EditSettings] AttributeTemplates[]. Independent of the
   bar of field actions (expai_attribute.tpl): drawn for every editor, without expai/write and with the master switch
   off. Plain markup with data-* attributes; the script that sends "Checked" attaches to them. *}
{if and( is_set( $edit_version ), is_set( $attribute ), is_set( $object ), is_set( $edit_language ) )}
{def $exp_ai_states = fetch( 'expai', 'field_states', hash( 'object_id', $object.id, 'version', $edit_version, 'language', $edit_language ) )}
{if and( is_array( $exp_ai_states ), is_set( $exp_ai_states[$attribute.contentclassattribute_id] ) )}
{if eq( $exp_ai_states[$attribute.contentclassattribute_id], 'ai' )}
{ezscript_require( array( 'expai_provenance.js' ) )}
<div class="exp-ai-provenance" data-exp-ai-provenance="{$attribute.contentclassattribute_id}" data-exp-ai-object="{$object.id}" data-exp-ai-version="{$edit_version}" data-exp-ai-language="{$edit_language|wash}" data-exp-ai-done="{'Marked as checked'|i18n( 'extension/expai/provenance' )|wash}" data-exp-ai-error="{'Could not mark the field as checked. Please try again.'|i18n( 'extension/expai/provenance' )|wash}"><span class="exp-ai-provenance-badge" title="{'Written by AI. Please check this field.'|i18n( 'extension/expai/provenance' )|wash}">{'AI — check'|i18n( 'extension/expai/provenance' )|wash}</span> <button type="button" class="exp-ai-provenance-checked" data-action="checked">{'Checked'|i18n( 'extension/expai/provenance' )|wash}</button></div>
{/if}
{/if}
{undef $exp_ai_states}
{/if}
