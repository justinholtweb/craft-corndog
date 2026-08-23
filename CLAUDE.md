# Corndog — Craft CMS 5 Plugin

## Project Overview

Corndog logs every email that leaves a Craft site and says where it came from. Distributed as
`justinholtweb/craft-corndog`. **Free, single edition**, everything switched on. WordPress's
*Check & Log Email* is the reference point; the “which code sent this” feature that plugin sells as
premium is the whole point of this one and is included.

## Tech Stack

- **PHP 8.2+**, **Craft CMS 5.3+**, Yii2, Twig
- No build step and no runtime dependencies. The control panel script is a classic IIFE in
  `src/web/assets/cp/dist/`.

## Architecture

### Namespace & package

- Namespace: `justinholtweb\corndog`
- Package: `justinholtweb/craft-corndog`
- Handle: `corndog`

### Capture hangs off two mailer events, not off any sender

`services/Log::handleBeforeSend()` and `handleAfterSend()` are attached to **`yii\mail\BaseMailer`**,
not to `craft\mail\Mailer`. Yii matches class-level handlers up the inheritance chain, so one pair
of handlers covers Craft's mailer, every plugin that builds its own with
`MailerHelper::createMailer()` (Commerce and Formie both do), and anything else extending a Yii
mailer. That is what makes “every email Craft sends” true rather than aspirational.

Order inside `capture()` matters: overrides are applied, *then* tracking rewrites the body, *then*
the snapshot is taken — so the log stores what the recipient actually received, pixel and rewritten
links included, and the recipient it actually went to.

### Two tables, and no element

`{{%corndog_messages}}` (one row per send attempt) and `{{%corndog_events}}` (one row per open or
click). Deliberately **not** an element type: a log row is never edited, never searched, has no URI,
and there can be a hundred thousand of them. Drafts, revisions, statuses and field layouts would all
be dead weight, and the element index would fight the one thing the detail screen has to do well —
render a body.

Open and click counts are denormalised onto the message row as well as living in the events table,
because the list screen shows fifty rows at a time and a per-row subquery is how a screen becomes
unusable at exactly the size it starts to matter.

### The transport decorator is where failures get their reason

`mail/LoggingTransport` wraps whatever transport the site is configured with. It exists because of
where Yii and Craft catch things:

- `BaseMailer::send()` fires `afterSend` **after** `sendMessage()` returns, so when the transport
  throws — which is what a real delivery failure is — that event never fires.
- `craft\mail\Mailer::send()` then catches `TransportExceptionInterface`, logs it and returns
  `false`. The reason goes to the Craft log, where nobody reading an email log will find it.

Between the mailer and the transport is the only place that reason is still in hand. Installation is
lazy (first `beforeSend`) and guarded: if it cannot wrap, the log loses exact error text and nothing
else changes. Any row still `pending` at shutdown is swept to `failed`.

### Origins

`services/Origins` reads `debug_backtrace()` at the moment of the send, because there is no API for
“why”. In order of authority: Corndog's own `X-Corndog` header, then `craft\mail\Message::$key` (a
system message), then the first stack frame that is not mail plumbing — resolved to a template name,
an installed plugin (by longest namespace prefix), Craft core, a site module, or nothing.

### Tracking is off by default

Both switches. Knowing whether a named person opened an email is personal data in most of the world,
and a plugin that starts doing it on install has made a legal decision on the owner's behalf. Click
targets are signed with `Security::hashData()` and validated on the way back out — without that the
redirect endpoint is an open redirect on the site's own domain.

The tracking key is a random 32-character string on the row, not a signed row ID: a leaked pixel URL
says nothing, and deleting the row takes the tracking with it.

## Traps found while building this

- **`yii\symfonymailer\Mailer::getTransport()` is private**, while `setTransport()` is public. The
  current transport can only be read reflectively (`_transport`), which is what `wrapTransport()`
  does, inside a try/catch.
- **`yii\symfonymailer\Message` has `setHtmlBody()`/`setTextBody()` but no getters.** Bodies,
  attachments and headers all have to come from `getSymfonyEmail()`, and `Email::getHtmlBody()` may
  hand back a **resource**, which has to be rewound after reading or the message goes out empty.
- **`craft\mail\Message::$error` exists and Craft never sets it.** It looks like the obvious place
  to find a failure reason. It is always null.
- **`debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)` drops objects too.** `PROVIDE_OBJECT` is a
  separate flag and passing only `IGNORE_ARGS` unsets it — and the bound object is the only way to
  get a Twig template's real name out of a `__TwigTemplate_9f3…` frame.
- **`debug_backtrace()` reports the class a method was *declared* in**, so a plugin controller that
  inherits `runAction()` shows up as `yii\base\Controller`. The bound object's class is the honest
  answer; `frameClass()` prefers it.
- **A template's send is four frames deep in accessor plumbing.** `{{ craft.app.mailer.send(…) }}`
  goes through `Twig\Extension\CoreExtension` *and* `craft\helpers\Template`, which Craft swaps in
  for Twig's own. Without both in the skip list the answer to “where did this email come from” is
  “Twig”, one frame short of the template that sent it.
- **A `{% set %}` inside a `{% for %}` is scoped to the loop body in Twig**, so an accumulator
  written that way is empty by the time it is read. The index screen builds its select options and
  its export query string with `map`/`filter` instead.
