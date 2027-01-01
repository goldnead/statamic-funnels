# Changelog

## Unreleased

### Fixed

- The first visitor after an A/B test had its full sample still saw the losing version: the version is written on arrival, before the winner had been evaluated. The evaluation now runs where the version is picked, so it also covers page steps on your own pages.

- A thank-you step with a redirect swallowed the purchase tracking code. While a paid purchase still owes code (and consent allows it), the step now renders once and redirects after two seconds; otherwise it redirects immediately, as before.

- A checkout over 0 (100 % coupon) now moves the walk past the offer step. The visit stayed on the checkout and logged "no step could be found for it" once per redemption, because the payment is already paid before the visit notes it.
- The Landkarte's Probelauf requests no longer answer 419 when the browser holds a second `XSRF-TOKEN` cookie (for example from a production site on the same parent domain): they send the Control Panel's session token as `X-CSRF-TOKEN`.

### Security

- The webhook `funnels.form_submitted` no longer carries bank details from a form: fields named like `account_no`, `accNo`, `acc_number`, `acc_nr`, `account_nbr`, `account.no`, `acct_no`, `account_number`, `swift_code`, `bank`, `bankkonto`, `hausbank`, `konto`, `kto` or `blz` are dropped, as `iban` and `bic` already were. Part of the name is enough for the bank and account words. Harmless words that only contain such a part stay: `datenbank`, `bankett`, `sitzbank` and `skonto` now reach the webhook.

## 1.40.0 — 2026-11-18

### Added

