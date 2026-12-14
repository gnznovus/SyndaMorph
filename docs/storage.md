# Storage

Open **SyndaMorph → Storage** directly below **AI Integration**.

- **Assets** uploads approved JPEG, PNG, GIF, WebP, AVIF, selected audio/video and PDF files using the site's WordPress Media Library. The limit is the smaller of 25 MiB and the WordPress site limit. The same file uploaded again through Storage reuses the recorded attachment instead of making another copy. Assets are ordinary attachments, independent of conversion jobs. Insert them from the Media Library in Gutenberg or open the file from Storage. This is not private file storage: WordPress uploads can be served publicly.
- **Fonts** opens WordPress's native Font Library for uploads. Use webfont files licensed for the destination site and enable the required faces in WordPress. Storage shows uploaded families separately from compatible active local faces, with their weights and styles. Activating an available face does not set it as the site's default typeface. The existing renderer uses its local-font checks rather than fetching the font from a remote URL.
- This version does not automatically import reference fonts, register unapproved assets, or change styles on saved posts. Use correct reference faces or keep strict fidelity pending. Use the native WordPress managers for removal; check existing blocks before deleting dependencies.
