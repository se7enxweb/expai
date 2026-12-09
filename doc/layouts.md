# Describe the page: the prompt panel of the layout editor

The layout editor of Exponential Layouts (`/explayouts_ui_api/app`) can get a panel where an editor describes a page
in plain words, for example *"a landing page with a hero, three features and a contact form"*. Exponential
Intelligence proposes the blocks, the layout spec service of Exponential Layouts checks the proposal, the panel shows
what would change in the layout's draft, and **Apply as draft** writes it there. The editor then reviews the draft and
publishes it as always.

The panel is optional. The layout editor, the layout spec service and its console commands (`exp:layouts:*`) work the
same without Exponential Intelligence and without any AI provider. With expai switched off or without a provider,
the editor page loads nothing of expai at all.

## How it is used

1. Open a layout in the layout editor. A button **Describe the page** appears at the bottom right.
2. Write what the page should hold and choose **Create proposal**. Mention what matters: sections, their order,
   headings, calls to action, the tone. Texts come in the language of your description.
3. The panel lists the changes, zone by zone: blocks added (+), removed (−), changed (~, with the fields that differ)
   and kept (=), with a note of the model and the checks' notes (for example rich text that was cleaned).
4. **Apply as draft** writes the proposal to the layout's draft (made from the published layout when there is none).
   The editor reloads the layout; review it, change what you like, and publish as usual. **Discard** forgets the
   proposal.

Nothing is published by the panel. Zones the proposal does not list keep their blocks; zones linked to a shared
layout stay linked unless you ask otherwise. An apply can be undone like every change of the layout spec service
(`./console exp:layouts:revert <layout> undo`).

## What is checked

Every proposal goes through the layout spec service of explayouts_core (`expLayoutsCoreSpecService`, channel
`expai`), first as a dry run, then once more when it is applied:

- only the block types, view types, placeholders and parameters of the installation, for the layout's group;
- plain text without markup in text parameters, rich text cleaned through the allowlist, raw HTML refused,
  `javascript:` and other unsafe links refused, node and object references that exist and that you may read;
- the limits of `[SpecSettings]` (size, blocks, depth, collection items);
- the layout itself never changes through the panel: its identifier, name, type and shared flag are not taken from
  the model;
- **drafts only**, in one transaction, with history and audit (`data.explayouts_core.spec.change`, channel `expai`);
- the fingerprint of the layout the proposal was made for: when someone changed the draft in the meantime, Apply is
  refused and the panel asks for a new proposal.

A proposal with errors goes back to the model once with the errors (`RepairAttempts`). One that still fails is
refused; the panel lists the problems and nothing is written. **Apply as draft** writes only the proposal the panel
showed, kept in your session for an hour; the browser cannot send a spec of its own.

## Permissions

| Needed | For |
|---|---|
| `expai/layouts` | the panel and its two functions (`expailayouts::generate`, `expailayouts::apply`) |
| `explayouts_ui_api/edit` | changing layouts, as in the editor (checked by expai and again by the layout spec service) |
| `ezjscore/call` | the function list `expai` (or unlimited) |

`expai/layouts` does not need `expai/write`. The Administrator role has every policy. The panel is not on the page for
a user who lacks one of these.

## Requirements

- explayouts_core with the layout spec service and its history table (`./console exp:upgrade --apply`); the panel
  uses the diff of explayouts_core 1.0.16 or later and works without it (lines only).
- explayouts_ui_api 1.3.45 or later (the editor's add-ons, `[App] AddOns[]`). An older editor ignores the setting.
- Exponential Intelligence switched on (`[AISettings] Enabled`) for the siteaccess of the editor, and a provider
  that can be called. Any provider of expai works: Anthropic, OpenAI-compatible services, local models; models with
  structured output give the most reliable proposals.

## Settings

`expai.ini`, `[LayoutSettings]` (override in `settings/override/expai.ini.append.php`):

| Setting | Default | Meaning |
|---|---|---|
| `Enabled` | `true` | the panel; `false` hides it everywhere |
| `MaxPromptLength` | `2000` | the longest description, in characters |
| `MaxTokens` | `8000` | the output budget of one answer |
| `RepairAttempts` | `1` | how often a proposal with errors goes back to the model (0-3) |
| `RateLimitRequests` | `20` | model requests of the panel per user in `RateLimitWindow`; `0` switches the limit off |
| `RateLimitWindow` | `600` | seconds |
| `LogPrompts` | `enabled` | keeps the description, the outcome and the proposed spec with the request's row of the usage log |
| `MaxCatalogBytes` | `60000` | the longest list of block types sent to the model (shortened to the content parameters, then to names) |
| `MaxCurrentBytes` | `40000` | the longest current layout sent to the model |
| `ExtraInstructions` | empty | house rules added to the model's instructions, one line |

The add-on itself is registered in expai's `settings/explayouts_ui_api.ini.append.php` (`[App] AddOns[]=expAiLayoutsPanel`).

The limits of `[Limits]` (tokens and cost per user, per site, per provider), the budgets, the master switch, the veto,
the data policy (its rules for content without a section or class) and the model fallback apply to the panel's
requests as to every other request.

## What is logged

Every model request is a row of the usage log (`expai/log`, action `layouts:generate`) with tokens, cost, model and
latency, and an audit event (`system.expai.request`). With `LogPrompts=enabled` the row also keeps, in its
`request_debug` field, a JSON record: the layout identifier, your description, the outcome (`valid`, `invalid`,
`refused`), the error codes, the proposed spec and, after Apply, the revision and history id of the draft change.
It never holds a key, a password or the instructions sent to the model. Every applied change is in the history of the
layout spec service (`./console exp:layouts:history <layout>`) with your user and the channel `expai`.

## Troubleshooting

| You see | Why |
|---|---|
| No **Describe the page** button | one of the requirements above is missing: expai off or without a provider, `[LayoutSettings] Enabled=false`, a policy missing, explayouts_ui_api older than 1.3.45, or the layout spec service not installed. The debug log names an add-on that failed. |
| "You have asked for many layout proposals in a short time." | the rate limit; wait the minutes named |
| "The layout was changed in the meantime." | the draft changed after the proposal was made; create the proposal again |
| "The proposal ... did not pass the checks" with a list | the model kept proposing something the layout does not allow; rephrase (name the blocks you want), or use a model with structured output |
| "Layouts of this kind cannot be changed from a description." | the layout's group is not in `[SpecSettings] AllowedGroups[]` of explayouts_core (site and mail by default) |

## For developers

| Class | Role |
|---|---|
| `expAiLayoutsPanel` | the add-on of the editor page (`editorAddOn()`), the availability checks |
| `expAiLayoutsServerFunctions` | `expailayouts::generate` and `expailayouts::apply` (ezjscore, POST, form token) |
| `expAiLayoutsGenerator` | the request, reading the answer, the dry run, the repair, the outcome record |
| `expAiLayoutsProposals` | the proposals of the session |
| `expAiLayoutsRateLimit` | the rate limit per user |
| `design/standard/javascript/expai_layouts.js`, `design/standard/stylesheets/expai_layouts.css` | the panel (no jQuery, no inline code; the editor's `--exled-*` tokens) |

The model answers `{"spec": "<the spec as JSON text>", "note": "..."}`; the spec format is that of explayouts_core
(`doc/SPEC.md` there). Tests: `tests/phpunit/unit/layouts/expAiLayoutsTest.php` (the model and the service are
stand-ins; the real validator and diff of explayouts_core, `EXPAI_TEST_EXPLAYOUTS_CORE=<checkout>`).

---

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. Licensed under the GNU General Public
License v2.0 (or any later version).