- `funnels:retry-mails` (options `--max-tries=3`, `--min-age=10`, scheduled every 15 minutes with the addon's other jobs) puts failed funnel mails back on the queue, a mail waiting in its backoff at most once. A mail is tried at most three times in total (`SendFunnelMail::MAX_ATTEMPTS`); the new column `attempts` on `funnel_mail_deliveries` counts every real send attempt. Migration `2026_11_18_100000_add_attempts_to_funnel_mail_deliveries_table`.

### Changed

- A funnel mail either goes out or stands as a failure in the delivery table; a failing `markSent` after the send no longer causes a second send.
- `FunnelCompleted` fires after the transaction has committed (`DB::afterCommit`), also when two webhooks arrive at the same time. A purchase that arrives by webhook closes its funnel.

### Fixed

- A webhook finds its visit again after an upsell click, and an unpaid free line no longer makes a funnel wait for a webhook.
- After a one-click charge the upsell does not open a second checkout path.

### Upgrading

- Run `php artisan migrate` (one new column `attempts`, default 0, no data change). Requires statamic-payments 1.30 or newer. No new config key. The retry runs by itself every 15 minutes as soon as the host runs `schedule:run`.

## 1.39.1 — 2026-11-17

### Fixed

- Control Panel: the detail pages (the funnel edit, preview and update, and every Landkarte page: show, update, delete, objects, details, probelauf and connections, plus the legacy map address) show the same setup screen as the listing when the addon's tables are missing, instead of a query error (HTTP 500). They carry the `brand.setup-guard` middleware of statamic-brand-context 1.27, which runs before route-model binding.

### Upgrading

- Requires statamic-brand-context 1.27 or newer. No migration, no new config key.

## 1.39.0 — 2026-10-22

### Added: page counting without a cookie (`page_tracking.mode = cookieless`)

The `statamic-funnels.track` middleware can count a page with no cookie and no consent question. The visit is a keyed hash of the app key, the day, the funnel, the IP and the user agent, changing every day; nothing of the IP or the agent is stored. The same person reloading on the same day is one visit and one `entered`, the next day is a new visit. Later steps (lead magnet requested, the walk after the confirmation click, the end of an automation) attach through the address, as before. `cookie` stays the default, with `consent_service`. Set `STATAMIC_FUNNELS_PAGE_TRACKING_MODE=cookieless` or the config key.

## 1.38.1 — 2026-10-22

### Fixed: the editor's "Live" link for a funnel that starts on a page of the site

A funnel without an entry step (its first step is an outside step with a path) answers 404 at `/f/{handle}`, and that was the address the editor and the list linked to. They now link to the page of the outside step. Funnels with an entry step are unchanged.

## 1.38.0 — 2026-10-22

### Added: the outside step, a page of the site (and a course) as part of a funnel

A funnel can now describe a journey that does not run on its own pages: a landing page of the site, a lead magnet, a mail course.

- **Outside step** (`external`), with a `path` (a page of the site) and an `automation` (the handle of an automation). It renders nothing and has no URL.
- **`statamic-funnels.track:{funnel},{nodeKey}`**, a route middleware: opening the page enters the step, once per walk. It never changes the response, ignores crawlers, monitors, prefetches, partial reloads, script requests, non-GET, non-200, the Probelauf and unpublished funnels, and logs and swallows every failure. `page_tracking.consent_service` makes the cookie wait for consent.
- **lead-magnets** asking for a resource and proving the address are recorded (once each) on a `lead_magnet` step whose ways in are all outside steps, on the walk found by cookie, then by address. The walk carries on.
- **statamic-automations** (`AutomationRunFinished`, 2.42): the end of a run leaves the outside step that names the automation, and ends the walk when an end step follows. New step event `automation_finished`.
- No backfill, no change for existing funnels.

## 1.37.1 — 2026-10-22

### Fixed: a copied freebie that is not fresh says what that means

A real person whose freebie was unlocked days ago showed the switch "Über ein Freebie gekommen" on, and the way went the plain route: true to
the newsletter (it counts only the last hour), but it read as a contradiction. The line under the freebie now says so, and says that switching
off and on again treats the freebie as fresh.

## 1.37.0 — 2026-10-22

### Added: "Person anpassen" says how she came: through a freebie, or not

- A new group in the stack of the Probelauf: a switch "Über ein Freebie gekommen" and, when on, the choice of the freebie (the lead
  magnets of the map that give access, by the title a reader knows). It answers the question the newsletter's welcome series asks on entry
  ("Gerade etwas freigeschaltet?", "Über ein Freebie gekommen?"), which no map can know on its own. The page only sends the trait
  `entitlements.recent_grant` (and `…_age` for a real person); the addon that owns the question (statamic-automations 2.40) reads it. Off is
  the default: she came to the newsletter directly, which assumes no freebie. A real person from the contact list brings her own: the
  switch is on with her freebie and says how long ago. The list comes from the lead magnets addon (`simulationFreebie()`, 3.19), asked
  by name and only when it is there. The group is not shown when the map gives no freebie.

## 1.36.0 — 2026-10-21

### Added: `page_preview.address_field` for pages with no route

A site whose pages are served by its own controllers has collections with no route: `Entry::url()` is null and the Probelauf said "The
page has no address" for every page. The site names the field that holds the path of an entry (adriangoldner.com: `route_path`) in
`statamic-funnels.page_preview.address_field` (env `FUNNELS_PAGE_PREVIEW_ADDRESS_FIELD`); it is asked only when Statamic has no address
of its own, and only a plain path of the site counts (no host, scheme, query, fragment, dot segment, backslash or control character).
The page is rendered as before (asked of the application over the server's own request, marked as a look), and the dry run names it with
that address. Empty setting: unchanged.

## 1.35.2 — 2026-10-21

### Changed

- The fonts a page takes in as data are the Latin ones: a font package ships a file per script (`-latin-ext-`, `-cyrillic-`, `-greek-`, ...)
  and a German page uses only the Latin files. Those of other scripts stay links. A page of adriangoldner.com goes from 1.95 MB to about
  a third of that. The limit of one page is 900 KB of data.

## 1.35.1 — 2026-10-21

### Fixed: the page of the Probelauf showed in a fallback font and without its drawn strokes

The frame has no origin (an empty `sandbox`), and a browser fetches a web font or a mask image from another origin only when that
origin sends a CORS header, which a site's static files do not. So the page showed in a system font (a headline broke at 390 px) and
the strokes a stylesheet draws with `mask-image` were gone. The site's own stylesheet is now read on the server and put into the page
as a `<style>`, with the fonts (`woff2`, `woff`, `ttf`, `otf`) and vector images (`svg`) it names written in as `data:` URLs (at most
300 KB a file, 1.2 MB a page); every other address in it is written out in full. A stylesheet that is not `text/css`, or that holds
`</` or `<!--` (the only things that can end a `<style>` element), is left as the link it was.

### Changed

- **"Links on this page"** leaves out the site's frame: links in a `nav`, a `footer`, a `role="navigation"`/`contentinfo` area and in a
  `header` that stands outside the content (`main`, `article`, `section`). On a framework page the menu and the footer were 35 of 40
  entries and pushed the page's own links (the button, the second way) out of the list. A `header` inside the content stays.

## 1.35.0 — 2026-10-21

### Added: the Probelauf shows the real page of an application route too (server-side rendering), and a look still counts nothing

Pages that the application builds itself (a front-end framework, as most of adriangoldner.com) used to show only their reason and the
picture of a funnel step. They are now shown as the server draws them: the Probelauf asks the application for the page over a request
of its own to the site's address (only to a host that is the site's own), takes the markup its server-side rendering answers, and runs it through the same safety as every page
(no script, no `<noscript>`, no frame, no form action, no link address, a policy that loads from the site itself and nowhere else).
The frame is still `sandbox=""`: nothing in it runs, so the page is the page as the server drew it (an element that only a script
would fade in stays as the server wrote it).

- **The pass** (`Support\PagePreviewToken`): minted by the server for one path, sent in the header `X-Funnels-Page-Preview` (not in an
  address), never handed to a browser, deleted as soon as it has been used once or the answer is in, and good for two minutes at most.
  It marks only a plain GET for the path it was minted for.
- **The mark** (`Http\Middleware\MarkPagePreview`, first in the `web` and `statamic.web` groups): a request with a good pass is a look
  ({@see ProbePreview}), keeps its session in memory, sets no cookie, is not cached or indexed, and shares `probe_preview` and
  `preview` with the views, so a template can leave its analytics script out, and is kept out of Statamic's static cache
  (`Http\Middleware\KeepPreviewOutOfTheCache`). A made-up, spent, expired or wrong-kind pass marks nothing; a good pass for another
  path than the one asked is answered 404 and logged, never served as a visit.
- **Config** `page_preview.app_pages` (default on) and `page_preview.url` (`FUNNELS_PAGE_PREVIEW_URL`: the web server itself, with the
  site's host as the `Host` header, for a host with a login in front of its public address). Off: such a page shows its picture and the
  reason, as before.
- A site that counts visits must ask `Goldnead\StatamicFunnels\Support\ProbePreview::active()` (or the `preview` / `probe_preview`
  view variable) before it counts: a middleware that remembers where a visit came from, an analytics tag in the layout.

### Changed

- **The mail frame is sealed completely:** `sandbox=""` (no `allow-same-origin` any more). Without an origin the frame cannot be asked
  how tall the mail is, so it is a window of a fixed height (40rem, at most 70% of the screen) and the mail scrolls inside it.
- **"Links on this page"** lists the links of the page's own content: the notices of an embedded service (the privacy page of a video
  host, a placeholder of an embed) are left out, and a place that is linked twice is listed once (`/go/x`, `/go/x/` and `/go/x#a` are
  one).

## 1.34.0 — 2026-10-21

### Changed: the Probelauf opens on one person ("[Person] gets [Lead magnet]"), not on a developer's list of switches

The tab used to open on "every way through the map" with ten controls above it. It now answers the question an operator
has: what does a person who gets this lead magnet experience?

- **Start:** a sentence, "Testperson ▾ holt sich V4 Zugang zum Kurs ▾", a "Simulation" badge, "Person anpassen" and, as a quiet
  link, "Alle möglichen Wege ansehen (N)" (the tree of before, unchanged). The first start is a lead magnet when the map has one. The
  verb follows the event that begins the way (gets, buys, starts, arrives at, is given access to).
- **Two columns:** on the left what happens to her, by day (a mail, a page, access, a decision; cards and waiting are not rows). A day
  after the first one says "Bis hierher vorspulen". On the right "Das sieht die Person": the mail, the page, or her account at that
  moment, and "Warum kommt das?" once for the step that is open instead of "Warum?" on every row. The first mail with something to
  show is open at the start. "Wirkung unbekannt" is one sentence at the end, naming the cards.
- **What she does** sits right under the subject: Öffnet, Klickt "<link text>" (one button per link, a menu from four on), Kauft … ▾,
  Meldet sich ab, and "Wann" (right away … 30 days). A pressed button is on her way; pressing it again takes it off. No raw tracking URL.
- **Person anpassen** is a stack from the right: who walks through, tags and access chosen from the map by name (tags may still be
  typed), "Hat sich abgemeldet", the automations she has been through, "Zurücksetzen" and "Fertig". The two person pickers are one.
- **The mail frame** is as tall as the mail, and an image that is switched off is a quiet area with its alternative text (the server
  does this: `MailFrame`). The note under it is one line. The frame is `sandbox="allow-same-origin"` (no scripts, the policy inside
  the document lets it fetch nothing): without `allow-same-origin` nothing outside could read how tall the mail is.
- The tab no longer shows the map's subtitle.

### Added: a real preview of the page, and a look is no visit

On a page step the right column shows the page itself: the Statamic entry is rendered **on the server** (its own template and layout,
through Statamic's response for the entry, no request over the network), made safe, and put in an iframe with an **empty
`sandbox`** (no script, no same-origin, no forms, no navigation) at 1280 (scaled) or 390 wide. `POST landkarten/{id}/probelauf/page`
takes the place in the planned way, as the mail endpoint does. The markup has no script, no `<noscript>` (a sandbox without scripts
would show its pixel), no frame, no third party's stylesheet; a policy on the document lets it load from the site and nowhere else; every
link points nowhere and is listed with its target ("Klickt …" only shows the target: a lead magnet's confirmation, a download
counter, a smartlink are never followed).

Not every page can be built this way. A page the application serves through a route of its own (a controller with a front-end framework),
a draft, a protected page, a redirect and a render that fails say so, and show the picture of the funnel step that names the entry when
there is one.

A render is **a look, not a visit**: the request carries `ProbePreview::ATTRIBUTE` and everything that counts asks it: `FunnelWalk`
(no visit row, no cookie, no step event, no "entered" webhook, no completion), `Split::variantFor` (A, nothing written), `Tracking`
(no code, no server call to the pixel), `FunnelController::render` (the preview path). A test for each place proves a visitor is
counted and the same call as a look is not.

### Added: `options` on the Probelauf answer

`access` (every lead magnet, product and course of the map, by name and kind) and `tags` (what the map's automations ask for, when
the automations addon has `simulationTags()`; otherwise empty and free to type).

## 1.33.0 — 2026-10-21

### Added: Probelauf, "as for a real person" (part 4, the CRM person; read only)

Besides the made-up test person the dry run can copy a real one: **Wie bei einer echten Person** finds her in the CRM
(`GET landkarten/{id}/probelauf/persons?q=…`, at least two characters) and copies what every addon that knows her says and that
the user may read (`?like=…`): tags and traits (status, custom fields), the access she holds, the automations she has been through, and whether she asked not
to be written to. The copy fills the form of the test person and stays editable; the way is planned from the form. Read only:
nothing about her is changed, sent or saved, and no name or address is logged. Each addon decides with its own right (what the user may not read from one is
left out, the rest still comes). The "has unsubscribed" flag silences marketing mails from the start of her way. Only offered when an addon
that knows real people is installed (brand-context 1.25; LeadHub, entitlements and automations register themselves).

### Added: Probelauf account and pages (part 5)

Two more views of the test person's way. **Account** lists what she was given (access with its day) and, for each course she got into,
its lessons with the day each one opens (the courses addon works that out with its drip schedule on an enrollment that exists only
in memory). **Seiten** lists the pages on her way (title, address, day); a page that is a step of a funnel hands the person on into the
funnel. The pages are listed, not rendered: a preview would be a request to the page (counted by whatever counts visits there) or a
preview pass written to the token store, and the dry run does neither. A page entry now answers the dry run (`EntryMapObjects`:
a live page is a page line, a draft is a 404, a missing one is unknown).

### Added: Probelauf, the test person's conditions (part 4: tags, access, purchase, unsubscribe, fast forward, why)

The test person can be described: her **tags** (`contact.tags`, what a condition reads), the **access** she holds and the
automations she has **already been through**; her way is planned again. In the mailbox the operator lets her do something
after a mail: **buy** a product of the map (handed to the product, which hands its access on), **click** a link, or
**unsubscribe** (marketing mails after it do not go out). **Fast forward** ("Stand nach Tag n") shows where she stands on
a day (mails received, access, purchases). **Why?** under a line lists what it was reached through and what was decided.
The person lives in the request and nowhere else: nothing about her is stored and no real person is read (copying one from the CRM is the next entry). The mail is written for the same person the way was planned for. Needs brand-context 1.24.

## 1.32.0 — 2026-10-21

### Added: Probelauf mailbox (part 3: the mails the test person gets)

Next to the timeline the test person has a **Postfach**: every mail that goes out on her way, in order, and the one she
opens, written for her by the owning addon (`GET landkarten/{id}/probelauf/mail?start=…&entry=eN`). The mail is looked at,
not delivered: the registry makes it safe (no script, no remote image, no live link, see brand-context 1.23) and the page
shows it in an `<iframe sandbox="">` with a policy that allows nothing but inline styles and data images. Its links are listed
as text and lead nowhere; images are switched off and counted. The entry is named by its place in the way the server plans
itself, never by what the client says, and only a mail the user may see is written. Tested: sanitising, rights, 404/422, no writes.
Shown in a real browser with a hostile mail: zero requests with the policy and sandbox, six without them (image, script,
stylesheet, fetch, frame, click). Mails of lead magnets have no preview yet ("no preview in the dry run yet").

## 1.31.0 — 2026-10-21

### Added: Probelauf with a test person (part 2: the way by day)

The Probelauf tab has a second view: **Testperson**. Pick a start (a lead magnet asked for, a product bought, or a
card that begins a way) and see the one way she walks, every step in the order it happens under the day it falls on
(Tag 0, Tag 2, ...). A known person answers every condition, so there is no fork: the automations decide with the
engine's own pure parts and say which way she took and why. `GET landkarten/{id}/probelauf?person=test&start=type:id:event`
answers only starts the map offers (`starts` in the answer; anything else is a 422). Still a simulation: nothing is
sent, started or written (tested with a query log, also from a product start). Needs brand-context 1.22.

## 1.30.0 — 2026-10-21

### Added: "Probelauf", the dry run of a Landkarte (part 1: the tree of every way)

A second view next to the map: **Probelauf** shows the tree of every way through the Landkarte, planned by
brand-context's `Simulator` from what the owning addons say they would do (automations: their mails, waits, forks
at branch, filter and switch, calls to other automations). After every mail a fork opens (opened, clicked, bought,
nothing); ways that lead to the same place are merged, the tree is capped ("n more ways") and cards no way reaches
are named. A simulation: nothing is sent, started or written (`GET landkarten/{id}/probelauf` reads only, tested
with a query log and `Mail`, `Queue` and `Event` fakes). Each addon decides with its own right what the signed-in
user may see of it; the rest is named, not shown. Cards of addons that cannot say what they do show "Wirkung
unbekannt". Needs brand-context 1.21; with an older one the tab does not appear. German and English wording.

## 1.29.0 — 2026-10-21

### Added: richer details in a Landkarte card's panel

The panel asks the owning addon for more (a page's title, address and status; a course's lessons; an
automation's mails; price and sales) through a new `landkarten/{id}/details` endpoint, once per card
and period when the panel opens, never for the whole map. The endpoint only answers for objects that lie on
that map, and each owning addon says with its own right who may read (`detailsAllowed()`): without it the panel
shows the title and a hint. A draft page needs the right to see its collection. Needs statamic-brand-context
1.20 (`details()` and `detailsAllowed()`), and `composer.json` requires `^1.20`. Pages show no picture: Statamic keeps
none, and a screenshot per opened panel would need a headless browser.

## 1.28.0 — 2026-10-20

### Added: move cards and draw real connections on the Landkarte, no edit mode

- **Cards move freely** (to another phase, to another place) and the position saves itself, one request at a time, against the map's `version`. A tab that went stale gets a clear message with a reload button instead of overwriting the newer picture.
- **Drag a line from a card's handle to another card** to set the real connection in the addon that owns it. Only pairs an addon offers are dockable (needs brand-context with `ProvidesMapConnections`; on 1.18 the handles are simply absent). A Statamic confirmation states the consequence in plain words, a toast offers "Undo", and a solid line's panel offers "Release connection". Notes drawn by hand stay possible and are dashed; waits are dotted.
- New routes `POST funnels/landkarten/{id}/connections/preview` and `…/connections` (403 without the owning addon's permission for source and target, 409 on a stale version or when the field changed since the preview, 422 on a refusal in the preview).
- **Compare and set.** The preview hands out the `before` the user confirms; the write sends it back as `expected_before`, and a field that changed in the meantime (another tab or user) is a 409 "Das hat sich inzwischen geändert …", nothing written, the map reloads. An undo of a release carries `restore` from the server and back, so exactly what was removed comes back.
- "Release connection" is offered only when the provider that read the line is the owner of the rule for the pair (`owner_type`); a `triggers` line another addon read gets none.
- Audit of connects/releases is written by brand-context (user id only, table `map_connection_audits`): run `php artisan migrate` after updating brand-context. Needs brand-context >= 1.19.
- The confirmation is Statamic's own modal, centred and as one card. A note's word sits on a dashed chip beside its line, a line to something gone is a short stub with a cross (the panel says why), and lines arriving on one side of a card take turns instead of piling up.

### Changed

- **Landkarte cards show no second, truncated chip.** An object's `detail` text (for example the newsletter's description) now appears only in the side panel, in normal type instead of monospace.
- **One frame for a dead reference.** Every dead card is red and dashed, whether it is a typo'd reference or a product that was lost. Before, the product had a solid red frame.

## 1.27.0 — 2026-10-19

### Changed: the Landkarte in the Control Panel's own look

Feedback on 1.26: too much of its own, too loud. It now uses what the Control Panel has.

- **One navigation entry, "Funnels"**, with two children: "Landkarten" (weeks) and "Kassen & Besucherwege" (one visit, minutes). The split across "Marketing" and "Verkauf" is gone, and so is the script that drew a line of text under each entry. What tells the two apart is the subtitle on each page.
- **The side panel is a Statamic stack**, the component entries open in. It no longer takes a column away from the board; closing it keeps the selected way lit until a click on the empty board.
- **Neutral colours.** Phase lanes are quiet grey columns with plain header text, cards are the editors' `sa-node` with an icon, an outlined type word and a status dot. Red marks a broken reference, the Control Panel's primary colour marks the main path (thin). Light and dark follow the Control Panel's own tokens.
- **Less on the board.** No minimap, no legend (a small "i" popover explains the lines), no problem counter (the red mark sits on the card). The name of a line shows only while the pointer is on it or when it is selected. The map opens fitted to the board.
- **Cleaner lines.** Routed on the grid: in the gutters between phases and in the gap between two rows, never across a card, side by side where several share a channel.

### Upgrading

- The Landkarten moved to `/cp/funnels/landkarten` (route names `statamic-funnels.landkarten.*`, no longer under the utility); the old addresses under `/cp/utilities/funnels/maps` redirect (301). Opening a map without the funnels permission is now a 403 instead of a redirect.
- New strings `nav_funnels`, `map_help`, `map_help_click`, `map_open_inside_funnel`, `map_open_inside_automation`; removed `nav_marketing`, `map_legend`, `map_problems`, `map_problem_jump`. Re-publish the language files if you published them.
- No migration. `php artisan vendor:publish --tag=statamic-funnels --force` for the rebuilt bundle.

## 1.26.0 — 2026-10-19

### Added: the Landkarte, a canvas map across addons

- **Maps** (`Marketing › Landkarten`): named maps with phase lanes left to right, cards for objects of other addons, derived and hand-drawn lines, a side panel, a legend, a minimap, hover-free selection of the whole way before and after, red broken references with a counter, and a main path to the product with paid orders.
- **Lines are computed by the owners** (statamic-brand-context 1.18 `ProvidesMapEdges`), not stored. This addon contributes funnel to page, offer and lead magnet. Hand-drawn lines are stored in `funnel_landkarte_edges`.
- **Drill-down**: a double click on a checkout or an automation opens its editor with a return bar ("Map X › Name", "Back to the map").
- **Navigation split**: the funnel list and editor are now "Checkouts & visitor paths" (route icon, one line "Analyse single visits (minutes)"); the maps get their own entry under Marketing.

### Changed

- The 1.25 per-funnel map is gone; `{funnel}/map` redirects to the maps. The migration copies each funnel's phases into a map named after the funnel and leaves the old tables. The funnel type is labelled "Checkout" ("Kasse").
- Requires statamic-brand-context `^1.18`.

### Upgrading

- Run `php artisan migrate` (four new tables) and `php artisan vendor:publish --tag=statamic-funnels --force`.
- Lines to lead magnets, courses, offers and products appear once those addons are on their releases with edges.

## 1.25.1 — 2026-10-18

### Changed: requires `goldnead/statamic-flow-canvas` ^1.6.1

The shared canvas components (flow-canvas 1.6.1) now carry their own plain CSS instead of Tailwind utilities that only worked when a neighbouring addon happened to define them. The control bar divider, node actions, section headers and the adder icon are drawn the same on an installation that has this addon alone. The Control Panel bundle is rebuilt against it. No migration, no config.

## 1.25.0 — 2026-10-18

### Added: the map (Landkarte)

A second view per funnel, next to the editor. The editor draws the path one visitor walks in a session; the map draws what a funnel is made of across days and addons.

- **Phases are data, not graph.** New tables `funnel_stages` (name, position) and `funnel_stage_refs` (`type`, `ref_id`, position). Add, rename, reorder and remove phases; move cards between phases and within one; one save button.
- **A card is a reference.** It stores a type and an id only. Label, Control Panel link, on/off, and one number are asked of the owning addon every time, through the new `ProvidesMapObjects` contract from statamic-brand-context 1.17. The number always says what is counted and over which period (one period picker for the whole map: 7, 30 or 90 days). An addon without a number gives a card without one.
- **Broken and missing states.** "Reference broken" when the owner no longer knows the object, "Not available" when no addon provides that type or it failed. Neither costs the rest of the map.
- **The graph appears by itself.** Every step of the funnel shows in a "Visitor path" strip in walking order, with the object it points at (lead magnet, offer, page) and its visits.
- **Providers in this addon:** `funnel` (visits), `funnel_step` (visits) and `entry` (a Statamic page, no number). lead-magnets, automations, courses, offers and products register their own.
- Entry points: a "Map" button in the editor and a "Map" row action in the listing.

### Upgrading

- Run `php artisan migrate` (two new tables). Requires statamic-brand-context `^1.17`.

## 1.24.0 — 2026-10-17

### Changed

- Settings: the addon now declares `settingsNavParent()` (`[section, name]` of its own Control Panel navigation entry). With statamic-brand-context 1.16 or newer its settings show as the sub-item "Einstellungen" under that entry; addons without a navigation of their own share one "Addon-Suite" page under Settings. Older brand-context versions ignore the method and keep the previous layout.

### Upgrading

- No migration, no new config key.

## 1.23.1 — 2026-10-11

### Fixed

- A missing waiver for a digital bump now shows the sentence from the language file
  (`bump_waiver_required`) instead of the generic "bump waiver field is required" message.

## 1.23.0 — 2026-10-11

### Upgrading

- No migration, no new permission.
- **A bump that is ticked and digital now needs its own waiver box.** Orders that post a bump
  without `bump_waiver[]` are refused. A page that renders its own form must show the box (see
  `step.antlers.html`); the built-in step template already does.

### Added

- **A second, empty required box for digital bumps** (§ 356 Abs. 6 BGB). When a bump is ticked and
  its product is digital, the checkout shows its own waiver sentence for exactly that product and
  refuses the order without it. `confirmed` keeps covering the order itself. "Digital" is read from
  the catalogue entry (`digital`); when it is not known the box is shown for every bump. The proof
  (time, wording, bump offer, products) is stored on the payment as `meta.bump_waivers`. Pages that
  render their own form need `waiver` and `waiver_text` from `offer:bumps` and a `bump_waiver[]`
  box per digital bump (see `step.antlers.html`).

### Changed

- References to the consent for digital content now cite § 356 Abs. 6 BGB (not Abs. 5, which is for
  services).

## 1.22.0 — 2026-10-10

### The lead magnet step

A new step type **Lead magnet** delivers a free resource through `goldnead/statamic-lead-magnets` and
carries on afterwards. It exists only when that addon is installed (a `suggest`, not a `require`).

- With double opt-in the step waits ("check your inbox") and the confirmation link leads back into the
  funnel, to the next step. The return link is signed, names the visit, and works in another browser;
  the step asks lead-magnets whether the grant stands before moving anyone on. Without double opt-in the
  visitor goes straight on.
- The newsletter tick box of the form step is passed on only when it was ticked.
- Two new step events, `lead_magnet_requested` and `lead_magnet_confirmed`. The step card, `StepStats`
  (`requested`, `confirmed`, on this step type only) and the Insights step-events breakdown count them
  apart.
- New signed route `statamic-funnels.lead-magnet.resume` (`/f/{funnel}/_resume/{step}/{visit}`).
- New config `integrations.lead_magnets` (default on). Needs a lead-magnets release with the return URL.
- The return link expires (confirmation window plus one hour) and binds a browser once.
- "Confirmed" is claimed with a unique index (`funnel_step_events.once_key`, **new migration, run
  `php artisan migrate`**), so a mail scanner and the click together record and advance once.
- **Saving no longer deletes steps the site cannot draw.** A step of a type that is not registered (an
  addon removed or downgraded) used to disappear with its paths when the funnel was saved in the Control
  Panel. It now stays untouched, and the editor lists it. Applies to every step type.
- Rebuilt `dist/` (editor stats on the card, the notice).
- CI: a job installs the real lead-magnets and runs the contract tests, failing on skips.

## 1.21.0 — 2026-10-09

### Fixed

- **The checkout showed the offer price where the first payment books something else.** A subscription
  with a paid first month showed "total today 65 EUR" while the provider took 45 EUR, and a 10 EUR coupon
  on a 37 EUR offer showed 37 EUR while 27 EUR was booked (staging test purchase, 09.10.2026; § 312j BGB wants
  the amount above the button to be the one charged). The offer array now carries `first_payment_cent`,
  `first_payment`, `first_payment_local`, `first_payment_differs` and `first_payment_table`, worked out by
  `Basket::firstPaymentCent()` (statamic-offers 1.15), the same calculation the order uses: paid trial,
  prefilled coupon, setup fee and ticked bumps. The table holds the amount for every pricing option and every
  set of bumps, so `funnels.js` looks the current choice up and does no sums. Each pricing option has
  `first_payment_local`.
- The default checkout shows "Due today" and, for a trial, what follows and from when ("Then 65.00 EUR monthly,
  first charge on 08.11.2026"). A trial plan carries `starts_on_local`. Without a trial or coupon the line
  stays hidden and the page is unchanged.

### Upgrading

- Requires `goldnead/statamic-offers` ^1.15. No migration. A custom checkout template should print
  `offer:first_payment_local` instead of the offer price as "total today".
- A code typed into the coupon field (not prefilled from a link) still comes off at payment; the page cannot
  know it before the order is placed.

## 1.20.0 — 2026-10-07

### Upgrading

- No migration, no new permission.
- **A funnel with a checkout can only go live when a form step sits before it.** The form step is
  what asks for the email address; without it a payment went through with no buyer, no access grant
  and an invoice with no recipient. Saving as a draft is still possible. A funnel that is already
  live without such a step keeps running, but its checkout now refuses the payment (see Fixed), so
  add a form step before the checkout.
- New strings `checkout_needs_form` and `buyer_email_missing` in `messages.php` (de, en).

### Fixed

- The control panel refuses to publish a funnel whose checkout (offer step) has no enabled form step
  on any path leading to it. Nothing is saved, and the editor shows the reason.
- The checkout refuses to start a payment when the visit has no email address, before any payment is
  created, and tells the visitor that nothing was charged. Declining an offer needs no address.
- CI: the "Built assets are current" check was red on `main`. CI resolves the newest
  `statamic-flow-canvas` (1.6.0), the committed `dist/` had been built against 1.5.0. Rebuilt.

## 1.19.0 — 2026-10-07

### Upgrading

- No migration, no new permission.
- **The order button no longer shows the offer's `button_label`.** If your offers carry wording such
  as "Book package" or "Add to my order", the checkout and upsell buttons now read "Zahlungspflichtig
  bestellen" (en: "Order with obligation to pay"). If you copied `step.antlers.html` into your
  project, make the same change there: the button that pays must say so (§ 312j Abs. 3 BGB).
- Override `order_button` / `order_button_subscription` in your project's language files only with
  wording that is equally unambiguous.

### Fixed

- The checkout button and the upsell/downsell accept button printed the offer's free-text
  `button_label`, which in practice is advertising copy. They now always print the translated,
  legally clear wording. The English default changed from "Order with payment obligation" to
  "Order with obligation to pay".

### Added

- `order_button_subscription` ("Zahlungspflichtig abonnieren" / "Subscribe with obligation to pay"),
  used when every way to pay is an open-ended subscription. A mix of one-off and recurring options
  keeps the general wording, because the radio changes without a reload and the button does not.
- `offer:order_kind` (`order` or `subscription`) in the step context.

## 1.18.0 — 2026-09-24

### Upgrading

- No migration, no new permission.
- **With statamic-webhook-manager 2.10 the seven funnel events appear there as triggers.** Nothing
  to do if you want that. To switch it off, set `statamic-funnels.webhook_manager.enabled` to
  `false` (env `STATAMIC_FUNNELS_WEBHOOK_MANAGER`). Without the webhook manager nothing changes.
- `funnels.form_submitted` sends what the visitor typed to the receiving service. Before you
  point a hook at it, make sure you have a data processing agreement with that service (see
  Added).

### Added

- **Webhook Manager triggers.** With goldnead/statamic-webhook-manager installed, all seven funnel
  events are triggers an outbound webhook can listen to: `funnels.step_entered`,
  `funnels.form_submitted`, `funnels.offer_accepted`, `funnels.offer_declined`,
  `funnels.upsell_declined`, `funnels.completed`, `funnels.funnel_saved` (source type `funnels`,
  labels in German and English). The payload is chosen field by field and documented in the
  README; the visit token never leaves the addon. A hook fires in the brand of the payment, else
  of the request. Optional: nothing of the webhook manager loads without it, proven by a boot test
  in its own process.
- `funnels.form_submitted` sends what the visitor typed (address, phone, VAT id, offer fields); the
  README lists it and says the receiver needs a data processing agreement. Fields named like card
  data or secrets (IBAN, BIC, card, Kredit, CVC, CVV, password, token) are held back.
- Every webhook payload carries a stable `event_id` (`sha1(handle|visit:<id>|step:<key>|…)`, as in
  every suite addon; form submissions counted, not timed), and `occurred_at` is the time of the moment.
  Sent after the transaction commits, never after a rollback; a payment whose brand does not exist
  sends nothing instead of reaching the current brand's hooks.
- Config `statamic-funnels.webhook_manager.enabled` (env `STATAMIC_FUNNELS_WEBHOOK_MANAGER`, default
  `true`).

## 1.17.0 — 2026-09-23

### Upgrading

- **Requires statamic-offers 1.12 and statamic-payments 1.25.** Composer pulls them in with this
  version.
- **Funnel pages now send `Content-Security-Policy: frame-ancestors 'self'`** plus the funnel's
  allowed embedding domains, and remove `X-Frame-Options`. A site that frames a funnel page from
  another domain today has to list that domain on the funnel (*Settings* in the editor). If your
  application or web server sets its own `Content-Security-Policy` or `X-Frame-Options` on the
  funnel routes (`/f/…` by default), it replaces or overrules this header: exempt those routes or
  add to the policy instead of replacing it, or embedding on other sites will not work.
- **Headlines, texts and labels are escaped** (see Changed). A funnel that put HTML into a headline
  or text field now shows it as text; use Markdown instead.
- **Publish the front-end assets again:** `php artisan vendor:publish --tag=statamic-funnels --force`.
  `funnels.js` and `funnels.css` changed and `embed.js` is new; without it bump rules, the embedded
  frame and the in-app notice do not work.
- **If you published the step view** (`--tag=statamic-funnels-views`), publish it again with
  `--force` or merge by hand: an old copy has none of the escaping, consent, captcha or bump rules.
- **New permission `edit funnels tracking code`.** Only roles that have it can edit the tracking
  code; give it to whoever should.
- No migration. Funnel settings are stored in `funnels.meta`.
- The checkout parts that build on sibling addons switch on with their versions: coupons, pay what
  you want and the country question need statamic-offers 1.12; captcha, block list, reminder
  consent and the coupon on the one-click upsell need statamic-payments 1.25. Against older
  versions the checkout behaves as before.

### Changed: output is escaped, Markdown is safe

Headline, text, offer and bump texts, the offer's button label, labels of the field library, the
reminder label and the in-app notice, prices, the withdrawal wording, and every visitor input put
back into a form field (name, address, library fields) are escaped in the shipped template.
Markdown from the Control Panel is rendered by a new modifier `funnels_markdown` (CommonMark with
`html_input: escape`, `allow_unsafe_links: false`): quotes (`>`) and autolinks (`<https://…>`)
work, HTML inside it is shown as text, and `[x](javascript:…)` is no longer a link. This closes a
way around the permission *Edit tracking code*; only the tracking slots output code unescaped.
**Behaviour change:** a funnel that put HTML into a headline or text field now shows it literally.

### Changed: checkout texts say "Sie"

Checkout texts address the buyer formally, like the rest of the suite. If you override the
package's translations, check your copies.

### Added: bump rules (F1)

Per checkout step and bump: only with some pricing options, only together with another bump,
preselected, and shown to everyone, hidden from returning customers or shown only to them. The page
shows and hides live (`funnels.js`); the server applies the same rules to the order.

### Added: split tests with a goal and an automatic winner (F2)

`split_goal` (`continue`, `purchase`, `upsell`, `revenue`), `split_auto`, `split_min_visits`. The
winner is picked at 95 % confidence (z-test for rates, Welch test for revenue per visit) and stored
in `funnels.meta.split_winners`; new visitors then only see it. The editor shows goal, figures,
confidence and winner, and the progress to the sample (51/100) until the test is decided.

A test decides once, on a fixed sample: at least 100 visits per version and a day after the last
of them. "No difference" is recorded too. Deciding on every look found false winners in about a
third of A/A tests.

### Added: in-app browser notice (F3)

Instagram, Facebook, TikTok, LinkedIn, Threads, Pinterest and Snapchat are recognised from the user
agent; the page says to open it in the real browser, with *Copy link* and, on Android, a Chrome
link (and a text without Apple Pay). Per funnel off or reworded; `in_app_browser.enabled` switches
it off everywhere.

### Added: popup and inline embedding on other sites (F4)

`embed.js` opens a funnel as a popup (`data-funnel-popup`) or embeds it (`data-funnel-embed`). Every
funnel page now sends `Content-Security-Policy: frame-ancestors 'self'` plus the funnel's allowed
domains, and removes `X-Frame-Options`. **A site that frames a funnel page from another domain today
has to list that domain on the funnel.** Inside a foreign frame the walk travels signed in links and
forms (`embed.link_minutes`), a new route `statamic-funnels.advance-embed` accepts posts without a
CSRF token from this site's own origin only (on Laravel 13 it also excludes
`PreventRequestForgery`), and the order button leaves the frame for the provider. The frame height
counts margins and is sent again after a bump shows or hides.

How a walk stays with the right visitor:

- A signed walk in the address (`?w=`) counts only inside a frame (`embed=1` and
  `Sec-Fetch-Dest: iframe`); without `Sec-Fetch-Dest` it is refused. A frame never writes a
  cookie, and an existing cookie is never overwritten, so a link carrying somebody else's walk
  cannot put a visitor into the sender's visit.
- Inside a frame the walk is removed from the address before any script runs, so a pixel cannot
  send it along. No fixed consent banner inside a frame.
- The way back from the provider uses a one-time token bound to the payment, removed from the
  address by a redirect, and bound to the browser that ordered by a short-lived cookie: a return
  link opened in another browser does not get the visit.
- Known limits (Safari before 16.4, switching to a banking app) are in the README.

### Added: statamic-offers 1.12 at the checkout (F5)

Coupon from the link (`?coupon=`, remembered on the walk, funnel-wide codes carried on), pay what you
want with an amount field, the country question for offers with a country rule, the thank-you line by
amount, and the coupon terms for follow-up payments in `meta.coupon` of the first payment. A refused
payment gives the coupon's use back. All guarded: against offers 1.11 the checkout is unchanged.

- A typed coupon that does not apply refuses the order with the reason at the field instead of
  charging the full price. After a refused coupon the chosen pricing option, its bumps, the
  country, the amount and the code stay in the form. The price at the top follows the chosen
  pricing option; the coupon field is full width on narrow screens.
- A funnel-wide coupon also applies to the one-click upsell (statamic-payments 1.25); a refused or
  failing one-click gives the coupon's use back before the checkout takes over.

### Added: tracking code and Meta pixel with Conversions API (F6, F7)

Head code, purchase code (once per paid purchase, with `{amount}`, `{currency}`, `{order_id}`) and a
Meta pixel per funnel, a purchase code per checkout step. Only with consent: parked under the
statamic-consent service `tracking.consent_service`, or `tracking.without_consent_addon`. With
`FUNNELS_META_CAPI_TOKEN` PageView, InitiateCheckout and Purchase also go from the server (Purchase on
`PaymentPaid`), queued, with the pixel's event ID.

The shipped template is a whole document with viewport and, with statamic-consent, its script and
banner, so parked code actually starts. Each code names its consent service, and the editor warns
when that service is missing from the consent config. Meta Purchase also fires for an earlier
purchase of the same walk (`meta.funnel_visit_id` on the payment). Editing tracking code needs the
new permission *Edit tracking code* (`edit funnels tracking code`).

### Added: captcha, block list and reminder consent from statamic-payments (P7, P8)

The checkout renders the payments captcha widget; a checkout refused at the door names the reason
(captcha, too many attempts, general for the block list) in payments' own sentence
(`Checkout::refusal()`, `CheckoutBlocked::$message`). With abandonment reminders on and
`capture = consent`, the checkout asks with its own box and passes `meta.reminder_consent`.

### Added: `UpsellDeclined` event

`Goldnead\StatamicFunnels\Events\UpsellDeclined(visit, step, offerHandle, payment)`: a "no" on an
offer after a paid purchase in the same walk. Next to `FunnelOfferDeclined`, which fires on every no.
Declining the same offer twice records and announces one decline, not two.

### Added: funnel settings in the editor

*Settings* opens a stack for the in-app notice, embedding and tracking; saved with the graph into
`funnels.meta.settings`. Four new operator settings (in-app notice, link lifetime, consent service,
behaviour without the consent addon).

### Fixed: the checkout shows the consent text of the brand that sells

On a multi-brand install the page drew the withdrawal wording under the request's brand and the
order compared it under the offer's brand, so every order of an offer of a second brand with its own
text ended in "the terms have changed". The checkout page now renders under the offer's brand.

### Fixed: a capture step says why it did not go on

Validation errors of form steps were never shown on the shipped template. They are now, above the
form.

### Fixed: a provider failure at checkout no longer ends on an error page

The buyer gets the checkout back with a sentence; the reason is logged.

### Fixed: a country field is always checked as a country

A billing field with the key `country` is validated as a two-letter country code, whatever type the
field library gives it. Before, "12" passed and the checkout ended with an error when the payment
was created.

### Fixed: the saved-card sentence names the card just entered

The German text for an unnamed saved card now says "das Sie eben angegeben haben".

## 1.16.0 — 2026-09-22

### Fixed: the node library's tab bar scrolls, and now shows that it does

Comes through `goldnead/statamic-flow-canvas`, which both flow editors share. Statamic's
`TabList` is a flex row with neither `overflow-x` nor `flex-wrap`, so in a 272px column the
last group sat past the edge with no way to reach it. The bar now scrolls horizontally and
carries a soft edge that appears on the side there is more to see and disappears at either end.

The rebuilt bundle is part of this release. It has to be: the shared component's styles are
compiled by *this* package's Vite, not by flow-canvas, and until 2026-09-22 they were written
as Tailwind utilities that this build never generated, because its `@source` only scans
`resources/js` of this repo. They are plain CSS in a scoped block now. See
`goldnead/statamic-flow-canvas` 1.5.0 for the full account.

### Fixed: the funnel editor uses the whole window width

Statamic wraps every CP page in `[data-max-width-wrapper]` with `max-width: 85rem` (1360px).
That is right for reading matter and wrong for a canvas: on a 1920px window the funnel graph sat
in a 1360px column with more than 500px of empty gutter on either side. This editor never opted
out of the cap — neither the marker attribute nor the rule existed here.

Both now do. The editor's root carries `data-flow-full-bleed`, and `resources/css/cp.css` lifts
the cap for exactly the page that carries it. Measured in the running CP at viewport 1920:
before `max-width: 1360px`, width 1360px; after `max-width: none`, width 1622px. Nothing below
1360px changes, because there the cap never applied.

The rule sits **unlayered** on purpose, and it has to. Measured on 22.09.2026, the CP's
cascade-layer order (first mention wins) is `properties > base > addon-theme > addon-utilities >
components > utilities > ui > ui-states > theme`: `addon-utilities` comes *before* `utilities`,
so a rule in that layer loses to Statamic's `max-w-page` no matter how specific it is. That is
also why the rule cannot live once in the shared `@goldnead/flow-canvas/canvas.css` — this addon
imports that file from inside its own `addon-utilities` block, which would re-layer it. The
identical block in `statamic-automations` is a deliberate duplicate, not an oversight.

## 1.15.2 — 2026-09-09

### Fixed: a purchase belongs to the brand that sells it, not to whoever reads the page

On a multi-brand install every funnel purchase was stamped with the **default** brand — no matter
which brand's offer was bought. Measured in the demo on 09.09.2026: three purchases from three
brands, three payments, all three on brand 1. The invoice series, the sender address and the
withdrawal wording on each of them belonged to a brand that had sold nothing.

The cause is not in the stamping but in the URL. A funnel walks under `/f/<handle>`, which carries
neither the path segment nor the host that `statamic-brand-context` reads a request's brand from, so
the request fell back to the default brand and said so in the log, once per checkout. Everything
downstream then did exactly what it was told.

The offer step now makes the offer's brand the current one before it builds the basket, so the
payment, its lines, an agreement and later the invoice are all created under it — rather than
created wrong and repaired afterwards.

Two edges, both of which now say something. An offer whose brand has been deleted — there is no
foreign key on `offers.brand_id`, so this is reachable — is not sold at all, because a payment on
the default brand is the very thing this change exists to prevent, only unnoticed. And an offer that
belongs to no brand may still be sold, but the log says so, because a zero is not an answer and the
old behaviour should not return in silence.

A test per entry — checkout, webhook, follow-up — sets a *foreign* brand as the current one and
still reads the selling brand off the payment.

`goldnead/statamic-offers` rises from `^1.10.1` to `^1.11.1`, and not merely because it is newer:
`offers.brand_id` does not exist before 1.11.0, and only 1.11.1 stamps it on the model rather than in
the Control Panel alone. Under the old constraint this fix would resolve, install and do nothing —
the same silence it was written against.

## 1.15.1 — 2026-09-08

### Fixed: the pricing options and the error box are drawn

Both blocks shipped with class names and no rules, so on a page that loads the shipped stylesheet
they rendered as raw browser chrome — a default fieldset border around the one decision on the page
that is not optional, with its legend sitting on that line — while every block around them was
styled. The choice of price now reads as what it is: a quiet label, one row per option, the name in
bold and the amount beside it in the muted voice the rest of the card uses.

Deliberately lighter than the tick-boxes below it, which is the other way round from how the two sit
in the markup. A bump is a small extra and gets a frame so it is told apart from the order; picking a
price *is* the order, and framing it puts a second box inside the card.

### Added: a test that the checkout actually prints the trial

The template referenced `plan:trial_days` and nothing proved the key ever arrived — the same shape as
the bug above it, where a template referenced errors that were never passed in. A trial is part of
the price statement (§ 312j Abs. 2 BGB), so it gets an assertion on the rendered page rather than on
the catalogue alone.

## 1.15.0 — 2026-09-08

### Added: the buyer picks how to pay, at the checkout

An offer that carries `pricing_options` (statamic-offers 1.10.0) now shows them at the checkout as a
radio group — one row per way to pay, with the amount and, where there is a rhythm, how often and
what it comes to in total. Until now a funnel step could only offer one price, and the only way to
show somebody two was to make them decline the first.

The chosen key travels through `AdvanceController::offer()` into the handle the payment is built
from (`offer:choiraccelerator:raten3`), so everything downstream — the plan, the payment methods, the
invoice line — reads it off the catalogue exactly as it always did.

Three refusals rather than three silent fallbacks. A key the offer does not carry, no key at all
while the offer lists some, and a key posted at an offer that lists none: each sends the buyer back
with a message instead of charging the base price. All three are the same form arriving stale, and
"then just the full price" would be a charge for an amount nobody clicked.

Where the chosen option carries a rhythm, the one-click path over a saved card stays closed — it
charges once and cannot open an agreement — and the checkout offers only the payment methods that
can leave a mandate behind (statamic-payments).

The bundled `step.antlers.html` renders the group. A site with its own checkout template adds it from
`offer:pricing_options`; without the block the page keeps working and shows the offer's own price.

### Fixed: a refused order says why

The shipped checkout never rendered errors, so every refusal landed on a page that stayed silent —
an expired countdown, an offer that stopped being sellable, a stale consent text, and now a missing
or unknown way to pay. The buyer pressed "order", came back to the same page and saw no reason,
which from the outside is indistinguishable from a broken button.

The controller hands the messages to the template explicitly, for the same reason `csrf_field` is
handed over next to it: a hand-built `view()` does not run Statamic's cascade, and Laravel's
`$errors` is a `ViewErrorBag` that Antlers cannot loop over.

## 1.14.0 — 2026-09-08

### The funnels utility no longer answers HTTP 500 when its tables are missing

The utility registers itself with the addon, so its nav entry stands there before anybody has run
`php artisan migrate`. The click then ran `Funnel::query()->withCount(...)` against tables that were
never created and answered HTTP 500. Missing migrations are an unfinished setup, not a defect, and
they owe the reader a sentence.

The page now checks `funnels`, `funnel_steps` and `funnel_visits` before the first query and renders
an empty state that names the missing tables and says to run `php artisan migrate`. Offers and
payments are not counted in: the list shows title, status and its two numbers, nothing out of a
sibling addon. The reason is written to the log as well, so an installation cannot look finished
while it never works.

## 1.13.0 — 2026-09-07

**The checkout page is now told in which rhythm the buyer pays.** 1.12.0 booked instalment
purchases correctly — but the page above it still knew nothing about them, and a template can
only print what it is told. On adriangoldner.com the hard-wired line **“One-off · no
subscription”** therefore sat above a contract over three instalments.

That is not a label but a mandatory disclosure: § 312j Abs. 2 BGB wants the total price and the
term immediately above the order button. A buyer who reads “520 €, one-off” and owes 1,560 € has
not read what he is buying.

The step now hands the template `offer:plan`, or `null`:

| Key | Meaning |
|---|---|
| `interval` | as the provider writes it, “1 month” |
| `interval_label` | in words, “monthly” — translated, otherwise passed through unchanged |
| `times` | how many payments in total, `null` for a subscription without an end |
| `times_remaining` | how many are still to come after today's |
| `total` / `total_local` | the total price, machine-readable and for humans |
| `trial_days` | trial period, if one is running |

What is asked is the **catalogue**, not the offer: that is where the payment fetches its price,
and a page naming a rhythm other than the one being charged would be exactly the error this
disclosure is meant to prevent. For a subscription without an end no total is given — it is
only settled once it is cancelled.

### The test that skipped itself

`PriceReadsAsGermanTest` bailed out when `ext-intl` was missing. That is precisely the
environment running on adriangoldner.com, and the checkout there read “520.00 €”. The fallback
in `statamic-offers` 1.8.2 now knows the common notations itself, so nothing is skipped here any
more: the test has to bite exactly where it used to stay silent.

## 1.12.0 — 2026-09-07

**An instalment offer in the checkout was charged once and counted as paid.** The failure looked
like a sale, which is the worst form of it: with “3 × 520 €” exactly 520 € moved, access was
granted in full, and the two missing instalments turned up nowhere. No error message, no open
receivable, no log entry.

The cause was not in the catalogue. `statamic-offers` 1.8.0 hands out an offer's plan correctly;
the checkout simply never asked for it. `AdvanceController::offer()` called `Checkout::start()`,
which knows nothing about payment rhythms — and the intent from which the webhook later builds a
subscription agreement cannot be attached by a calling route either
(`PaymentDetails::RESERVED_META`).

If the offer carries an `interval`, the purchase now goes through `Subscriptions::start()` (new
in payments 1.20.0: it takes a cart, not just a handle). The cart travels along; the follow-up
charges debit only the offer's amount, so an order bump next to it is bought once and not again
with every instalment.

Two edges belong to this:

- **The one-click path over the saved card does not apply to instalments.** `FollowUp::accept()`
  charges once and creates no agreement — it would be the same silent failure again, one method
  further up. The buyer enters their details one more time here; that is the price for the
  agreement actually coming into existence.
- **If the installation cannot do agreements** (no subscription-capable provider, or mandates
  switched off), the instalment option is refused rather than charged once. Someone who read
  “3 × 520 €” and paid 520 € once has not bought the same thing.

### The test double could do less than the provider

The same story twice, both fixed here. `Tests\Support\FakeGateway` was only a `FollowUpGateway` —
`Subscriptions::available()` therefore returned false, and the whole instalment branch was
unreachable from any test in this package, while Mollie walks it in production. And `markPaid()`
returned no mandate although Mollie creates one on a first payment; since payments 1.19
`SavedCard` names the card digits only when a mandate is on the row.

### Version constraints raised

`statamic-offers` from `^1.2` to `^1.8`, `statamic-payments` from `^1.17.1` to `^1.20`. The old
constraint was not merely too low, it falsified the tests: `CheckoutOrderTest` ran against a
vendored offers 1.2.0 and claimed that an offer without a withdrawal notice
(Widerrufsbelehrung) of its own shows none. Since offers 1.6.0 the configuration carries a
statutory default notice, and on adriangoldner.com it has been in the checkout for weeks. The
test now measures what actually ships. **Nothing changes about the order above the order
button** — the guard for that stands unchanged.

Along with it, an ignore entry in `phpstan.neon` was removed whose finding has not existed since
“a step's page selection is Statamic's entries fieldtype”.

## 1.11.0 — 2026-09-05

### The funnel index is a Statamic table (F24)

Adrian on 03.09.2026: “this should be a typical Statamic table too, not like this.” The list was
a stacked, hand-built set of cards: no column headers, no sorting, no multiple selection, no row
menu, and seven funnels filled the screen. It now runs on core's `<Listing>` in client-side mode
(`:items`), with the columns Title (handle underneath), Status, Steps and Visits. Sorting works
from every column header and really takes effect, because the raw data is already on the page.

The file's header comment justified the hand-built version by calling a `Listing` “scaffolding
around six rows”. That held for the server-driven mode with paging, saved views and column
preferences — not for `:items`, which brings exactly the table and demands none of it.

### Deleting is an action, not a button of its own

“Edit” and the public link sit in the row's “…” menu. Deleting comes from a real Statamic action
(`statamic_funnels_delete_funnel`) through an `ActionController`. The same code therefore serves
one row and twenty selected ones: the multiple selection is not a checkbox column without effect
but really clears up, and confirmation, refusal and message come from the Control Panel instead
of from a replica inside the addon.

The delete route `DELETE /cp/utilities/funnels/{funnel}` and the addon's own confirmation dialog
are gone; anyone who called them directly now uses `POST /cp/utilities/funnels/actions`.

## 1.10.0 — 2026-09-05

Three findings from Adrian's walkthrough on 03.09.2026.

### Funnels in the sales section of the sidebar (F36)

The screen is registered as a Statamic utility and therefore sat under “Utilities”, between
Cache and PHP Info. It now hangs in the sales section that `statamic-payments` names with
`Cp\SuiteNav::section()`: the same section as Payments, Offers and Products, because Statamic
does not translate section names and two spellings would produce two half-filled sections. Route
and permission stay; the entry under “Utilities” is unhooked, otherwise the screen would appear
twice.

`Cp\SuiteNav` only exists from `goldnead/statamic-payments` 1.18.0 on, while the constraint still
allows `^1.17.1`. The call therefore sits behind `class_exists()`, as in `statamic-booking`: with
an older payments the screen gets a section of its own, “Funnels”, instead of a
`Class not found` while the whole CP navigation is being built. The shared sales section exists
from payments 1.18.0.

### Fixed — exactly one entry step (F27)

A funnel has exactly one entry step. Until now the editor allowed a second one, and which of them
counted was decided silently by row order: `entryStep()` takes the first node of type `entry`.
Three places, because one is not enough:

- The validation in `update()` rejects a second entry step and saves nothing.
- The `kinds` descriptor carries `unique`, which the shared library in `flow-canvas` has long
  evaluated: when appending, unique kinds drop out; when replacing, only they remain. The field
  had simply never been set here.
- The “Entry” tab disappears as soon as one exists, instead of standing there with a 0. When
  replacing, it stays visible.

### Fixed — A/B fields only when the test is switched on (F25)

The three variant fields carry `visible_when` on `split_share`, the test's switch (empty means no
test, see `Support\Split::share()`). Only the display is hidden, never the value.

Internally: `StepStats` reads the aggregate column `visitors` through `getAttribute()` instead of
as a property. No behavioural difference, one PHPStan finding fewer. PHPStan now runs without a
finding: `treatPhpDocTypesAsCertain: false` as in the suite's other addons, plus two
`ignoreErrors` for `QueryBuilder::whereIn()` and `Entry::in()`, which Statamic 6 does not declare
in its contracts although every implementation carries them.
`tests/Fakes/insights-table-metric.php` brought up to insights 1.2.1 (`bucketed()` sorts the
buckets explicitly).

## 1.9.1 — 2026-09-02

### Fixed — the one-click notice was missing for exactly the first-time buyer

After the return from the payment provider the upsell step renders before the webhook has set the
payment to `paid` — in the purchase test on 02.09.2026 less than a second lay between the two. In
that second `FollowUp::eligible()` held the preceding payment to be unpaid, and the page said
nothing about the saved card. Only a reload brought the sentence. In the live version this
affects **every** first-time buyer.

The missing sentence is not the worst of it: by the time of the click the webhook has arrived,
the action takes the one-click path, and something is charged that the page never announced.

`SavedCard` therefore separates the two questions it used to answer as one. The **action** still
asks `FollowUp::eligible()`, `isPaid()` included. The **announcement** hangs on the mandate:
`customer_reference` is written before the jump to the provider, in the same block that sets
`sequenceType: first` — so on the return the column is filled, entirely without a query back to
the provider. If the four digits are still missing in that second, `saved_card_unnamed` takes
over.

The remaining direction of error is the harmless one: announced, still not paid at the moment of
the click, therefore the ordinary checkout instead of one click. An inconvenience, not a charge.
Nothing at all is announced from a failed, expired or cancelled payment.

### Fixed — “from your  •••• 9996”

The card sentence hung on the four digits alone. If the provider names the digits but not the
brand — the normal case with wallet payments — a gap appeared in the middle of the sentence. Now
three cases: brand and digits, digits only (new key `saved_card_digits`), neither of the two. It
is said in all three, only with fewer details.

### Fixed — `payment_items.offer` on the upsell

The one-click path now passes `offer_handles` to `FollowUp::accept()`, the way the checkout path
receives it through the catalogue. Without that the column stayed empty on exactly the upsell
row, and the upsell report in `statamic-insights` attributed the revenue to no offer.

**The dependency therefore rises to `goldnead/statamic-payments: ^1.17.1`.** That is not
convenience but necessity. `PaymentDetails::ALLOWED` only knows `offer_handles` from 1.17.0 on,
and `FollowUp::accept()` calls `PaymentDetails::from()` as its first line — against 1.16 the
one-click purchase therefore ended in an uncaught `InvalidArgumentException` on a public POST
route. Against 1.17.0 the key is accepted but not written; the column would stay silently empty.
Only 1.17.1 does both.

### Fixed — what the visitor types arrived raw in the mail's HTML

Up to 2.2.x `statamic-email-templates` inserted every value unchanged, and this addon handed it
`visitor.name` and `contact.*` straight from the form. A name with markup in it therefore became
markup in a mail. From email-templates 2.3.0 the sibling escapes on its own; without the
adjustment here that would have turned into the opposite error — doubly escaped order lines and
an `&amp;` in the subject line.

Three changes that belong together:

- **The body is escaped, the subject is not.** `FunnelMailRenderer::render()` calls the merge
  with escaping for the HTML body and without it for the subject line. A subject is not HTML;
  there `Müller &amp; Söhne` would be visible damage rather than protection.
- **`order.lines` stays markup, declared rather than tolerated.** The value is built here from
  `e()`-escaped parts with `<br>` between them and passed as raw per call through the new `raw`
  parameter of `MergeVariables::apply()` (`FunnelMailRenderer::RAW_VARIABLES`). The route “no
  markup in the value at all” fails on the substance: `MergeVariables` knows only flat scalars
  and no loop, and in an HTML mail only markup separates lines — a `\n` collapses when rendered.
  The key therefore explicitly does **not** belong in `MergeVariables::RAW_VARIABLES`, where it
  would be raw for every consumer of the sibling.
- **Older siblings stay runnable.** `MailTemplates::merge()` passes the new arguments
  positionally, not by name: against 2.2.x PHP silently ignores additional positional arguments,
  whereas an unknown named argument would be a fatal in the middle of a send.

### Fixed — the test fake stayed green whatever the sibling did

`tests/Fakes/email-templates-facade.php` defines a `MergeVariables` of its own when the real
class is missing — and in this suite it always is. The copy lagged behind, so the suite would
never have seen the error above. The fake is now brought up to the real class's signature and
behaviour (`$escape`, `$raw`, `RAW_VARIABLES`), with a note that it has to be kept in step. Plus
a test that pins exactly the three properties: the name from the form escaped, order lines with
an intact `<br>` and escaped exactly once, the subject raw.

## 1.9.0 — 2026-09-02

### One image per page on the canvas

After saving, every **page** step is photographed, and the card on the canvas shows the image as
a 16:10 tile above the title. The graph becomes a map: you recognise a station by what its page
looks like, not only by its name. Mail nodes get no image, they have no page.

- The photo is taken **not when the editor loads** but in a job (`RenderStepThumbnail`, queued,
  unique per step until it starts; on the `sync` queue after the response) after saving. It loads
  the page through the same preview route as the preview panel, with a `PreviewToken` that is
  deleted again after the photo, and writes nothing: no visit, no event, no impression.
- A step is only photographed again when something about it has changed (a fingerprint of type,
  label, slug and configuration). `php please funnels:thumbnails {funnel?} {--force}` renders
  afterwards, for instance after a change to the entry behind a page.
- Stored on `thumbnails.disk` (default `public`) under `funnels/thumbs/<funnel>/<node_key>-<hmac>.png`
  (16 hex characters of HMAC under `APP_KEY`, so that a draft's images cannot be guessed from the
  editor URLs),
  with the path and `rendered_at` in `funnel_steps.config['thumbnail']`. The key belongs to the
  server: a second save before a reload does not throw the image away. A deleted step takes its
  image with it, a deleted funnel its folder.
- **The renderer sits behind a contract** (`Contracts\ThumbnailRenderer`). Browsershot when
  `spatie/browsershot` is installed **and** a Chromium is found (on `PATH`, in the usual Mac
  paths, or under `thumbnails.chrome_path`). Otherwise a `NullRenderer` that does nothing and
  says so once per process as a `notice`. Without a renderer: **no grey placeholder**, the cards
  look as they did before, and the editor's sidebar quietly says “thumbnails need Chromium (see
  the docs)”.
