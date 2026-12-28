# Potts Hero Slideshow 1.1.0-beta.6 (test candidate)

- Add existing webtrees media without copying photos (#10); choose the exact file when a media record contains several eligible files.
- Keep referenced and uploaded slides together, with familiar caption, alt text, focal point and ordering options.
- Respect tree and media permissions, FILE-fact privacy, pending changes and webtrees watermark rules on every display and image request. Unavailable references stay manageable by the administrator.
- Removing a reference never removes the original media record or file.

This is a beta candidate for webtrees 2.2.x. Test with a backup and a non-production tree first.

The timing controls now accept all valid integer milliseconds, including the existing 1150 ms default, so native form validation cannot block otherwise valid saves or removals.
