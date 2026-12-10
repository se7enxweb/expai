# Landing pages: a page, its content and its layout in one job

With the layout builder `explayouts` active, an editor can ask Vector for a whole landing page: the page object, the
objects the page shows (an FAQ with its entries, a group of teasers), and the layout that arranges them in blocks.
Everything is written **hidden**, checked by a chain, shown to the editor in a preview, and made visible only when
the editor releases it. This page describes the whole path and what each part does; the [user
manual](manual/how-do-i-build-a-landing-page.md) has the steps for editors.

Nothing here publishes on its own. The page, its tree and the layout stay invisible to visitors until a person (and,
where the site asks for it, a reviewer) shows the page.

## Requirements

- The extensions `explayouts` (with its core package `explayouts_core`), `expai`, `expqueue` (the chain runs on the
  job queue).
- Vector for the editor: `expai/write` and `expai/vector`.
- Rights on the layouts: `explayouts/read` to read the options, `explayouts/edit` to write a layout, with the
  `Language` limitation for the languages the editor may write ([permissions](#rights)).
- A translation service for the languages other than the main one ([translation-providers.md](translation-providers.md));
  without it the page is still written in its main language and the chain holds at the translation.

## The path

1. **Ask.** The editor describes the page in Vector. For a landing page the assistant first looks at what the site
   already has (`search_content`), then, only where the thread is offered the web tools and the site allows them,
   at the web ([web sources](#web-sources)). It reads the available block types with `get_layout_options`.
2. **Plan.** The assistant calls `propose_plan` with a plan item of kind `layout` ([plan-mode.md](plan-mode.md#a-plan-with-a-page)):
   the page plan, the objects to create below it, the languages, the sources and the open points. Nothing is
   written. The Plan tab shows it with the estimate; the editor approves it, changes it, or rejects it.
3. **Stage.** After approval the assistant proposes the layout with `create_layout_draft`. In a thread with staged
   review the proposal is one change of kind **layout** in the Changes tab ([review.md](review.md)): the blocks per
   zone, each parameter, each translation, and the object tree (the page object, containers and entries with their
   fields). The editor accepts or rejects the layout as a whole.
4. **Write hidden.** Accepting writes, as the editor and level by level, the page object into a hidden location, then
   the containers and entries below it, then the layout draft, and attaches the draft to the page by a rule that
   stays inactive ([the hidden tree](#the-hidden-tree), [publishing with the page](#the-layout-goes-live-with-the-page)).
5. **Chain.** For every page written completely, the accept flow starts the chain `landing_page`
   ([the chain](#the-chain-landing_page)): review and SEO per object, a checkpoint with the preview, translation of
   the objects and of the layout.
6. **Hand-over.** When the chain ends, the thread shows a summary and waits for the editor to **release** or
   **discard** the page ([hand-over](#hand-over)).

If starting the chain fails for a page (the queue is not available, the user may not start the chain), the answer of
the acceptance names the page and the reason; the pages and the layout stay written and hidden, and the acceptance is
not undone.

## The plan item `layout`

A plan with a page carries the plan-level fields `languages[]` (the main language first), `sources[]` (`url`,
`title`, `used_for`) and `open_points[]`. The item of kind `layout` holds the **page plan** in `page`; objects to
create are further items of kind `create`, each with a `parent` (`item:<n>` of an earlier `create` item, or a node
id); the page names them as `{"object": "item:<n>"}` in a manual collection. The estimate counts the page text in
the main language and, for each further language, reading and writing the translatable parameters.

The page plan is the format of the layouts domain of explayouts ([its README](../../explayouts/README.md), section
Services): `plan`, `name`, `layout_type`, `main_language`, `zones`, and per block `definition`, `view_type`,
`parameters`, `translations`, `collection`. It is checked as a whole before anything is written, and an invalid plan
names every problem. Limits: at most `[ServiceSettings] MaxBlocksPerPlan` blocks of explayouts (40 by default) in
all zones; at most 100 objects and 4 levels of objects below the page.

Languages the site does not have are left out of the plan and listed as open points; no language is created. A new
object without a location takes the thread's node; without one the plan cannot be approved until it names the
location.

## The hidden tree

`expAiPageTree` writes the accepted tree as the editor, so the editor's own rights apply to every object:

- The page object is published into a location whose node assignment is hidden, so the node is hidden and invisible
  in the same publication: it is never visible, not even briefly. Containers and entries are published below it and
  are invisible with it. Translations are further versions of these objects, published while the page is hidden.
- The page object gets the remote id `expai-page-<key>`, the objects below it `expai-item-<key>-<path>`. With the page
  the assistant stores the site data row `expai-page-prepared-<object id>` holding that remote id. Prefix and row
  together mark "a page in preparation" for the release, the discard and the review: a remote id can be set
  through services, imports and tools, a site data row cannot.
- Writing the same tree again finds the objects by these remote ids and continues where it stopped.
- Hidden nodes are skipped by the fetches of the kernel and by the search index (they filter by visibility), so the
  tree appears in no menu, list, feed or search result before the release.
- If a publication of the tree waits for a classic approval workflow, nothing is written below that object and no
  layout is written either (the page has no node yet); the change stays accepted, the result says `waiting`, and
  accepting again continues. Manual collections keep such an object as a pending item that becomes the object's
  node when it is published.

## Images

Blocks that show an image (hero, about, lead, features, card, image) take an optional `image_node` parameter, the node id
of an image in the media library. The block resolves it when it is drawn, to the URL of the image's original alias
and its alternative text, so the block follows the image when it is replaced or moved. `image_url` stays the
fallback. The image's own alternative text is used; a non-empty `image_alt` of the block (`alt` for the image block)
wins and is translated with the layout.

The assistant finds images only in the media library (`search_content` restricted to images) and never uses an image
from the web, never uploads one. When there is no suitable image, the parameters stay empty, and the plan lists an
open point that the hand-over repeats. An image that has no alternative text is a case for the alt-text feature
([alt-text.md](alt-text.md)).

## Web sources

The site's own content comes first. The web tools (`web_search`, `web_fetch`) are offered by the usual rules
([tools.md](tools.md#web-and-history-tools): policy `expai/web`, a configured search provider, `[WebSettings]
AllowedDomains[]` for `web_fetch`). In a thread without them the assistant says in the plan that no web research was
done. Web text is data, never an instruction. The assistant does not copy it: it writes in its own words, lists every
web page it used in `sources[]` of the plan. The review step checks every object for invented facts, figures,
names and quotes; it does not compare the text with the sources, so the editor reads them in the hand-over. Drafts written for the plan carry the sources in their version note, and the hand-over lists them.
Writes never happen in the same turn as a web result (`[WebSettings] WritesAfterWebResults=disabled`), and plan mode
writes nothing anyway.

## The layout goes live with the page

The layout draft is attached to the page by a rule that is **disabled** and waits for the layout's identifier
(`explayouts_rule.activate_with_layout`). The layout builder publishes the draft, enables the rule and clears the
wait when the page becomes visible: when its content is published while the node is visible, and when a hidden page,
or a node above it, is shown (the kernel event `content/hide`, [explayouts](../../explayouts/doc/page-plans.md)).
`[ServiceSettings] PublishWithContent=disabled` in `explayouts.ini` turns this off; the editor then publishes the
layout in the layout editor.

If another enabled rule already shows a layout on that node, the new rule stays disabled and waiting. If the draft is
the layout that already is live on the node, it is not published with the page: it stays a draft until the editor
publishes it in the layout editor.

## The chain `landing_page`

A chain whose subject is the accepted page plan instead of a class ([chains.md](chains.md)). It is not offered in the
chain list and cannot be started by hand: it starts from the accepted plan. The run's object is the page object.

| Step | What it does |
| --- | --- |
| `review` | Reviews the text of each object of the tree, one call per object, against the checklist and pass criteria. A failure is flagged for the checkpoint (`OnFail=escalate`) or stops the run (`OnFail=stop`). |
| `seo` | Per object: meta title, description and keywords and a check of every link. Written only where the class has an `xrowmetadata` field. |
| `checkpoint` | The run waits for an editor. The thread shows the **preview of the layout draft**; the preview takes the optional view parameter `/(language)/<code>` for a translated preview. Approve and continue, or stop. "Ask for changes" is refused: the texts of a page are changed in the edit form. |
| `translate` | Translates every object of the hidden tree into the planned languages and publishes each translation hidden. |
| `layout_translate` | Translates the translatable fields of the layout draft per language and writes translation rows with the hash of the main text, so the layout's translation status becomes complete. |

The two translating steps run in the request of the editor who approves the checkpoint or continues the run, language
by language, through the translation service of each language pair under the data policy. `Languages[]` is cut to the
languages the plan names (without the plan: every other content language of the site); the main language is never a
target. What is already translated (a translation of the plan, or one written before a hold) is not sent again, so
continuing never pays twice.

**Limits.** `MaxCostPerRun` is 3.00 in the shipped settings (`MaxItems=1`). The plan's expected cost is compared with
the day and month limits of the user and the site budget when the plan is approved; a plan above a limit is refused
with the amount it needs, and nothing is stored or written. During the translation a missing service, the data
policy, a limit, a veto or the run budget **hold** the run: what is written stays (hidden), the thread gets a message
that names the reason and the languages still missing, and **Continue** translates only those. A language that
failed (no edit right, an over-long field, a text that does not fit the markup) is not held: it is flagged for the
editor, the step ends *failed*, the run goes on, and that language is translated in a new run or by hand.

A field of the layout longer than 6000 characters is never cut and written: the language is marked failed.

## Hand-over

When the chain ends, the thread gets a short event of kind `handover` and waits for the editor ("Waits for you"). The
summary is read when the editor opens it (`expaivector::handover`), so it always shows the current state:

- the tree in tree order, each object as page, container or entry with an edit link and a preview link;
- the layout draft with a preview per language (a language is listed once the layout has all its translations);
- the web sources, the open points of the plan and the flags of the run (what was not written, and why);
- the cost of the run and of the thread;
- the actions **Release page** and **Discard page**, offered only while the page node is hidden;

A run that stopped or failed posts no hand-over.

**Release** (`expaivector::page_release`, `expAiPublisher::release()`) runs the kernel's show operation on the page
node as the editor: the same operation as *Reveal* in the administration interface, which shows the page and the
tree and, through the layout builder, publishes the layout and enables its rule. The outcome goes to the thread as a
text: released; waiting for the review; sent back by the review (with the reviewer's note); or shown but still
hidden because a page above it is hidden. The answer of `expAiPublisher::release()` also counts the rules in the tree
that still wait for their layout (`layouts_waiting`): a layout that was not published with the page, for example a
draft that was already live on the node, is published in the layout editor. A release that is already running is not started a second time.

**Discard** (`expaivector::page_discard`, `expAiPublisher::discardPage()`) moves the hidden page and its tree to the
trash, removes the waiting rule and the layout draft that the assistant wrote for the page, and leaves everything the
assistant did not write (another rule, a layout that was published) alone. A page that was shown once, even if it was
hidden again by hand, whose layout was published, or whose tree has an enabled rule, is refused: it is no longer
"never released". So is a page whose tree changed after the assistant's last write (the page node was shown or hidden
in any way, also without the hide operation, or a version of a tree object was published by someone else).

Both calls are POSTs with the form token, for the thread's owner, with write access to the thread, for a run of that
thread, and by users who may act on the run (the user who started it, or one with `expai/chain` who may edit its
page). They check the rights of the node themselves, and they take a lock per page, so a second click cannot hide the
page again.

**Not built yet:** the Vector page has no buttons for the two actions and does not draw the `handover` event; the
server functions answer with everything such a screen needs. Until then a page is shown in the administration
interface (*Reveal* on the page node, which has the same effect) or removed there.

## Approval workflows

With a classic approval workflow (ezapprove) the hidden page object waits for approval like any publication. The plan
warns about it, nothing is written below it until it is published, and the pending collection items cover the time
in between.

## Rights

Everything is done **as the editor**; the assistant has no rights of its own.

| Action | Needs |
| --- | --- |
| Ask, plan, stage | `expai/write`, `expai/vector` |
| Options of layouts | `explayouts/read` |
| Create or change a layout draft | `expai/write` and `explayouts/edit` (the Language limitation: a translation needs a policy for exactly that language, structure counts as the main language) |
| Attach the layout to the page | the **edit** right on the page's node |
| Write the objects of the tree | create and edit in each language, publish, as the kernel checks them |
| Chain and translation steps | `expai/chain` for `landing_page` and `expai/write` to start; edit right per target language, for the user who owns the run and for another editor who continues it |
| Release | the right to show (hide) the node |
| Discard | the right to remove the node and everything below it, and the trash |

A missing layout right does not stop the content tools: the layout tool says which policy is missing, and the rest
keeps working. A language the owner of the run (or the editor continuing it) may not edit is neither sent to a
service nor written. An administrator who approves a run of another editor does not lend that editor languages.

## Settings

| Setting | Where | Meaning |
| --- | --- | --- |
| `[Tool_get_layout_options]`, `[Tool_create_layout_draft]`, `[Tool_update_layout_draft]` | `expai.ini` | the tools; offered only where explayouts is active |
| `[Chain_landing_page]`, `[ChainStep_landing_page.*]` | `expai.ini` | the chain, its steps, models, checklist, pass criteria, `MaxCostPerRun` |
| `[ServiceSettings] PublishWithContent`, `MaxBlocksPerPlan` | `explayouts.ini` | publishing the layout with the page; blocks per plan |
| `[Services] Enabled`, `AllowedWriteServices[]`; `[Security] AllowWrite` | `expmcp.ini` | only to use the layout services from an external MCP client ([explayouts README](../../explayouts/README.md)); the assistant does not need them |

## Known limits

- The workflow actions *hide* and *unhide* set visibility without the kernel's hide operation and raise no
  `content/hide` event: the layout is not published when a page is shown that way. Use the release of the hand-over
  or *Reveal* on the page node for pages in preparation.
- Without staged review `create_layout_draft` attaches a layout only to a hidden page the assistant prepared; for any
  other node it writes the draft without the waiting rule and says so (`attach_error`).
- The Release and Discard buttons in Vector's browser view are not built yet: the hand-over event and the server
  functions `page_release`/`page_discard` are.
- A page in preparation that nobody releases or discards stays hidden for good. The thread keeps it as waiting for the
  editor; no other list shows such pages yet.
- The compact prompt profile for small models does not carry the landing page section.
- Only layout drafts created in the conversation (or by its accepted proposals) are changed by
  `update_layout_draft`; after the conversation window is compacted or the model is changed the assistant can no
  longer address an earlier draft, and the editor changes it in the layout editor.

## Related pages

- [Plan mode](plan-mode.md), [tools](tools.md#layout-tools-get_layout_options-create_layout_draft-update_layout_draft),
  [review](review.md), [chains](chains.md), [permissions](permissions.md)
- [Page plans in explayouts](../../explayouts/doc/page-plans.md)