- **No cookie banner in the image.** The browser sets `thumbnails.cookies` (`name => value`)
  before loading; left empty and with `goldnead/statamic-consent` installed, that addon's consent
  cookie travels along with every service granted, in the format of its script
  (`{ v, granted, ts, how, id }`, URL-encoded). `thumbnails.hide_selectors` hides selectors
  before the photo, for a banner that no cookie quiets. Otherwise every tile shows the same
  banner, and a map on which every station looks alike is not one.
- Config `thumbnails`: `enabled`, `disk`, `width`, `height`, `chrome_path`, `cookies`,
  `hide_selectors`.
- Requires `goldnead/statamic-flow-canvas` ^1.3, which gives the nodes the `thumbnail` field.

## 1.8.0 — 2026-09-02

### Mail nodes on the canvas

A new node `mail` that **hangs on an output and is never entered**. One rule: the mail goes out
when the visit takes the output it hangs on — `default` means continued (page) or submitted
(form), `accepted` means paid (only via webhook), `declined` means declined. The completion has
no output; “the walk is over” is the output that leads there. The walk passes the mail by —
`nextStep()` skips it, the stepper does not count it as a station, and neither does the drop-off
statistic.

The template comes from `statamic-email-templates`, the delay is a queue delay (no second
scheduler, no forced dependency on `statamic-automations`; the reasoning is in the README), and
the recipient is the visit or a fixed address. Once per visit and node, enforced by a unique
index. Every mail leaves a row in `funnel_mail_deliveries` (triggered / delivered / failed with a
reason), and the editor shows the three figures on the node. Preview: the stepper puts the mail
directly behind its step, and the iframe shows the rendered mail with sample data
(`GET /f/{funnel}/_preview-mail/{node}?token=…`).

