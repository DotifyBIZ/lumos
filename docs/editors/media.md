# Media

[Po polsku](media.pl.md)

Media, under Content, is the library of images and files for the site. Pages,
posts, the logo and menus pick their images from it.

## Upload files

1. Open Content › Media.
2. Drag files onto "Drop files here", or press **Choose files**. On a phone,
   Choose files offers the camera as well as the photo library.
3. Lumos shows "Uploading 2 of 5" and then the files in the library.

You can also upload from the place that needs the image, such as the page
editor's **Choose an image**.

Allowed files are JPG, PNG, GIF, WebP, AVIF, SVG, PDF and Lottie animations
(JSON); a JSON file that is not a Lottie animation is refused. The largest file is
set by an administrator in Settings, under "Largest file (MB)"; the screen
shows the current limit. Lumos checks the content of each file, not only its
name. An SVG is cleaned before it is kept, and anything that could run as a
script is removed. A file of another kind is refused.

Lumos keeps JPG, PNG and WebP images as WebP, the lightest type every browser
shows, no larger than 2560 pixels on the longest side, and makes smaller copies
of them, so pages load faster on phones. You upload one image only; the file you
sent is not kept. A photo loses the place it was taken; a PNG, such as a logo,
keeps every pixel. GIF, AVIF and SVG stay as they are.

iPhone photos in HEIC: Safari and an iPhone send them as JPG. In another browser,
the server takes HEIC only if it can read it; otherwise save the photo as JPG.

## Find a file

Type a file name or a description in **Search files**. Use **Newer** and
**Older** to move through the list.

## Add a description

Click a file to open it. It shows the size, the type, and where the file is
used. In the **Description** field, write what the image shows, in a short
sentence, and press **Save**. This is the alternative text: people who use a
screen reader hear it instead of the image, and search engines read it. Leave
out "image of". For a picture that only decorates, a short description is
still better than none.

You can change the description of a file you uploaded. Changing or deleting
any file needs the permission to manage all media.

## Delete a file

Open the file and press **Delete**. Lumos lists where it is used, and asks you
to confirm. Deleting cannot be undone, and pages that use the file lose it, so check
"Used in" first.
