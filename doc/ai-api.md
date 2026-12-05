# The AI API (feature set ai)

**What this is.** On an Exponential kernel with the API contract's operation catalogue (6.0.15 and later), expai adds
the feature set `ai`: Exponential Intelligence as typed operations of the content REST API and of GraphQL, in the
OpenAPI document and the SDL, generated clients included (`@exponentialcms/api/ai`). It reads the models, the own
usage and the state, and it generates for headless editors: the field actions of the edit form and "fill from a
brief", behind the same gate, limits, budgets, model fallback, provenance marks and usage log as the edit form.
Machine translation of whole translations is the set `translation` ([translation-api.md](translation-api.md)).

| Operation | REST | GraphQL | Who | What |
|---|---|---|---|---|
| `ai.models` | `GET /api/content/v1/ai/models` | `aiModels` | `expai/model_use` (its Provider limitation filters) | alias, label, provider, ready, default, local, slow, capabilities, context and output limits, prices per million tokens |
| `ai.usage` | `GET /api/content/v1/ai/usage` | `aiUsage` | `expai/write` | the requester's own requests, tokens and estimated cost this month, per model |
| `ai.status` | `GET /api/content/v1/ai/status` | `aiStatus` | `expai/settings` | switched on, configured, default model, providers ready, the site budget (cap, spent, reserved, level, reset) |
| `ai.fieldActions` | `GET /api/content/v1/ai/field-actions` | `aiFieldActions` | `expai/write` | the field actions (write, rewrite, shorten, translate, suggest, alt_text ...): name, label, what they take (`none`, `instruction`, `optional_instruction`, `language`), the datatypes they work on |
| `ai.fieldAction` | `POST /api/content/v1/ai/drafts/{objectId}/{version}/fields/{attributeId}/action` | `aiFieldAction(...)` | `expai/write`, key scope `edit` | runs one action on a field of the requester's **own draft**; answers the proposed `value` (in the field's format), `note`, `fallback`, `usageId` |
| `ai.fill` | `POST /api/content/v1/ai/drafts/{objectId}/{version}/fill` | `aiFill(...)` | `expai/write`, key scope `edit` | proposed values for the writable fields of the own draft from a `brief`; fields a person wrote or confirmed are `kept` |

All six are internal: never shown to a public request (anonymous or a public read key).

**Generation proposes, it never writes.** `ai.fieldAction` and `ai.fill` answer proposals; the client writes the value
into the draft (the content API, or the editorial set's draft) as the edit form does. They work only on a draft the
requester created and may edit (else 404 `draft_not_found`), and only on fields the API may show: a field of
`graphql.ini [GraphQLSettings] HiddenFieldList[]` or of a hidden datatype is answered 404 `field_not_found` and left
out of `ai.fill` and of the context sent with a field action. The proposal is remembered for the provenance mark: a
value the editor keeps becomes "written by AI". The usage log row is `usageId`.

**Off by default.** expai registers the provider; a siteaccess switches the set on:

```ini
# settings/override/rest.ini.append.php
[ApiOperationSettings]
EnabledSetList[]=ai
```

## Examples

```bash
curl -s -H 'Authorization: Bearer expk_...' https://www.example.com/api/content/v1/ai/usage
```

```json
{"from":"2026-12-01T00:00:00+00:00","to":"2027-01-01T00:00:00+00:00","currency":"USD","requests":2,
 "inputTokens":2000,"outputTokens":400,"cost":0.008,
 "models":[{"model":"claude-sonnet-5-5","requests":2,"inputTokens":2000,"outputTokens":400,"cost":0.008}]}
```

```graphql
{ aiModels { enabled items { alias label ready default local prices { currency inputPerMTok outputPerMTok } } } }
```

```bash
# a draft of your own (editorial set), then one field action on its field 4630
curl -s -X POST -H 'Authorization: Bearer expk_...' -H 'Content-Type: application/json' \
     -d '{"action":"shorten","value":"This lamp gives a warm and pleasant light ...","context":{"title":"Lamp"}}' \
     https://www.example.com/api/content/v1/ai/drafts/331/2/fields/4630/action
```

```json
{"value":"A warm light for the whole room.","note":"","action":"shorten","datatype":"eztext","fallback":null,"usageId":5}
```

## What is never answered

A provider's key, address or settings, a model's settings, prompts and answers of the usage log. A model's `prices`
are the model's own or those of the `[Pricing]` table; a model without known prices answers `null` (never the
fallback guess). A usage `cost` is `null` when a model used has no prices.

## Errors

| HTTP | `code` | When |
|---|---|---|
| 401 / 403 | `unauthorized` / `forbidden` | without the policy of the operation |
| 404 | `not_found` | the set is off, or the kernel has no operation catalogue |
| 404 | `draft_not_found` / `field_not_found` | not a draft of the requester's that they may edit; a field the API may not show or that is not in the draft |
| 409 | `ai_switched_off` | the master switch is off for the siteaccess |
| 409 | `ai_refused` | refused by the edit form's rules (unknown action, a datatype the action does not take, data policy, limits, budget, the provider's error); `usageId` when a request was sent |
| 503 | `ai_not_configured` | no model or key |

## Tests

`php extension/expai/tests/expaiapioperations_test.php` (without the kernel): descriptors and schemas, a model without
its settings, usage per model with an unknown cost staying unknown, a fallback without its labels, `ai.fill` answering
only the fields the API may show.
