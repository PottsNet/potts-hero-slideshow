# Potts Hero Slideshow 1.1.0-beta.4

Beta release for webtrees 2.2, addressing the multi-tree request in #2. Each tree can now have its own hero layout, heading, links, images, captions, ordering and display settings. The tree selector in module administration scopes all edits.

**Important upgrade step:** Back up the database and webtrees data directory before installation. Existing site-wide settings and images are not displayed automatically after this upgrade. In the module settings, select the family tree that owns the original slideshow, confirm that selection and choose **Copy existing slideshow to this tree** before saving new settings. Original images and preferences are retained, and other trees start with generic text and no images. If a required original image is missing or has an invalid type, the migration refuses to complete rather than publish partial data. The old version can still read the retained global settings.

Tree-specific image URLs enforce webtrees access permissions, slide registration and visibility. Disabled slides may be previewed by administrators but cannot be requested by visitors. Shared caching is prevented.

PHP, layout, tree settings, migration, file isolation and direct-image permission regressions run against official webtrees 2.2.7 and 2.2.8. These are automated tests, not a verification of a live production installation.

Please test this beta on a backed-up installation and report any problems in #2. The stable release and stable updater feed remain unchanged.