New event `FunnelOfferDeclined`. The inspector shows “attach mail” per output and, where nothing
continues yet, “attach step” — the canvas's “+” only exists on outputs without an edge. A node
chosen through the “+” of an existing edge is now inserted between the two (before, it stayed
unconnected); a mail there attaches itself as a branch on the same output.

### Purchase and newsletter kept apart

The capture step gains a newsletter checkbox under the email field (`newsletter`: no checkbox /
offer the checkbox, never pre-ticked; `newsletter_label` configurable). The visit carries
`meta['newsletter']` with the timestamp and the wording that was shown; a later step does not
turn a “yes” into a “no”. Towards LeadHub: the address becomes a contact **without** consent,
only the checkbox sets it (through `ContactResolver`, because `ingest()`/`create()`/`update()`
know nothing about consent), and a purchase carries the tag `kunde` — a new listener
`TagBuyerInLeadHub` on `FunnelOfferAccepted`. In passing: `LeadHubBridge::capture()` passed the
name under `name`, which `SourceEvent` does not read at all; now under `contact.full_name`.

### Account step after the purchase

A new page node `account`: shows the visit's email address (not editable), asks for a name and a
password (min. 8, repeated), creates the Statamic user or updates the one with that address —
never a duplicate — logs them in (`login_after`) and moves on. “Later” continues without an
account if `optional` allows it (default: yes). Without an address on the visit there is no
account, and a foreign browser gets a 403 as at every step. No mailing of its own.

