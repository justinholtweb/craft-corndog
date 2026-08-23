# Release Notes for Corndog

## 5.0.0

Initial release.

- Logs every message sent through Craft's mailer: recipients, sender, subject, both bodies,
  headers, attachment details, transport, `Message-ID`, duration, site, user, IP and trigger.
- Works out where each send came from — system message key, plugin, template, queue job, console
  command — by reading the call stack at the moment of the send.
- Records transport failures with the reason the mail server gave, by sitting between the mailer
  and its transport.
- Failure alerts: an email when several sends fail inside a window, with a cooldown.
- Resend with edits, and a test-message screen that reports the whole result.
- Optional open and click tracking, off by default, with signed click targets and an
  opt-out attribute.
- Delivery overrides: stop sending, send everything to one address, blind-copy everything.
- Retention by age and by row count, applied during garbage collection.
- CSV export, a dashboard widget, `craft.corndog` in Twig and `craft corndog/email/*` on the
  console.
