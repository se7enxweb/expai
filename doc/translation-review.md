# Translation review

A draft that the translation sync wrote ([translation-sync.md](translation-sync.md)) does not go live by itself. It
carries a review state, and an editor checks it with the source beside it, accepts it (whole or field by field) or
rejects it with a reason. Accepting publishes. The review is only for drafts the sync wrote, whichever translation
service made the text; a draft an editor saved by hand has no review state and no badge.

## States

| State | Meaning |
| --- | --- |
| For review (`review`) | the draft exists and waits for a decision |
| For review, in workflow | the reviewer accepted it, a publishing workflow holds the new version (note "waiting"); the row stays in review until the workflow publishes it |
| Accepted (`accepted`) | the translation was published after review |
| Rejected (`rejected`) | a reviewer rejected the draft, or it vanished without a decision (reason `removed`), or the workflow sent it back (reason `not published`) |

A decision is final: a row that is accepted or rejected does not change again. Rows stay as the record of who decided,
when and why, also after the draft is removed. Drafts the sync wrote before the review existed have no row and no
badge; nothing is filled in afterwards.

## The review view

The Translations section of the Intelligence tab shows the review state of each language and a "Review" button for a
draft that is for review. The button opens the view `expai/translation_review/<object id>/<version>`.

For every translatable field of the draft the view shows the source and the proposed translation side by side, block
by block. The source is the version the draft was made from. In a patch the blocks the patch changed are marked and
the rest is shown as unchanged context; in a full translation every block is marked. Placeholders (links, embeds,
emphasis) are shown as readable text, never as markup. If the draft's structure differs from its source, the field is
shown as one block and can only be taken or left as a whole.

If the source language was published again after the draft was made, the view says so (the version the draft was made
from and the current one) and the draft may be out of date.

A draft that a workflow already holds is shown as "For review - in workflow"; its actions are hidden, the reviewers of
the workflow decide there. Users without the rights below can read the draft but see no actions.

The view works through the server functions `expaitranslation::review` (data of the view), `accept` and `reject`
(POST, with the form token), next to `status`, `check`, `approve` and `skip`.

## Accept the whole draft

"Accept and publish" creates a new version in the reviewer's name from the draft, publishes it through the ordinary
publish operation, and removes the machine draft. The published version therefore has a new version number, not the
draft's. This is why a reviewer who did not create the draft can accept it: the kernel lets only the creator edit a
draft, and the new version belongs to the reviewer.

- A reviewer may edit the proposed text of a block before accepting; the edited text is what is published. Plain
  text and single-value fields are edited in place, rich text blocks as text with the placeholders kept. An edit that
  loses or changes a placeholder is refused (`markup`), as is one that would lose links, embeds or anchors
  (`structure`).
- Where a publishing workflow applies to the new version, it is sent into that workflow and the row becomes
  "accepted" only when the version is published. When the approver sends it back, the row becomes rejected with the
  reason `not published`.
- Only one acceptance runs at a time for a draft; a second one is refused (`state`).
- Every required field must have content (`required`).

## Accept field by field

A reviewer may take some fields or blocks and leave the others. The new version is made from the **currently
published translation**, and each part taken is written into it; what was not taken keeps the published text. The
machine draft is closed as accepted when at least one part was taken.

- Blocks are paired by position. Taking single blocks needs the same number of blocks in the draft, in its source
  and in the published translation of that field; otherwise (blocks were added or removed, the published field is
  empty, the source version is gone) the field can only be taken or left whole (`whole_fields`).
- A table cell cannot be taken alone (`cell`).
- A block that would drop links, embeds or anchors of the published text is refused (`loses`); take the whole field
  instead. Links that only point to an external address are not counted as protected.
- A language without a published translation (a new translation) accepts whole fields only.
- Edited blocks are taken only by "Accept and publish", not together with chosen parts.
- With nothing chosen the request is refused (`nothing`); reject the draft instead.

## Reject

"Reject the draft" removes the draft and records the reviewer and an optional reason (up to 255 characters). The sync
state of that translation goes back to `waiting`, so the Translations section offers the translation again, and it
shows the reason (`review_rejected`). A newer draft of the same language keeps its own state. Nothing is translated
again by itself: an editor presses "Approve" or "Translate in full" again. A draft that a workflow holds cannot be
rejected here (`in_workflow`).

## Rights

| Needs | For |
| --- | --- |
| `expai/write` | the Intelligence tab and its server functions |
| `expai/translation_review` | accepting and rejecting (no limitation; language and subtree come from the content policies) |
| `content/read` on the object | reading the draft in the view |
| `content/edit` and `content/publish` in the draft's language | accepting and rejecting; checked before anything changes, a missing right refuses the action |

No role has `expai/translation_review` after installation. A reviewer with the rights may also review a draft they
created; a four-eyes rule belongs to a workflow. See [permissions.md](permissions.md). `content/read` covers all
languages of an object, so a reviewer sees the source text.

## Command line

```
php extension/expai/bin/php/translation-sync.php -s <siteaccess> --object=<id> --languages=<codes> --accept --login=<user>
php extension/expai/bin/php/translation-sync.php -s <siteaccess> --object=<id> --languages=<codes> --reject [--reason=<text>] --login=<user>
```

`--accept` publishes and `--reject` rejects the draft the sync state names for each language of `--languages`, as the
user of `--login` (required, with the rights above). There is no block-wise decision on the command line. `--reason`
belongs to `--reject`; `--accept` and `--reject` cannot be combined with each other or with `--approve`, `--skip`,
`--status`, `--diff`, `--dry-run`, `--mode` or `--provider`. A refusal is printed with its reason and the script
exits with 2. Long options use the `--option=value` form.

## Where the state is kept

In the table `expai_translation_review`, one row per draft version and language ([database.md](database.md)). The sync
state stays in `ezsite_data` as before. The row is written when the sync writes the draft. A listener on
`content/publish` settles the row when the draft, or the version an acceptance made, is published.

## Installing and upgrading

Run `php extension/expai/bin/php/expaischema.php --install -s <siteaccess>` on each siteaccess that runs expai; it
creates the table (idempotent). Without the table the review is unavailable (`no_table`). Then give the reviewer
roles the policy `expai/translation_review` and clear the caches of each siteaccess.

## Limits

- The badge and the "Review" button are in the Translations section of the Intelligence tab.
- A row whose draft was removed without a decision becomes rejected with the reason `removed` the next time it is read.
- Scripts that remember a draft's version number lose it on acceptance: the published version is a new number, kept in
  the row as `result_version`.
