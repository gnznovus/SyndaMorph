# Optional SyndaKit carousel pilot

SyndaMorph does not insert this block automatically. In a draft, select the existing Gutenberg Group for the section and use its transform menu to choose **SyndaKit Carousel with Fallback**. Select an existing public custom content type, such as the site's Rooms model, in **SyndaKit source**. The original group remains editable inside the wrapper. Preview the page to see SyndaKit's dynamic carousel.

A blank model, missing SyndaKit carousel, removed model, or empty public query keeps the original Gutenberg section on the front end. Posts and Pages are not offered as sources. The adapter does not import records, guess a post type slug, override SyndaKit cards, or modify generated artifacts automatically.

## Verification

- Offline: php tests/syndakit-carousel-test.php.
- Disposable WordPress with SyndaKit 4.6.0: save and reopen a draft, confirm the embedded fallback blocks remain editable, edit an existing room record and render the same draft again, remove the SyndaKit block registration and confirm the original section renders.
- Editor UI smoke: transform an actual Group through the block menu, choose Rooms, then save and reopen in the browser. No paid AI needed.