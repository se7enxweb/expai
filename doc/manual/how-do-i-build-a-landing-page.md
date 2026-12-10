# How do I build a landing page with Vector?

Vector can write a whole landing page for you: the page, the objects it shows (an FAQ with its entries, teasers) and
the layout that arranges them in blocks, in several languages. Everything is written **hidden**. Nobody sees it until
the page is shown, and you decide when.

## Who can do this

Users whose role has `expai/write` and `expai/vector`, `explayouts/edit` (with a `Language` limitation: only the
languages you may write), the right to create the classes under the page's location, and `expai/chain` for the chain
**Landing page** (it checks, adds meta data and translates). The site needs the job queue running and the layout
builder (Exponential Layouts) active. For the translations the site needs a translation service.

## Steps

1. Open **Dashboard** > **EI: Vector**, start a **New thread** and set the scope to the place where the page goes.
2. Describe the page: the topic, the audience, the languages, and what the page should contain. The assistant looks
   at your site first. It uses the web only if your thread is offered the web tools, and it never copies web text or
   takes images from the web.
3. Read the plan in the **Plan** tab: the page, the objects below it, the languages, the web pages it used
   (**Sources**) and what you still have to decide (**Open points**), with the cost estimate. Approve it, or ask for
   changes.
4. Read the layout in the **Changes** tab: blocks by zone, every text, every translation, and the objects of the
   page with their fields. Accept it, or reject it. The page is accepted or rejected as a whole.
5. After you accept, the page and its objects are written hidden, and the chain **Landing page** starts. It checks
   every text, prepares the meta data, and stops at a **checkpoint** with the preview of the layout. Open the preview,
   read the page, and choose **Approve and continue**. Texts are changed in the edit form: **Ask for changes** is not
   possible for a page.
6. The chain then translates the objects and the layout into the planned languages. Preview a translation by adding
   `/(language)/<code>` to the preview address.
7. When the chain has ended, the thread tells you the page is ready and shows the **hand-over**: the objects with
   edit and preview links, the layout previews, the web sources, the open points, what was not written, and the cost.
8. Release the page: **Reveal** the page in **Content structure** (the same as the **Release page** action of the
   hand-over). The page, its objects and its layout become visible together. If your site has a review for it, the
   page waits until a reviewer accepts. To throw the page away, remove it in the content structure; it goes to the
   trash with everything below it.

## What can go wrong

- **The plan cannot be approved.** It has no location: name the page's location, or set it as the scope. Or the plan
  costs more than your limit or the site budget: the message names the amount.
- **The run is held in the translation.** There is no translation service, the data policy forbids it, or a limit or
  the run budget is reached. The thread names the reason and the languages still missing. What is written is kept and
  stays hidden; **Continue** translates only what is missing.
- **A language is flagged.** You may not edit in that language, a text is too long (over 6000 characters in a
  layout field) or does not fit the markup. That language is not written; translate it in a new run or by hand.
- **There is no image.** The assistant uses only images from your media library. Where none fits, the parameter stays
  empty and the open points say so: pick an image in the layout editor.
- **The release is waiting.** A reviewer has to accept it. If the review sends the page back, it stays hidden and the
  reviewer's note shows in the hand-over; change the page and release again.
- **A layout was not published with the page.** Another rule already shows a layout on that page, or the layout is
  the one already live: publish it in the layout editor.
- **The buttons for Release and Discard are not in the thread yet.** Use the content structure as described above.

## Related pages

- [Landing pages in detail](../layout-pages.md)
- [How do I use Vector for a bigger job?](how-do-i-use-vector.md)
- [How do I review the changes Vector proposes?](how-do-i-review-vector-changes.md)
- [How do I write with a chain?](how-do-i-write-with-a-chain.md)
- [User manual](README.md)
