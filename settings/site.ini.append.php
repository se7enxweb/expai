<?php /* #?ini charset="utf-8"?

[RegionalSettings]
TranslationExtensions[]=expai

# The template operators expai_money, expai_tokens, expai_number, expai_help_url (autoloads/eztemplateautoload.php)
[TemplateSettings]
ExtensionAutoloadPath[]=expai

# The drafts of a package written with Exponential Intelligence (package metadata expai.ai-generated=true), from
# any install as drafts (Setup > Packages, ezpm install --as-drafts, a background install): recorded in the draft log
# (expAiPackageDraftListener, the kernel's event package/install/drafts)
[Event]
Listeners[]=package/install/drafts@expAiPackageDraftListener::installed
# Showing a page the assistant wrote hidden, in any way (the administration interface, a reviewed release), records
# that it was released, so it is not discarded as unreleased later (expAiPublisher::nodeShown, the kernel's event
# content/hide; without that event only expAiPublisher::release() records it)
Listeners[]=content/hide@expAiPublisher::nodeShown

# [Event] Listeners[] is attached to web requests only: a reviewed release is shown by the workflow cronjob part.
[RunnableSettings]
Listeners[]=content/hide@expAiPublisher::nodeShown

# A published version settles its translation review row (expAiTranslationReviewListener)
Listeners[]=content/publish@expAiTranslationReviewListener::onPublish

*/ ?>
