# Privacy and cookies

This page covers the cookie banner and the outside tools it controls, how
long the site keeps personal data, and the drafts of legal pages.

## Cookies and outside analytics

Settings › Cookies sets the outside tools a site may load: Google Analytics 4,
Google Tag Manager, Matomo and the Meta Pixel. With none set, there is no
banner. With any set, each page asks once, in a banner, and loads
nothing from outside until the visitor answers:

- **Statistics** loads Google Analytics and Matomo.
- **Marketing** loads the Meta Pixel.
- Google Tag Manager loads when either is allowed. Google's Consent Mode v2
  signals (`analytics_storage`, `ad_storage`, `ad_user_data`,
  `ad_personalization`) are set from the answer before it loads.

The banner is built under Settings › Cookies, with a preview that can be
switched between a desktop and a phone. There you choose its layout (bar, box, corner or centred), button style
(rounded, pill, square or outline), font, colours, and the title and text it
shows, and whether the small button that reopens the choice is shown. Lumos warns when the text or button contrast is below 4.5:1.
The screen also lists the latest consent records.

The answer stays in the visitor's browser, so cached pages still serve
everyone. A visitor changes it with the small button the banner leaves, or with
any link to `#cookie-settings`, for example in the footer menu. Allowing less
than before deletes the tools' cookies and reloads the page.

The site keeps each answer as the record of consent: a random number the
browser made, what was allowed, when, and the version of the question. There is
no address and no name. Records are kept as long as form submissions (Privacy).
Adding a tool, or **Ask everyone again**, asks every visitor again.

The banner's title and text default to the site's language. A privacy page
chosen there is linked from the banner. The Content-Security-Policy allows the
tools' hosts only while they are set. Tags that Tag Manager adds as custom
HTML need inline scripts, which the policy refuses.

### Your own code

For a tool Lumos has no setting for, such as Hotjar, Microsoft Clarity or the
LinkedIn Insight Tag, paste the code its vendor gives under Settings › Cookies ›
**Your own code**. The card is there only for someone who may also add raw
HTML. Each piece has:

- **Tool**: its name, shown in the generated cookie and privacy policies.
- **Category**: statistics or marketing. The code runs only after the visitor
  allows that category, on every page.
- **Code**: scripts only, inline or `<script src="https://…">`. Other HTML is
  refused, because it cannot wait for consent; a `<noscript>` part is dropped.
- **Addresses it may use**: the hosts the tool loads from and talks to, such
  as `https://*.hotjar.com`. Left empty, Lumos takes them from the code. If the
  tool reports blocked requests in the browser console, add their hosts here.

A site can have ten pieces. The Content-Security-Policy allows each inline
script by its hash and only the addresses listed, so the rest of the policy
stays strict ([ADR 0006](../adr/0006-own-code-behind-consent.md)). Adding a
piece, or moving it to another category, asks every visitor again. **Remove**
and **Save** take it off every page.

## Privacy

Under Settings › Privacy an owner sets how long the site keeps form
submissions (24 months by default) and IP addresses (90 days). A daily task
deletes what is older: submissions, IP addresses in the activity log, signed-in
browsers and sign-in attempts not seen since, and log files. Visitor accounts
never confirmed are deleted after a week.

To answer a request about one person, enter their email address. The site
finds their visitor account, their comments and the form submissions with that
address as an answer. "Export" downloads it as JSON; "Erase" deletes it. The
activity log records that it was done, not the address. Admin users are
changed or deleted under Users.

"Legal pages" drafts a privacy policy, a cookie policy or an accessibility
statement (deklaracja dostępności, for public bodies), in Polish for a Polish
page and in English for any other. Each is written from the site's settings:
the company and contact details, what the site keeps and for how long, the
outside tools of the cookie banner by its categories, and the forms, comments,
accounts, videos and maps it really has. Square brackets mark what the site
cannot know, such as the hosting provider. The draft is a new page at the next
free address, so it never replaces one already there, such as an imported
privacy page. Read it, fill in the brackets and publish it.

