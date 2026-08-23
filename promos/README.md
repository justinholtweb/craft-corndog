# Plugin Store promo images

Marketing images for the Corndog listing on the Craft Plugin Store, rendered in the same theme as
the plugin's marketing page at
[justinholt.com/plugins/craft-corndog](https://justinholt.com/plugins/craft-corndog).

## Building

```bash
./build.sh          # all slides
./build.sh "2 5"    # just slides 2 and 5
```

Output lands in `out/` as `corndog-promo-N.png`, 1920×1080 (rendered at 2× in headless Chrome,
then downsampled so the type stays crisp).

## Slides

| # | Slide | Shows |
|---|-------|-------|
| 1 | Cover — name, tagline, app icon, free badge | — |
| 2 | `$mailer->send($message)` → *Craft Commerce · Emails::sendEmail() · queue* | the whole pitch, in one line |
| 3 | Seven sources, six logged and one not | what "every email" covers, and what it cannot |
| 4 | "Failed." → `550 5.7.1 relay access denied` | why the transport decorator exists |
| 5 | Twenty-six fields and features, none behind a licence | one edition, everything on |
| 6 | Tracking off, privacy defaults on | the switches that ship in each position |
| 7 | `corndog/email/stats` in a terminal | the answer to "is mail still going out" |

## Notes

Corndog is **free with no editions**, so like Bed and Blaster and unlike the paid plugins in the
family there is no price on the cover badge and no figure anywhere in the deck that a pricing
change could strand.

The **watermark is an outline with the icon's tile stripped** — the same two corrections every deck
in this family carries. The tile goes because at 900px its edge is a hard rectangle laid over the
artwork; the fill goes because a filled corn dog at 5% opacity is a soft grey lozenge, and the
ridges and the stick that make it a corn dog rather than a pill vanish into it.

Slide 6 is the one to re-check after any settings change: it states which switches ship on and
which ship off, and that is the claim most likely to quietly stop being true.
