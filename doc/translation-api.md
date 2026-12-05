# The translation API (feature set translation)

**What this is.** On an Exponential kernel with the API contract's operation catalogue (6.0.15 and later), expai adds
the feature set `translation`: the translation sync of Exponential Intelligence ([translation-sync.md](translation-sync.md))
as typed operations of the content REST API and of GraphQL, in the OpenAPI document and the SDL, generated clients
included (`@exponentialcms/api/translation`). A headless editor or dashboard sees which translations of a page are
behind their source, asks for a machine translation into a draft, follows the job, and marks a translation as up to
date. It is what the "Translations" section of the Intelligence tab does.

| Operation | REST | GraphQL | Who | What |
|---|---|---|---|---|
| `translation.status` | `GET /api/content/v1/translation/nodes/{nodeId}` | `translationStatus(nodeId)` | `expai/write` | the source language, and per translation: state, decision, mode, change ratio, units, estimate, translation service, versions, job id and state, draft version, error, `canEdit` |
| `translation.request` | `POST /api/content/v1/translation/nodes/{nodeId}/request` | `translationRequest(nodeId, language, mode)` | `expai/translation_sync` and `expai/write`, and edit rights in that language | queues the machine translation of one language into a draft; answers the language's row with the job id |
| `translation.skip` | `POST /api/content/v1/translation/nodes/{nodeId}/skip` | `translationSkip(nodeId, language)` | as `request` | the translation counts as up to date with the current source; a queued translation is cancelled |

All three are internal: never shown to a public request (anonymous or a public read key). The writes need the API key
scope `edit`. `mode` is `decision` (default: what the sync decides), `patch` (only the changed blocks) or `full` (all
again).

**The same path as the edit form.** `translation.request` calls `expAiTranslationSync::approve()`, the code of the
tab's button: the data policy, the master switch and veto (`expAiGate`), the budgets, lanes, limits and the usage log
apply unchanged. The translation is written into a **draft** of the target language and never published. Follow the
job with the set `jobs` of expqueue (`jobs.get`) or with the events below.

**Off by default.** expai registers the provider; a siteaccess switches the set on (and the translation sync, the
master switch and a translation service must be on, see [translation-providers.md](translation-providers.md)):

```ini
# settings/override/rest.ini.append.php
[ApiOperationSettings]
EnabledSetList[]=translation
```

## Examples

```bash
curl -s -X POST -H 'Authorization: Bearer expk_...' -H 'Content-Type: application/json' \
     -d '{"language":"ger-DE","mode":"full"}' https://www.example.com/api/content/v1/translation/nodes/81/request
```

```json
{"language":"ger-DE","name":"German (Germany) (ger-DE)","state":"queued","decision":"full","mode":"full",
 "reason":"the translation does not have the structure of its base","stale":false,"changeRatio":100,"units":1,
 "estimate":"$0.00","provider":"libretranslate","providerKind":"mt","fromVersion":0,"toVersion":1,
 "jobId":"a8d7657d-99fa-4100-bd39-80119be36a0d","jobState":"ready","draftVersion":null,"error":"","canEdit":true}
```

After the job ran, `translation.status` answers `"state":"draft","draftVersion":2,"jobState":"done"`.

```graphql
{ translationStatus(nodeId: 81) { source languages { language state draftVersion jobId provider } } }
```

## Events

| Kind | When | Fields |
|---|---|---|
| `translation.requested` | a translation was queued (`translation.request`) | `language`, `source`, `mode`, `jobId`, `state` (queued or held), `draftVersion` 0 |
| `translation.ready` | the translation was written into a draft (by the job, whoever queued it: the API, the tab or the check after a publish) | the same, `state` draft, `draftVersion` |

Both are bound to the object and to `expai/write`: only who may read the object and has that policy hears them
(webhooks, GraphQL subscriptions, `events.feed`). They are journalled where the set is served.

## What is never answered

Field values, the texts sent to a translation service, prompts, keys, a service's address or settings. A status row
carries states, language codes, numbers, the service id and the job id; `reason` and `error` are cut to 300 characters.

## Errors

| HTTP | `code` | When |
|---|---|---|
| 401 / 403 | `unauthorized` / `forbidden` | without the policies, or without edit rights in the language |
| 404 | `not_found` | the node does not exist or may not be read; the set is off |
| 409 | `translation_sync_off` | `[TranslationSync] Enabled` is off |
| 409 | `translation_refused` | refused by the sync: expai switched off, no translation service for the pair, the data policy, a patch over a translation that has no structure of its base, nothing to translate |
| 422 | `unknown_language` | the language is not a translation of the object that follows the source |

## Tests

`php extension/expai/tests/expaitranslationapioperations_test.php` (without the kernel): descriptors, policies, event
kinds, and a status row answered without any text.
