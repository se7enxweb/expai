<?php /* #?ini charset="utf-8"?

[ApiOperationSettings]
# The feature set ai of the Exponential API contract (doc/ai-api.md): the models a requester may use, the own usage,
# the state and budget, on /api/content/v1/ai/... and as GraphQL fields ai*. Off until a siteaccess switches it on with
# EnabledSetList[]=ai. Only on a kernel with the operation catalogue; elsewhere this setting is not read.
ProviderList[]=expAiApiOperations
# The feature set translation (doc/translation-api.md): the machine translation of a page's translations into drafts by
# the translation sync, with its status and skip, on /api/content/v1/translation/... and as GraphQL fields translation*.
# Off until a siteaccess switches it on with EnabledSetList[]=translation.
ProviderList[]=expAiTranslationApiOperations

*/ ?>
