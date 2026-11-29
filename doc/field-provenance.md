# Field provenance

Which fields of a version the assistant wrote, and whether a person has since changed or checked them. The class is
`expAiFieldProvenance` (`classes/provenance/expaifieldprovenance.php`).

## What is recorded

Table `expai_field_provenance`, one row per content object, version, language and class attribute (unique index
`expai_field_provenance_field` on `contentobject_id`, `language_code`, `contentclassattribute_id`, `version`; index
`expai_field_provenance_log` on `draft_log_id`).

| Column | Meaning |
| --- | --- |
| `id` | primary key |
| `draft_log_id` | the `expai_draft_log` row of the version, 0 when there is none |
| `contentobject_id`, `version`, `language_code`, `contentclassattribute_id` | the field |
| `state` | stored state: `proposed`, `ai` or `checked` |
| `proposed_hash` | sha1 of the plain text of a suggestion (state `proposed`) |
| `value_hash` | fingerprint of the stored value (states `ai`, `checked`) |
| `source` | as in `expai_draft_log` |
| `user_id` | the user who wrote or checked |
| `created`, `modified` | timestamps |

The table is part of `expAiSchema`; `php extension/expai/bin/php/expaischema.php --install -s <admin siteaccess>`
creates it on an existing installation. Without the table `states()` returns no marks and writes one warning per
request. The cronjob `expai_prune` deletes the rows of removed content objects (`expAiFieldProvenance::pruneRemovedObjects()`) and reports their count.

## The four states

The mark of a field is evaluated when it is shown (`states()`), not maintained on every edit. It is one of:

- `ai`: the assistant wrote the value and it is unchanged since.
- `checked`: a person confirmed the text and it is unchanged since.
- `human`: no row applies, or the value differs from the recorded one: a person wrote or changed it.
- `empty`: no row applies and the attribute has no content.

`proposed` is only a stored state: a suggestion shown in the edit form that is not known to be stored yet.

## Fingerprints and plainHash

- `fingerprint()` of a stored attribute is `sha1( data type string . "\n" . toString() )`. `ai` and `checked` rows
  keep it in `value_hash`; if it differs from the current fingerprint the field is `human`.
- `plainHash()` is the sha1 of the plain text: tags stripped, entities decoded, whitespace collapsed, trimmed. A
  `proposed` row is compared by this hash, because the editor's rich text conversion changes the markup of a
  suggestion. Equal: the row becomes `ai` with the fingerprint written back once. Not equal (not taken, or changed):
  the row is deleted. A proposal counts only in the version it was made for. A suggestion made for a field that
  already has an `ai` or `checked` row does not replace it: the row keeps its state and only gets the
  `proposed_hash`. The row may sit in an older version: it is carried into the version of the suggestion. Taken (equal hash) the field
  becomes `ai` with the new fingerprint (also a `checked` one: the confirmed text was replaced); not taken, the old
  mark stays.

## Version carry-over

For each field the row that counts is the one with the highest `version` not above the asked version; rows of a
removed version whose number the kernel reused are ignored (as in `expAiDraftLog::belongsToVersion()`). A new
version holds the same value, so the older row still matches and the mark follows without a hook.

## Where the mark is shown

- **Edit form:** `content/edit/expai_provenance.tpl`, registered in content.ini `[EditSettings] AttributeTemplates[]`.
  Badge and "Checked" button for everyone who edits.
- **Full view (admin4):** `content/view/expai_provenance.tpl`, registered in content.ini
  `[AdminPreviewSettings] AttributeTemplates[]`, the hook of `design/admin4/templates/node/view/admin_preview.tpl`.
  The badge is shown to everyone who sees the page, the "Checked" button only with `$node.can_edit`.
  A class-specific `admin_preview` override has to include the templates of that list itself, or the mark is
  missing in that class's full view.

## View cache

The admin4 full view (`node/view/admin_preview.tpl`, included by `preview.tpl`) is part of the `full` view of the
node. `site.ini [ContentSettings]` lists `full` in `CachedViewModes[]`, and nothing in the admin siteaccesses turns
`ViewCaching` off, so where it is `enabled` (the production settings) that page is view-cached, keyed by the role
list and not by the user. The mark in that page is therefore as current as the cache: publishing clears it (the
kernel clears the view cache of the object), and so does "Checked" (`field_checked` calls
`eZContentCacheManager::clearObjectViewCacheIfNeeded()`). The edit form is never view-cached.

## Fill respects the marks

`expAiEditForm::fill()` reads `states()` of the draft before it asks. Fields in `human` or `checked` are left out of
the list of fields given to the model and returned as `kept` (identifier, field name); `expai.js` shows them in the
fill note ("Left alone (written or checked by a person): …").


What is not restricted, on purpose: a field action (`fieldAction()`) is aimed at one field by the person, and a field
a person names in an instruction to `update_draft` or a chain is their decision (not in fill, which always skips
protected fields); server-side writers (`update_draft`, chains, Vector, translation
sync) write a new draft that the person reviews before publishing. Every field they write carries the mark. A later
change that wants chains to respect protection adds the check in `writeFields()` behind an option.

## Known limits

- A person who retypes exactly the assistant's text keeps the `ai` mark; the mark follows the value, not the author.
- The fingerprint relies on a stable `toString()`. Only the datatypes of `[ToolSettings] WritableDatatypes[]` are
  written by expai. No datatype among them is known to be affected (the database test stores each twice and gets the
  same fingerprint). Should one change its `toString()` across a store without a change, it would show `human`,
  never a wrong `ai`.
- Rows of discarded drafts remain; they are small (one per field) and ignored by the
  version rule above.
- Writes outside the edit form are seen only through the stored value, not as events.
