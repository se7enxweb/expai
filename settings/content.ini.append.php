<?php /* #?ini charset="utf-8"?

# The Exponential Intelligence area and the field actions of the content edit form (the same hook as ezautosave).
[EditSettings]
AdditionalTemplates[]=content/edit/expai.tpl
# The bar of field actions in every field's block, drawn with the page so the form does not move when expai.js
# starts (Exponential 6.0.15 and later; an older kernel ignores it and expai.js draws the bars as before)
AttributeTemplates[]=content/edit/expai_attribute.tpl
# The mark of a field written by AI, for every editor (independent of the bar above and of the master switch)
AttributeTemplates[]=content/edit/expai_provenance.tpl

# The same mark in the full view of the admin4 design (the hook of node/view/admin_preview.tpl)
[AdminPreviewSettings]
AttributeTemplates[]=content/view/expai_provenance.tpl

# The review state of a machine translation draft in the version list of the admin4 design ("For review", "Accepted",
# "Rejected"; the hook of content/history.tpl, an older kernel ignores it)
[HistorySettings]
VersionRowTemplates[]=content/history/expai_review_badge.tpl

*/ ?>
