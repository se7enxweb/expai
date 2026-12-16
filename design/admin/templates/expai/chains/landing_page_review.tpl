{* Chain "landing_page", step "review": one object of an accepted page plan (doc/chains.md). *}
Review this {$class_name} of a landing page strictly, as an experienced editor would before the page goes live. It is one part of the page (the page itself, a container or an entry); the others are reviewed on their own.

What the page is about:
{$brief}

The text of this part (JSON, field identifier: value; HTML in rich text fields):
{$document}

Check every item of this checklist and answer each one with ok true or false, using the item text as given:
{$checklist}

Give a score from 0 (unusable) to 100 (ready to go live as it is). 80 means: fine after small edits. List the concrete issues that should change, each with a severity (high: wrong, misleading, or invented facts; medium: clearly weaker than it should be; low: polish) and the field it concerns. Do not list matters of taste as issues. Summarize your verdict in one or two sentences.