Side finding: `FunnelWalk` read the request from the constructor. Laravel holds the controller
instance on the route object; if the same route object serves a second request (test suite,
Octane), the captured request carried the first visitor's cookie into the second visitor's walk.
The current request is now read instead.

### The capture step reads the field library

`billing` has a fourth level, `offer`: the fields follow from `Offer::checkoutFields()` of the
next offer behind the step (forwards through the graph, past pages and mails), with labels,
types, options and required flags from `Offers::fieldLibrary()`. Validation comes dynamically
from the library, storage is 1:1 in `visit.meta['billing']`. If the library or the offer is
missing, the step behaves like `minimal` and writes that to the log. Both methods only behind
`method_exists`; tests run through resolver fakes until the installed offers has them.

### Consent, withdrawal and access window on the payment

`confirmed` was examined and discarded. The time and wording of the consent now go onto the
payment (§ 356 Abs. 5 BGB): as `consent_at`/`consent_text` if the installed payments knows those
keys, otherwise under `meta['consent']`. The wording comes from `Offer::withdrawalTerms()` with
the version in square brackets (fallback: the language file), and with a VAT ID in the billing
details the B2B text. The checkout page shows the short withdrawal notice above the button,
sends the wording it showed back as `consent_text`, and the server rejects a differing version
(“please reload the page”). The terms are frozen under `meta['withdrawal']`, the access window
(`Offer::accessWindow()`) under `meta['access']`. Both purchase paths, checkout and saved card.
Older neighbours without these methods: nothing thrown, left out.