- **`{{ daily|first.label }}` does not parse the way it reads.** Parenthesise: `(daily|first).label`.
- **Craft's `test_email` system message reads `user.friendlyName`**, so `composeFromKey()` with a
  null user throws inside the checks rather than in anything real. The checks use `forgot_password`
  with a real user and a link.
- **Yii binds action arguments from *query* parameters only.** `actionResend(int $messageId)` works
  for the CP route that supplies it in the URL and answers **400 “missing required parameters”** for
  the form that posts it in the body — with nothing in the logs to say which of the two shapes was
  wrong. Anything reachable by both has to take a nullable argument and fall back to
  `getRequiredBodyParam()`.
- **A widget renders wherever it is asked from**, including with the view left in site mode by
  something else, so `renderTemplate()` there names `View::TEMPLATE_MODE_CP` explicitly. Found by
  the checks: an earlier check had left the view in site mode and the widget could not find its own
  template.
- **`redirectToPostedUrl()` needs the hashed input**, so a hand-rolled `curl` POST with a plain
  `redirect=` parameter answers 400. That is Craft working, not the controller failing.

See also `[[craft-plugin-gotchas]]` in the shared memory for family-wide traps.

## Testing

No local PHP on this Mac. Everything runs inside the plugin-testing container:

```sh
cd ~/Sites/plugin-testing
ddev exec -d /var/www/html php /var/www/craft-corndog/tests/integration/checks.php   # 66 checks
ddev exec bash -c 'find /var/www/craft-corndog/src -name "*.php" -print0 | xargs -0 -n1 php -l'
```

The checks are idempotent and self-cleaning: every message they send carries a subject prefix,
everything with that prefix is deleted at the end whether the run passed or not, and the plugin
settings and the mailer transport are put back the way they were found.

The harness sends over Sendmail into DDEV's Mailpit, so sends genuinely succeed there — which is
what makes the failure checks meaningful, since they have to install a throwing transport to get a
failure at all.

Verified over HTTP as well: the log, message, resend, test and settings screens, the sandboxed body
route, CSV export, the delete and clear actions, the tracking pixel and the click redirect
(including a tampered signature falling back to the site root), and a real third-party send —
`craft\contactform\Mailer::send` was attributed to *Contact Form*.

`ddev exec php craft clear-caches/cp-resources` after editing anything under
`src/web/assets/*/dist`, or Craft keeps serving the published copy.

## Coding conventions

- `Craft::t('corndog', '…')` for user-facing strings
- Business logic in services; controllers stay thin
- **Nothing in the capture path may throw.** A logging plugin that can stop a password reset going
  out is worse than no logging plugin — every entry point wraps its work in try/catch and warns.
- Never nest a `<form>` in a CP template — post secondary actions with `Craft.sendActionRequest`
- Never mark plugin settings `required`

## The icon

`src/icon.svg` is the Plugin Store icon in the family shape: a rounded tile (22.44% radius) in the
accent `#D98B2B`, mark in `#FEFEFE`. The mark is a corn dog on a stick, tilted, with the batter's
three ridges **punched out of the body** with `fill-rule="evenodd"` rather than drawn in a second
colour — they are the tile showing through, so the whole mark stays one white mass and survives
being shown at 32px.

The stick is a separate element on purpose. Under `evenodd`, two overlapping subpaths of one path
cancel each other out, so a stick inside the body path would punch a notch through it exactly where
it enters. Separate elements simply union.

`src/icon-mask.svg` is the same paths with no tile and no fill, for Craft's control-panel nav.

**Three copies exist and all three have to move together**: `src/icon.svg`,
`promos/assets/icon.svg`, and `justinholt/web/images/plugins/corndog.svg` — the last one followed
by `ddev craft index-assets/all`, or the page import relates no logo at all and still reports
success.

## Plugin Store promos

`promos/` renders the seven 1920×1080 marketing images for the Plugin Store listing:

```sh
./promos/build.sh          # all slides
./promos/build.sh "2 5"    # just those two
```

They live **in this repo**, not in a website repo — plugin marketing sites are pages inside the
justinholt.com install now, and the promos advertise the plugin rather than the page.

The watermark is an **outline** with the icon's **tile stripped** — the two corrections every deck
in this family carries. Slide 6 states which switches ship on and which ship off, which makes it
the slide to re-check after any settings change.

## Marketing page

Hosted inside justinholt.com at `/plugins/craft-corndog`, not as a standalone site. The page copy
lives in `justinholt/scripts/seed/plugin-pages/craft-corndog.json`; the docs are **this repo's**
`docs/*.md`, synced across:

```sh
cd ~/Sites/justinholt
ddev exec php craft pluginsite/page/import craft-corndog
ddev exec php craft pluginsite/docs/sync craft-corndog
ddev exec php scripts/check-plugin-sites.php   # 29 checks
```

Every doc needs YAML front matter with at least a `title`; a file without it is skipped. Follow the
`plugin-marketing-site` skill in that repo rather than working from memory.

## Licence

The Craft License (`LICENSE.md`), `"license": "proprietary"` in `composer.json`. Craft's docs
suggest MIT for a free plugin; the family keeps the Craft License on free plugins too, deliberately
— check it on a release, do not switch it.
