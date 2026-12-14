# Optional SyndaKit carousel pilot

SyndaMorph does not insert this block automatically. In a draft, select the existing Gutenberg Group for the section and use its transform menu to choose **SyndaKit Carousel with Fallback**. Select an existing public custom content type, such as the site's Rooms model, in **SyndaKit source**. The original group remains editable inside the wrapper. Preview the page to see SyndaKit's dynamic carousel.

A blank model, missing SyndaKit carousel, removed model, or empty public query keeps the original Gutenberg section on the front end. Posts and Pages are not offered as sources. The adapter does not import records, guess a post type slug, override SyndaKit cards, or modify generated artifacts automatically.

## Verification

- Offline: php tests/syndakit-carousel-test.php.
- Disposable WordPress with SyndaKit 4.6.0: save and reopen a draft, confirm the embedded fallback blocks remain editable, edit an existing room record and render the same draft again, remove the SyndaKit block registration and confirm the original section renders.
- Editor UI smoke: transform an actual Group through the block menu, choose Rooms, then save and reopen in the browser. No paid AI needed.
## Agent matching pilot

Auto is the default. A normal admin page load caches a single populated SyndaKit model with beds and max-guests fields; missing or multiple candidates stay native. Jobs read the saved snapshot without scanning. Tools → SyndaMorph Agent Tools provides an optional override and Off. No model or records are created. Collaborative preplanning sees the supported behavior, and Boss, Designer, and Developer can call the read-only syndakit.match tool when deciding how to build a room component. A simple dynamic room-card carousel returns prefer-adapter. A Stay-style linked room gallery/details returns generate-native. The pilot does not automatically emit the adapter block, alter a work order, replace the existing editor opt-in, or award QA evidence. Existing/resumed jobs are out of scope.

Run php tests/syndakit-agent-tools-test.php to replay the real tool request and follow-up with a mocked model response. No model credentials or paid calls are used.