## 1.7.0 — 2026-09-01

Added after the fact: version 1.7.0 shipped without an entry. It brought the **billing details**
to the capture step (`billing` minimal / name / full, the address lands on the payment as
`meta.address` so that an invoice is created above 250 €) and the **order summary** to the
thank-you page (`order` with line items, total, reference).

## 1.6.1 — 2026-09-01

Wording of the card notice. “from your Mastercard ending 9996” read on the page like an amount of
money; it now says “from your Mastercard •••• 9996”. Text only, no behaviour.

## 1.6.0 — 2026-09-01

### The second person at the same computer paid on the first one's card

A funnel visit hangs on a cookie with a thirty-day lifetime. Anyone who walked the same funnel a
second time — same machine, different person, different address — got no card form any more:
`AdvanceController` found the first walk's payment on the visit, took that for “the same buyer is
taking something else” and let the stored mandate be charged. In the process `FollowUp`
overwrote the freshly entered address with the old one. Access, invoice and confirmation mail ran
to the first buyer; the second person had paid and received nothing. Reproduced on a staging
installation on 31.08.2026, with a real payment.

Two places, the same wrong assumption that a device is a person:

- **The saved card.** New in `Support\SavedCard`, and in *one* place because two need it: the
  page that has to say so beforehand, and the action that does it afterwards. It asks
  `FollowUp::eligible($payment, $visit->email)` — that needs `goldnead/statamic-payments ^1.16`,
  hence the raised requirement.
