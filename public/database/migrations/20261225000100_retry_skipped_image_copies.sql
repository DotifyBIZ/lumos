-- Images that got no copies, as those over 40 MP and JPEGs that EXIF turns were skipped, are tried again by the
-- "images" task: such images get copies now.
-- Summary: Very large and turned photos get smaller copies too.
UPDATE media SET sizes = NULL
WHERE sizes = '[]' AND mime IN ('image/jpeg', 'image/png', 'image/webp') AND (width > 480 OR height > 480);
