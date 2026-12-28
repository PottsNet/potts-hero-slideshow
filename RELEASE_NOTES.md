# Potts Hero Slideshow 1.1.0-beta.5

Fixes a migration and settings-save defect discovered on a webtrees 2.2.8 installation with 17 slides. The real webtrees tree-settings value column only holds 255 characters; the slideshow JSON and longer text could exceed that limit. The module now stores larger settings in its own long-text preferences using a random tree-owned storage key, rather than changing the webtrees database schema. Existing beta.4 tree settings remain readable and are preserved on the next save.

The migration retains the original global settings and images and keeps the existing per-tree privacy checks. A failed beta.4 migration can be retried after installing beta.5. Back up the database and module data first and explicitly select and confirm the tree that owns the original slideshow.

The installation ZIP now includes composer.json declaring webtrees 2.2 compatibility. The regression suite models the real 255-character storage constraint and exercises a 17-image migration, long text, beta.4 upgrade and tree isolation.

This is an opt-in prerelease. The stable update feed is unchanged.