- **The memory of the purchase.** If the capture step enters a different address than a moment
  ago, the walk starts over: `payment_id` and `meta['payments']` are dropped. Without that the
  error would merely have moved — instead of charging a stranger's card, `pendingPaymentFor()`
  would have taken the first buyer's long-paid purchase for this one and waved the second person
  through **without any payment at all**.

Nothing changes for the genuine repeat buyer: same address, same one-click upsell.

### The page now says what it charges

The offer step gains `funnel:saved_card` with `last4` and `label`, filled from
`payments.card_last4` / `card_label` (new in payments 1.16). The shipped view writes the sentence
immediately above the order button — § 312j Abs. 3 BGB wants the essential details exactly there,
and the payment method is one of them. New language keys `saved_card_named` and
`saved_card_unnamed`; without card details (bank transfer, older records) the sentence stands
without the four digits rather than being missing. Anyone writing their own view has to output
`saved_card` themselves.

### Tested

`tests/Feature/SavedCardTest.php`, and the test double `FakeGateway` can now follow up — until
this point the whole branch was unreachable from this package's tests, which is the reason the
error got as far as a real payment.

## 1.5.1 — 2026-08-30

### Fixed — the preview in the Control Panel always ran into a CSRF error

`PreviewPanel` took the CSRF token from `<meta name="csrf-token">`. **Statamic 6's Control Panel
does not render that tag** — the token sits in the JS configuration the layout writes out
(`Statamic.$config`, `StatamicConfig.csrfToken`). So an empty string was read, and every preview
call came back as *CSRF token mismatch*. The preview was therefore never usable on any
installation.

