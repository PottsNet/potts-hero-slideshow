# Changelog

## 1.1.0-beta.7 - 2026-12-30

- Add Spanish and Catalan translations, retaining English fallback for newer strings.
- Thanks to Bernat Josep Banyuls i Sala for the community translation contribution.

## 1.1.0-beta.6 (test candidate)

- Correct slide timing input increments so the default 1150 ms transition and valid existing integer values do not block saving or removing slides.

- Add existing family-tree media by reference, including explicit selection for media records containing multiple images (#10).
- Recheck tree, record and FILE-fact privacy, pending changes and file availability when rendering slides or serving images; use webtrees watermarked thumbnails with private, no-store responses.
- Keep uploads compatible; remove references without deleting the original media.


## 1.1.0-beta.5

- Fix the 255-character storage limit for per-tree slide metadata and long text on webtrees 2.2.
- Preserve beta.4 settings and retain tree-owned isolation using a short storage key linked to module-owned long text.
- Include the webtrees compatibility manifest in the installation ZIP.

## 1.1.0-beta.4

- Added independent hero settings, slides and uploads for each family tree (#2).
- Added an explicit administrator-confirmed copy of the old site-wide slideshow into its owning tree. Original global files and settings are retained.
- Image URLs now require the owning tree and enforce tree, component and slide visibility; responses are not cached publicly.
- Restore defaults retains the selected tree's photographs. Existing Classic and Editorial layouts are unchanged.

## 1.1.0-beta.3

- Softened the Editorial hero transition so the photograph blends into the text area without a hard vertical split.
- Extended the photograph slightly under the text panel for a more unified banner.
- Replaced the strong panel-edge mask with a wider image overlay gradient.

## 1.1.0-beta.2

- Makes the Editorial split hero substantially more compact on desktop and mobile.
- Fixes the mobile image frame so photographs fill the full frame without an empty cream area.
- Gives the text panel more usable width so the main heading normally displays across two lines.
- Reduces slideshow zoom movement for a calmer transition.
- Keeps the Classic layout unchanged.

## 1.1.0-beta.1

- Added a new **Editorial split** hero layout while retaining the existing classic framed layout.
- Blends the active photograph into the right side of the banner on desktop for a stronger full-width presentation.
- Uses the existing per-slide focal point when cropping editorial images.
- Automatically uses crop-to-fill and hides image titles in Editorial split mode for a cleaner banner.
- Added a compact stacked mobile presentation with reduced heading size, tighter spacing and a widescreen photograph.
- Kept all existing slideshow images, ordering, transitions, captions, alt text and settings compatible.
- Added a Hero layout selector to the administration settings.

## 1.0.0

- First stable public release.
- Promoted the tested standalone module from beta to stable release status.
- Includes theme-aware palettes, standalone slideshow styling, safe image storage and GitHub-ready metadata.

## 1.0.0-beta.16

- Prepared the module for standalone GitHub release.
- Aligned the PHP module version, `metadata.json` and `latest-version.txt`.
- Added a theme-aware hero palette setting:
  - Automatic from theme
  - Heritage blue and gold
  - Neutral light
  - Neutral dark
- Added a CSS variable layer so the slideshow can use Potts Modern Theme variables where present, Bootstrap/webtrees variables where available, and safe fallbacks for other themes.
- Renamed the admin label from **Image treatment** to **Photo style** to avoid confusion with theme colour selection.
- Improved README wording to clarify that Potts Modern Theme is optional and provides enhanced layout only.
- Added upload MIME checking after file upload, based on the stored file content.

## 1.0.0-beta.15

- Added an overlay caption position control so administrators can raise or lower the image title strip when using overlay captions.

## 1.0.0-beta.12

- Changed the randomisation option from random first image to randomise all enabled images into a fresh order each time the homepage loads.

## 1.0.0-beta.10

- Added an image title display option: title strip below image, overlay title or hidden titles.
- Reworked the caption strip layout so the below-frame caption is rendered outside the photo frame rather than being clipped inside the image area.
- Added a transition speed setting so administrators can control how quickly images fade, slide or blur between slides.

## 1.0.0-beta.5

- Added transition effects: gentle fade, slow zoom, slide from right, slide from below, soft focus fade and random.
- Added drag-and-drop slide ordering with up/down controls.
- Updated hero colours to follow Potts Modern Theme palette variables when used with the modern theme.