It went unnoticed because the preview's feature tests run in Laravel's test environment, where
the CSRF check is switched off: the endpoint was fine the whole time, only the call from the
browser never arrived. `statamic-marketing` has always read the same token through
`Statamic.$config`; that is now the first route here as well, with the meta tag as the last
fallback.

## 1.5.0 — 2026-08-29

### Added: this addon's figures appear in Insights

From 1.1.0 `statamic-insights` is no longer a revenue report but the family's reporting layer: an
addon registers what it can count and gets the period, the comparison against the period before,
the chart, the breakdowns and two finished screens in return.

The coupling is optional in **both** directions. Without Insights nothing here is missing;
without this addon only its own group is missing over there. `suggest`, never `require`.

Every figure follows the contract's house rules: **null is not zero** (a rate with no denominator
has no answer and does not print 0 %), `available()` decides existence and never the data, gaps
in a series are filled by Insights rather than by the metric, and a filter a metric does not
understand is ignored rather than fatal.

Four figures: entries, completions, completion rate, and time to completion.

None of the five tables carries a brand column — checked against the migrations rather than
assumed — so there is nothing to narrow here.

## 1.4.0 — 2026-08-26

### Fixed — an empty split share secretly started a test

`Split::share()` returned **50** for an empty share field. The README and the field help both say
that an empty field means no test.

So anyone who wrote a B variant and left the share for later — the most obvious way to use it —
sent **half of all visitors** onto a version they believed to be unpublished, from the moment
they saved. Nothing on the screen contradicted them, and the numbers came back looking like an
intended experiment.

Empty now means off. The alternative would have been to make the field required as soon as a
variant has content; “off” is the less surprising answer. A half-finished configuration should do
nothing, not something.

What does not change: a share someone typed keeps running — pinned in a test of its own, because
a fix that switched off configured tests as well would be worthless.

## 1.3.1

### Fixed

- **No funnel was walkable. Every step answered 419 Page Expired.** The step renderer used a plain
  Laravel `view()`, which does not run Statamic's cascade — and the cascade is where `csrf_field`
  comes from. So the four `{{ csrf_field }}` in the shipped template rendered to an empty string,
  every form posted without a token, and Laravel rejected it. The addon's core function, walking a
  funnel, did not work at all.

  It survived because the suite posted to the advance route directly with a hand-made session, which
  proves the route and says nothing about the page. `tests/Feature/AFunnelIsWalkableTest.php` now
  reads the token off the rendered page and posts it back, the way a browser does — the two halves
  are finally joined up.

  Verified on a running installation afterwards: entry → capture → offer → decline → next step, all
  302s.

## 1.3.0

### What's fixed

- **The offer page printed the price in English.** `1249.50` on a German site is not a badly styled
  number, it is a different one: in German the dot groups thousands. The step now carries both
  shapes — `amount_local` for the page, `amount` unchanged for anything that parses — and the
  bundled template uses the readable one. Requires `goldnead/statamic-offers` 1.2.

## 1.2.0 — 2026-08-25

### A deadline that is real

- **Countdown on an offer step**, enforced on the server. Past it the step refuses to be accepted,
  whatever a stale tab still shows. `fixed` is one moment for everybody; `rolling` is a window per
  visitor, written to their walk on first sight so a reload does not extend it.
- Declining still works after the deadline. A closed offer is not a closed funnel.
- An unreadable date is treated as **no** deadline rather than one that has passed: a typo in the
  Control Panel should leave an offer buyable, not close it for everybody.
- The shipped page ticks it with `funnels.js` — no build step, no dependency, and loaded only on a
  step that has a clock.

### Testing two versions

- **Split test per step.** A share for B and only the fields B changes. Stable per visitor,
  decided from the walk token and the step key, and **recorded onto the arrival** so the drop-off
  numbers can be read per version.
- The result shows in the editor beside the fields that configure it.
- A share of 0 or 100, or a B with nothing different in it, is not a test and is not recorded as one.

## 1.1.0 — 2026-08-25

### Landing pages come from Statamic, not from here

- **A step can point at an entry.** Then that entry *is* the page: its own template, its own layout,
  the site's own page builder. Delivered through Statamic's `DataResponse`, so password protection,
  private entries and the entry's `redirect` field keep working.
- The funnel's context lives under **one** key, `funnel`. It used to be spread flat, and Statamic
  merges view data *over* an entry's fields — a step handing over `body` blanked the `body` of the
  page it was rendering. Invisible unless the page happens to use that field name, which most page
  blueprints do.
- An unpublished entry falls back to the step's own fields rather than breaking the walk.

### Preview, with a stepper

- **Preview** in the editor walks the funnel step by step. The stepper follows the graph depth-first,
  one branch to its end and then the other; device sizes come from `config/live_preview.php`.
- Shows the **unsaved** graph, works on an unpublished funnel, and **writes nothing**: no visit, no
  step event, and no impression against an offer.
- Backed by a real `Statamic\Facades\Token`, mintable only with the funnels permission, reused per
  session and good for 15 minutes.

### Where people stop

- Every step card carries visitors, continued and the share, counted **per visitor** rather than per
  page load. A step nobody reached shows nothing; a last step shows no rate.

### Selling more on one page

- **Order bumps**: an offer's `bumps` become tick-boxes beside the order button. Only bumps the offer
  lists can be ticked, whatever the form posts.
- **Coupon codes**: a field on the offer page. The code is a string from the browser; what it is
  worth is looked up. Switch it off with `coupons => false`.

### Security

- A step's `template` can no longer name an arbitrary view of the application. Namespaces are
  refused and the location is confinable with `template_prefix`.
- The preview iframe is sandboxed, and the preview route is throttled.

### Requires

- `goldnead/statamic-offers` ^1.1, `goldnead/statamic-payments` ^1.4, `goldnead/statamic-flow-canvas` ^1.1

## 1.0.0

### Found by a reviewer before release, and worth naming

- **The editor could not add a step.** The shared node library emits a *handle*; this page treated it
  as an object, so every added node was typed `undefined`, showed a blank card, fell back to the
  ordinary kind and then failed validation on save. It looked like it worked and stored nothing —
  and the empty cards were sitting in the screenshot taken as proof.
- **An offer drew one way out instead of two.** The shared canvas registers output specs from a
  library payload; it only understood one addon's group names, and expected a grammar this one was
  not speaking. Both fixed, the second in `flow-canvas` 1.0.1 so no host can hit it again.
- **The upsell path advanced before the money arrived.** A recurring charge usually comes back
  `pending`, and moving on there is exactly the mistake this family is written against.
- A second submit started a second payment, and the first one's webhook then found nothing.
- The walk was never marked complete in the ordinary path, so `FunnelCompleted` never fired and
  "carry on where you left off" pointed at the thank-you page for ever.
- `{{ funnels:progress }}` started a walk just by being on a page — a cookie and a database row for
  every visitor and every crawler.


Initial release. Five kinds of step, a front end with a real URL per step, a record of how far each
visitor got, and an editor built on `goldnead/statamic-flow-canvas` — the same canvas the automations
editor runs on, not a copy of it.

Money goes through `statamic-payments` at the price from `statamic-offers`, and the walk advances
only when the webhook says the money arrived.
